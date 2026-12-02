<?php
declare(strict_types=1);
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';

/*
 * Ucel souboru: Zobrazit uzivatele po profilech zarizeni za provozni den od 06:00,
 * včetně starších přihlášení, která stále platí; ranní hranice nesmí skrýt přihlášeného člověka.
 * Před časem staršího přihlášení uvádí včera nebo datum podle kalendářního dne v Praze.
 * jejich první přihlášení, poslední akci včetně opakovaného loginu a stav s důvodem a tooltipem.
 * Aktivní do 10 minut od akce jsou červení, Online podle kontaktu zelení; obě skupiny jsou před ostatními.
 * Platnost se odvozuje od poslední skutečné akce konkrétního loginu, kontakt pouze rozlišuje Online/Offline.
 * Technicky heartbeat zarizeni neni uzivatelska aktivita.
 * Jen v tomto bloku barvi jmena podle skutecne HR role zobrazovane osoby.
 * Opakovana prihlaseni ze stejneho profilu sdileji radek i po odhlaseni.
 * Android a iPhone oznacuje ikonou mobilu; vice nepobockovych PC profilu rozlisuje PC1, PC2.
 * Potvrzeny pobockovy PC oznacuje pouze nazvem pobocky a nezahrnuje jej do cislovani profilu.
 * Za jmeno doplni pobocku potvrzeneho PC podle profilu prihlaseni, nezavisle na MAIN a oblasti osoby.
 * Starsi prihlaseni bez zachovane vazby neslucuje odhadem podle user-agentu.
 */

(static function (): void {
    $rows = [];

    try {
        $conn = db();
        // Dnešní historii vymezuje 06:00; stále platné starší přihlášení přidáváme nezávisle na této hranici.
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Prague'));
        $todayStart = $now->setTime(6, 0, 0);
        $dayStart = $now < $todayStart ? $todayStart->modify('-1 day') : $todayStart;
        $loginDayStart = $dayStart->format('Y-m-d H:i:s');
        $loginDayEnd = $dayStart->modify('+1 day')->format('Y-m-d H:i:s');
        require_once __DIR__ . '/../../common/lib/pc_session.php';
        require_once __DIR__ . '/../../common/lib/pobockove_pc.php';
        // Délku platnosti přebíráme ze stejného pravidla jako kontrola přihlášení, nikoli z heartbeatů.
        $nowTs = $now->getTimestamp();
        $validitySeconds = cb_login_platnost_do($nowTs)->getTimestamp() - $nowTs;
        $activityCutoff = $nowTs - $validitySeconds;
        $activityStart = $now->setTimestamp($activityCutoff)->format('Y-m-d H:i:s');
        $actionStart = min($loginDayStart, $activityStart);
        // Bez ruční migrace se důvod dočasně čte z aktuální relace, nikdy se neodhaduje podle osoby.
        $historySelect = cb_db_login_ukonceni_schema($conn)
            ? 'ul.platnost_do, ul.ukonceno, ul.duvod_ukonceni'
            : 'NULL AS platnost_do, NULL AS ukonceno, NULL AS duvod_ukonceni';
        $activitySelect = cb_db_login_aktivita_schema($conn) ? 'ul.posledni_aktivita' : 'NULL';
        // Zdroj polohy je potvrzeny profil PC daneho prihlaseni; bez pripravene tabulky zustane udaj prazdny.
        $pcBranchSelect = 'NULL AS pc_pobocka';
        $pcBranchJoin = '';
        if (cb_pobockove_pc_schema($conn)) {
            $pcBranchSelect = 'pc_branch.nazev AS pc_pobocka';
            $pcBranchJoin = 'LEFT JOIN pobockove_pc branch_pc ON branch_pc.pc_hash=COALESCE(ul.pc_hash, ps.pc_hash) AND branch_pc.stav=1
                LEFT JOIN pobocka pc_branch ON pc_branch.id_pob=branch_pc.id_pob';
        }
        // Každý login načteme zvlášť, aby stav posledního nemohl přepsat starší důvod ve stejné skupině.
        $sql = "
            SELECT
                p.id_person AS id_user,
                " . cb_osoba_jmeno_sql('ou.id_person') . " AS cele_jmeno,
                (SELECT MIN(r.id_role) FROM hr_pristupovy_profil r WHERE r.id_person = p.id_person) AS id_role,
                ul.id_login, ul.id_login AS latest_id, ul.kdy AS latest_login, ul.duvod,
                COALESCE(HEX(ul.pc_hash), HEX(ps.pc_hash), CONCAT('login:', ul.id_login)) AS profile_key,
                spy.user_agent,
                $pcBranchSelect,
                $historySelect,
                $activitySelect AS session_activity,
                ps.id_login AS device_login, ps.last_seen, ps.zruseno, ps.duvod_zruseni,
                (SELECT MAX(ua.cas) FROM user_akce_new ua
                 WHERE ua.id_login=ul.id_login AND ua.id_user=ul.id_user
                   AND ua.cas>=? AND ua.cas<?) AS last_action
            FROM user_login ul
            INNER JOIN hr_person p ON p.id_person = ul.id_user AND p.aktivni = 1
            INNER JOIN " . cb_osoby_zdroj_sql() . " ou ON ou.id_person = p.id_person AND ou.platny = 1
            LEFT JOIN user_pc_session ps ON ps.id_login = ul.id_login AND ps.id_user = ul.id_user
            $pcBranchJoin
            LEFT JOIN user_spy spy ON spy.id_login = ul.id_login AND spy.id_user = ul.id_user
            WHERE ul.akce = 1 AND ul.kdy < ?
              AND (ul.kdy >= ? OR (
                  ul.duvod = 2 AND ps.id_login IS NOT NULL AND ps.zruseno IS NULL
                  AND (ul.kdy > ? OR $activitySelect > ? OR EXISTS (
                      SELECT 1 FROM user_akce_new recent
                      WHERE recent.id_login=ul.id_login AND recent.id_user=ul.id_user
                        AND recent.cas > ? AND recent.cas < ?
                  ))
              ))
            ORDER BY ul.id_login ASC
        ";
        $stmt = $conn->prepare($sql);
        if (!($stmt instanceof mysqli_stmt)) {
            throw new RuntimeException('Nepodařilo se připravit přehled dnešních uživatelů.');
        }
        $stmt->bind_param('ssssssss', $actionStart, $loginDayEnd, $loginDayEnd, $loginDayStart,
            $activityStart, $activityStart, $activityStart, $loginDayEnd);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($result instanceof mysqli_result && ($row = $result->fetch_assoc())) {
            // Obnovení limitu z uživatelského ovládání je také skutečná poslední akce, heartbeat nikoli.
            $row['session_activity'] = max($row['latest_login'], (string)($row['session_activity'] ?? ''), (string)($row['last_action'] ?? ''));
            $row['last_action'] = $row['session_activity'];
            // Starší řádek musí opravdu stále platit; ukončené ani prošlé přihlášení nepřidá pouhý kontakt zařízení.
            if ($row['latest_login'] < $loginDayStart
                && !in_array(cb_login_stav($row, $now, cb_pc_session_timeout_sec())['text'], ['Aktivní', 'Online', 'Offline'], true)) {
                continue;
            }
            $rows[] = $row;
        }
        if ($result instanceof mysqli_result) {
            $result->free();
        }
        $stmt->close();
        $rows = cb_login_prehled_seskupit($rows);
        $rows = cb_login_prehled_seradit($rows, $now, cb_pc_session_timeout_sec());
    } catch (Throwable $e) {
        echo '<section class="blok"><h2 class="blok_title">Dnes aktivní uživatelé</h2><p class="txt_cervena">Data se nepodařilo načíst.</p></section>';
        return;
    }
    // Cislovani rozlisuje jen nepobockove PC; potvrzene pobockove zarizeni uz urcuje nazev pobocky.
    $pcLogins = [];
    foreach ($rows as $row) {
        if (trim((string)($row['pc_pobocka'] ?? '')) === ''
            && preg_match('/Android|iPhone/i', (string)($row['user_agent'] ?? '')) !== 1) {
            $pcLogins[(int)$row['id_user']][] = (int)$row['id_login'];
        }
    }
    $pcLabels = [];
    foreach ($pcLogins as $loginIds) {
        // Jedine pocitacove prihlaseni neni treba rozlisovat, ani pokud ma osoba take mobil.
        if (count($loginIds) < 2) {
            continue;
        }
        sort($loginIds, SORT_NUMERIC);
        foreach ($loginIds as $index => $loginId) {
            $pcLabels[$loginId] = 'PC' . ($index + 1);
        }
    }
    ?>
    <section class="blok provoz_aktivni_uzivatele">
        <h2 class="blok_title">Dnes aktivní uživatelé</h2>
        <table class="provoz_prehled_data">
            <thead><tr><th class="provoz_prehled_data_cell provoz_prehled_data_cell_left provoz_prehled_data_head">Uživatel</th><th class="provoz_prehled_data_cell provoz_prehled_data_head">Přihlášení</th><th class="provoz_prehled_data_cell provoz_prehled_data_head">Poslední akce</th><th class="provoz_prehled_data_cell provoz_prehled_data_head">Stav</th></tr></thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr><td class="provoz_prehled_data_cell provoz_prehled_data_cell_left" colspan="4">Žádní přihlášení uživatelé</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $name = trim((string)$row['cele_jmeno']);
                    // Pobocka patri konkretnimu profilu zarizeni, nikoliv pracovistim prihlaseneho cloveka.
                    $displayName = $name !== '' ? $name : ('ID ' . (string)$row['id_user']);
                    $pcBranchName = trim((string)($row['pc_pobocka'] ?? ''));
                    if ($pcBranchName !== '') {
                        $displayName .= ' (' . $pcBranchName . ')';
                    }
                    // Pri soubehu profilu ma vyssi role prednost; nebarvime podle prav prihlaseneho divaka.
                    $nameClass = match ((int)($row['id_role'] ?? 0)) {
                        1, 2 => 'provoz_aktivni_jmeno--cervena',
                        3, 4 => 'provoz_aktivni_jmeno--zelena',
                        5 => 'provoz_aktivni_jmeno--modra',
                        default => '',
                    };
                    $loginTime = trim((string)$row['login_time']);
                    // Kalendářní den přihlášení je nezávislý na provozní hranici 06:00.
                    $loginDate = $loginTime !== '' ? new DateTimeImmutable($loginTime, new DateTimeZone('Europe/Prague')) : null;
                    $loginDayLabel = '';
                    if ($loginDate !== null && $loginDate->format('Y-m-d') < $now->format('Y-m-d')) {
                        $loginDayLabel = $loginDate->format('Y-m-d') === $now->modify('-1 day')->format('Y-m-d')
                            ? 'včera' : $loginDate->format($loginDate->format('Y') === $now->format('Y') ? 'j. n.' : 'j. n. Y');
                    }
                    $lastAction = trim((string)$row['last_action']);
                    $loginState = $row['login_state'];
                    // Rozpoznavame system konkretniho prihlaseni, nikoli zarizeni divaka panelu.
                    $userAgent = (string)($row['user_agent'] ?? '');
                    $mobileSystem = stripos($userAgent, 'Android') !== false ? 'Android'
                        : (stripos($userAgent, 'iPhone') !== false ? 'iPhone' : '');
                    ?>
                    <tr>
                        <td class="provoz_prehled_data_cell provoz_prehled_data_cell_left"><span class="<?= h($nameClass) ?>"><?= h($displayName) ?></span><?php if ($mobileSystem !== ''): ?> <span title="<?= h($mobileSystem) ?>" role="img" aria-label="<?= h('Mobil: ' . $mobileSystem) ?>">📱</span><?php elseif (isset($pcLabels[(int)$row['id_login']])): ?> <small title="Rozlišení přihlášení z počítače"><?= h($pcLabels[(int)$row['id_login']]) ?></small><?php endif; ?></td>
                        <td class="provoz_prehled_data_cell"><?php if ($loginDayLabel !== ''): ?><small><?= h($loginDayLabel) ?></small> <?php endif; ?><?= h($loginDate !== null ? $loginDate->format('G:i:s') : '-') ?></td>
                        <td class="provoz_prehled_data_cell"><?= h($lastAction !== '' ? date('G:i:s', strtotime($lastAction)) : '-') ?></td>
                        <td class="provoz_prehled_data_cell"><span class="provoz_login_stav<?= $loginState['text'] === 'Aktivní' ? ' provoz_login_stav--aktivni' : ($loginState['online'] ? ' provoz_login_stav--online' : '') ?>" title="<?= h($loginState['tooltip']) ?>"><?= h($loginState['text']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php
})();
