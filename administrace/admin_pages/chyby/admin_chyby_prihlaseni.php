<?php
declare(strict_types=1);
// Udaje a zobrazovane jmeno osoby vcetne titulu sdili centralni cteci zdroj.
require_once __DIR__ . '/../../../common/lib/osoba_jmeno.php';

/*
 * Pohled kategorie Prihlaseni a 2FA.
 * Zobrazuje pouze bezpecne stopy a orientacni porovnani, nikdy zadane heslo.
 * Doplňuje souhrn účtů, náhradních vstupů a posledního pokusu párování s doloženým důvodem.
 * Detail čte samostatné sloupce a odděluje hlášení prohlížeče a ruční volbu od důkazu registrace telefonu.
 * Časová osa odděluje registraci, aplikace, e-maily, rozpoznání a výsledek push; žádné přihlašovací tajemství nezobrazuje.
 */

require_once __DIR__ . '/../../admin_db/admin_prihlaseni_dohled_db.php';

$limit = cb_admin_prihlaseni_limit($_GET['limit'] ?? 50);
$pokusy = cb_admin_prihlaseni_pokusy(db(), $limit);
$twoFactor = cb_admin_prihlaseni_2fa(db(), $limit);
$souhrn = cb_admin_prihlaseni_souhrn(db());
$historyUser=max(0,(int)($_GET['history_user']??0));
$historyApp=in_array($_GET['history_app']??'',['is','co_link','co_tym'],true)?(string)$_GET['history_app']:'';
$deviceHistory=cb_admin_zarizeni_historie(db(),$limit,$historyUser,$historyApp);
$twoFactorLabels = [
    'ceka' => 'Čeká na rozhodnutí',
    'ok' => 'Schváleno',
    'ne' => 'Zamítnuto',
    'exp' => 'Vypršelo',
];
?>
<form class="admin_chyby_limit" method="get" action="<?= h(cb_root_url('index.php')) ?>">
    <input type="hidden" name="m" value="administrace">
    <input type="hidden" name="page" value="log_chyby">
    <input type="hidden" name="cat" value="prihlaseni">
    <label>Zobrazit posledních
        <select name="limit" onchange="this.form.submit()">
            <?php foreach ([20, 50, 100, 250] as $value): ?>
                <option value="<?= $value ?>"<?= $limit === $value ? ' selected' : '' ?>><?= $value ?></option>
            <?php endforeach; ?>
        </select>
        záznamů
    </label>
</form>

<section class="admin_rights_editor_panel">
    <h3>Historie registrací a přihlášení</h3>
    <form method="get" action="<?= h(cb_root_url('index.php')) ?>" class="admin_chyby_limit">
        <input type="hidden" name="m" value="administrace"><input type="hidden" name="page" value="log_chyby"><input type="hidden" name="cat" value="prihlaseni">
        <input type="hidden" name="limit" value="<?= $limit ?>">
        <label>ID účtu <input type="number" min="0" name="history_user" value="<?= $historyUser?:'' ?>"></label>
        <label>Aplikace <select name="history_app"><option value="">Všechny</option><?php foreach(['is'=>'IS','co_link'=>'Co-Link','co_tym'=>'Co-Tým'] as $key=>$label): ?><option value="<?= $key ?>"<?= $historyApp===$key?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
        <button class="card_btn cursor_ruka" type="submit">Filtrovat</button>
    </form>
    <p class="admin_chyby_note">Selhání oznámení nemění registraci. SMTP potvrzuje přijetí zprávy k odeslání, nikoli přečtení příjemcem. Neznámé historické časy zrušení nedoplňujeme odhadem.</p>
    <div class="admin_matrix_wrap table-wrap"><table class="admin_matrix admin_chyby_simple_table">
        <thead><tr><th>Kdy</th><th>Účet</th><th>Aplikace / zařízení</th><th>Událost</th><th>Původce / vazba</th><th>Podrobnosti</th></tr></thead>
        <tbody><?php if(!$deviceHistory): ?><tr><td colspan="6">Pro zadaný filtr zatím nejsou události.</td></tr><?php endif; ?>
        <?php foreach($deviceHistory as $event): ?><tr>
            <td><?= h((string)$event['kdy']) ?></td>
            <td><?= h((string)($event['email']??'')) ?><br><?= (int)$event['id_user'] ?><?= (int)$event['user_typ']===2?' · externí účet':'' ?></td>
            <td><?= h(['is'=>'IS','co_link'=>'Co-Link','co_tym'=>'Co-Tým'][$event['aplikace']]??$event['aplikace']) ?><?= $event['id_zarizeni']!==null?' · '.(int)$event['id_zarizeni']:'' ?></td>
            <td><?= h(cb_admin_zarizeni_popis((string)$event['udalost'])) ?></td>
            <td><?= $event['id_puvodce']===null?'Systém / pozorování':((int)($event['puvodce_typ']??1)===2?'Externí účet ':'Účet ').(int)$event['id_puvodce'] ?><?= $event['id_vazba']!==null?' · vazba '.(int)$event['id_vazba']:'' ?></td>
            <td><?= h((string)$event['duvod']) ?><?php if($event['puvodni_stav']!=='' || $event['novy_stav']!==''): ?><br><?= h((string)$event['puvodni_stav']) ?> → <?= h((string)$event['novy_stav']) ?><?php endif; ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
</section>

<section class="admin_rights_editor_panel">
    <h3>Souhrn účtů a registrací zařízení</h3>
    <p class="admin_chyby_note">Chyby a použité e-mailové odkazy jsou za posledních 30 dní. Zařízení vychází z historie prohlížeče, nikoli z důkazu držitele telefonu. Aktivní odběr sám nepotvrzuje doručení. Neznámou adresu nepřiřazujeme osobě podle podobnosti jména.</p>
    <div class="admin_matrix_wrap table-wrap"><table class="admin_matrix admin_chyby_simple_table">
        <thead><tr><th>Účet</th><th>Zařízení</th><th>Poslední vstup</th><th>Platné registrace</th><th>Chybné údaje / e-mailové vstupy</th><th>Poslední párování</th></tr></thead>
        <tbody><?php foreach ($souhrn as $person): ?>
        <tr><td><strong><?= h(cb_osoba_jmeno($person)) ?></strong><br><?= h((string)$person['email']) ?> · ID <?= (int)$person['id_user'] ?></td>
            <td><?= h((string)($person['zarizeni'] ?? 'Nezjištěno')) ?>
                <?php $deviceInfo = cb_zarizeni_diagnostika_z_radku($person); ?>
                <details><summary>Poslední vstup – zařízení</summary>
                    <div>Údaje prohlížeče, nikoli důkaz registrace telefonu.<br>
                    <?= h((string)($person['user_agent'] ?? 'User-Agent neuveden')) ?><br>
                    Displej: <?= !empty($person['screen_w']) && !empty($person['screen_h']) ? (int)$person['screen_w'].' × '.(int)$person['screen_h'] : 'nezaznamenáno' ?><br>
                    Dotyk: <?= $person['is_touch'] === null ? 'nezaznamenáno' : ((int)$person['is_touch'] === 1 ? 'ano' : 'ne') ?>
                    <?php if ($deviceInfo): ?><br>
                    Zobrazení: <?= ($deviceInfo['typ'] ?? '') === 'mobil' ? 'mobilní' : 'pro počítač' ?>;
                    volba: <?= h(['mobil'=>'uživatel označil mobilní zařízení','pc'=>'uživatel označil PC'][$deviceInfo['volba'] ?? 'auto'] ?? 'automatická') ?><br>
                    Okno: <?= (int)($deviceInfo['viewport_w'] ?? 0) ?> × <?= (int)($deviceInfo['viewport_h'] ?? 0) ?>;
                    hrubý ukazatel: <?= !empty($deviceInfo['coarse']) ? 'ano' : 'ne' ?>;
                    najetí ukazatelem: <?= !empty($deviceInfo['hover']) ? 'ano' : 'ne' ?><br>
                    Platforma: <?= h((string)($deviceInfo['platforma'] ?? '')) ?>;
                    model: <?= h((string)(($deviceInfo['model'] ?? '') ?: 'prohlížeč neuvedl')) ?>
                    <details><summary>Další údaje zařízení</summary><dl>
                        <?php foreach (cb_zarizeni_diagnostika_popis($deviceInfo) as $label=>$value): ?>
                            <dt><?= h($label) ?></dt><dd><?= h($value) ?></dd>
                        <?php endforeach; ?>
                    </dl></details>
                    <?php endif; ?></div>
                </details>
            </td>
            <td><?= h($formatKdy($person['posledni'] ?? null)) ?></td>
            <td><?= (int)$person['aktivni'] > 0 ? 'Evidovaný' : 'Chybí' ?></td>
            <td><?= (int)$person['chyby'] ?> / <?= (int)$person['email_vstupy'] ?></td>
            <td><?= $person['poradi'] !== null ? 'Pokus č. ' . (int)$person['poradi'] : 'Starší evidence / nezahájeno' ?><br><?= h(cb_parovani_duvod((string)($person['duvod'] ?? ''))) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>

<section class="admin_rights_editor_panel">
    <h3>Neúspěšné pokusy</h3>
    <p class="admin_chyby_note">Hodnocení je orientační. Mobilní síť, sdílená IP nebo změna prohlížeče mohou výsledek ovlivnit.</p>
    <div class="admin_matrix_wrap table-wrap">
        <table class="admin_matrix admin_chyby_simple_table">
            <thead><tr><th>ID</th><th>Kdy</th><th>Účet</th><th>IP</th><th>Zařízení</th><th>Následný login</th><th>Odhad</th></tr></thead>
            <tbody>
                <?php if ($pokusy === []): ?>
                    <tr><td colspan="7" class="admin_rights_editor_empty">Nebyly nalezeny žádné neúspěšné pokusy.</td></tr>
                <?php endif; ?>
                <?php foreach ($pokusy as $row): ?>
                    <?php
                    $hodnoceni = cb_admin_prihlaseni_hodnoceni($row);
                    $jmeno = cb_osoba_jmeno($row);
                    $ua = trim((string)($row['user_agent'] ?? ''));
                    $rozmery = !empty($row['screen_w']) && !empty($row['screen_h'])
                        ? (string)$row['screen_w'] . ' × ' . (string)$row['screen_h']
                        : 'neuvedeno';
                    ?>
                    <tr>
                        <td><?= h((string)(int)$row['id_bad_login']) ?></td>
                        <td><?= h($formatKdy($row['kdy'] ?? null)) ?></td>
                        <td>
                            <strong><?= h((string)$row['email']) ?></strong>
                            <br><small><?= h($jmeno !== '' ? $jmeno . ' · ID ' . (string)$row['id_user'] : 'Účet v IS nenalezen') ?></small>
                        </td>
                        <td><?= h((string)($row['ip'] ?: '—')) ?></td>
                        <td>
                            <?= !empty($row['zname_zarizeni']) ? 'Známé' : 'Neznámé' ?>
                            <details><summary>Detail</summary><div><?= h($ua !== '' ? $ua : 'User-agent neuveden') ?><br>Displej: <?= h($rozmery) ?><br>Dotyk: <?= !empty($row['is_touch']) ? 'ano' : 'ne / neuvedeno' ?></div></details>
                        </td>
                        <td>
                            <?= h($formatKdy($row['uspesny_login_kdy'] ?? null)) ?>
                            <?php if (!empty($row['uspesny_login_ip'])): ?><br><small>IP <?= h((string)$row['uspesny_login_ip']) ?></small><?php endif; ?>
                        </td>
                        <td><span class="admin_chyby_badge is-<?= h($hodnoceni['key']) ?>"><?= h($hodnoceni['label']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="admin_rights_editor_panel">
    <h3>Poslední 2FA výzvy</h3>
    <p class="admin_chyby_note">Zamítnutí nebo vypršení výzvy je průběh přihlášení, nikoli technická chyba.</p>
    <div class="admin_matrix_wrap table-wrap">
        <table class="admin_matrix admin_chyby_simple_table">
            <thead><tr><th>ID</th><th>Vytvořeno</th><th>Uživatel</th><th>IP</th><th>Zařízení</th><th>Stav</th><th>Rozhodnuto</th></tr></thead>
            <tbody>
                <?php if ($twoFactor === []): ?>
                    <tr><td colspan="7" class="admin_rights_editor_empty">Nebyly nalezeny žádné 2FA výzvy.</td></tr>
                <?php endif; ?>
                <?php foreach ($twoFactor as $row): ?>
                    <?php $jmeno = cb_osoba_jmeno($row); ?>
                    <tr>
                        <td><?= h((string)(int)$row['id']) ?></td>
                        <td><?= h($formatKdy($row['vytvoreno'] ?? null)) ?></td>
                        <td><?= h($jmeno !== '' ? $jmeno . ' · ID ' . (string)$row['id_user'] : 'ID ' . (string)$row['id_user']) ?></td>
                        <td><?= h((string)($row['ip'] ?: '—')) ?></td>
                        <td><?= h((string)($row['prohlizec'] ?: '—')) ?></td>
                        <td><?= h($twoFactorLabels[(string)$row['stav']] ?? (string)$row['stav']) ?></td>
                        <td><?= h($formatKdy($row['rozhodnuto'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

