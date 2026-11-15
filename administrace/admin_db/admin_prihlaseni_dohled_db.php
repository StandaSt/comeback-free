<?php
declare(strict_types=1);
// Udaje a zobrazovane jmeno osoby vcetne titulu sdili centralni cteci zdroj.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';

/*
 * Datova vrstva kategorie Prihlaseni a 2FA v Administraci.
 * Porovnava neuspesne pokusy s uctem, uspesnym loginem a znamym zarizenim.
 * Heslo z user_bad_login tato vrstva zamerne nikdy necte ani nevraci.
 * Souhrn osob doplňuje aktuální odběr, náhradní e-mailové vstupy a skutečný stav posledního párování.
 * U posledního úspěšného vstupu čte diagnostiku a uživatelovu volbu ze samostatných sloupců user_spy.
 * Trvalou historii registrací, e-mailů, metod vstupu a oznámení čte bez tokenů a push klíčů.
 */

/** Historie je omezena pevným limitem a parametrizovanými filtry účtu a aplikace. */
function cb_admin_zarizeni_historie(mysqli $db, int $limit, int $user = 0, string $app = ''): array
{
    require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
    $limit=cb_admin_prihlaseni_limit($limit);$where=[];$params=[];
    if($user>0){$where[]='h.id_user=?';$params[]=$user;}
    if(in_array($app,['is','co_link','co_tym'],true)){$where[]='h.aplikace=?';$params[]=$app;}
    $sql='SELECT h.*,CASE WHEN h.user_typ=1 THEN (SELECT u.email FROM user u WHERE u.id_user=h.id_user)
        ELSE (SELECT e.email FROM uk_externista e WHERE e.id=h.id_user) END email
        FROM zarizeni_historie h'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY h.kdy DESC,h.id DESC LIMIT '.$limit;
    $stmt=cb_zarizeni_sql($db,$sql,$params);$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();return $rows;
}

/** Známé události mají srozumitelný popis; neznámý historický kód zůstane dohledatelný. */
function cb_admin_zarizeni_popis(string $event): string
{
    return ['registrace_importovana'=>'Převzetí původního stavu','registrace_historicky_vznik'=>'Původní vznik registrace',
        'registrace_vytvorena'=>'Vytvoření registrace','registrace_ulozena'=>'Uložení nového telefonu',
        'registrace_potvrzena'=>'Potvrzení registrace','registrace_zrusena'=>'Uživatel zrušil starý telefon',
        'parovani_zahajeno'=>'Zahájení párování','parovani_zruseno'=>'Zrušení pokusu párování',
        'vymena_telefonu_zahajena'=>'Ověřená žádost o výměnu telefonu','push_odber_vytvoren'=>'Nová verze odběru oznámení',
        'push_prijat'=>'Push přijat poskytovatelem','push_selhal'=>'Push se nepodařilo odeslat',
        'opravneni_pozorovano'=>'Zjištěný stav povolení oznámení','cookie_posouzena'=>'Kontrola rozpoznání telefonu',
        'cookie_vydana'=>'Vydání nové cookie','cookie_obnova_vydana'=>'Obnova podepsané cookie',
        'cookie_potvrzena'=>'Prohlížeč vrátil novou cookie','cookie_potvrzeni_selhalo'=>'Cookie se nepodařilo potvrdit',
        'prihlaseni_dokonceno'=>'Úspěšné přihlášení','prihlaseni_schvaleno'=>'Schválení přihlášení v telefonu',
        'prihlaseni_zamitnuto'=>'Zamítnutí přihlášení v telefonu','pin_overen'=>'Ověření PINu','pin_odmitnut'=>'Odmítnutí PINu',
        'email_zadost'=>'Požadavek na odeslání e-mailu','email_smtp_prijat'=>'SMTP přijal e-mail',
        'email_selhal'=>'E-mail se nepodařilo odeslat','email_odkaz_vydan'=>'Vydání ověřovacího odkazu',
        'email_odkaz_odeslan'=>'Odeslání ověřovacího e-mailu','email_odkaz_overen'=>'Použití ověřovacího e-mailu',
        'email_odkaz_selhal'=>'Selhání ověřovacího e-mailu','email_opakovany_pozadavek'=>'Opakovaná žádost o e-mail',
        'pripojeni_vytvoreno'=>'Připojení samostatné aplikace','pripojeni_ukonceno'=>'Ukončení připojení aplikace',
        'pripojeni_odvolano'=>'Odvolání připojení aplikace','pripojeni_odhlaseno'=>'Odhlášení aplikace',
        'aplikace_spustena_z_ikony'=>'Spuštění nainstalované aplikace','aplikace_otevrena'=>'Otevření ověřené aplikace',
        'externi_ucet_vytvoren'=>'Registrace externího účtu','overovaci_klic_vytvoren'=>'Příprava nezávislého klíče telefonu',
        'parovani_stav'=>'Průběh pokusu párování'][$event]??$event;
}

/** Omezi pocet radku na hodnoty povolene administracnim prehledem. */
function cb_admin_prihlaseni_limit(mixed $value): int
{
    $limit = (int)$value;
    return in_array($limit, [20, 50, 100, 250], true) ? $limit : 50;
}

/**
 * Nacte posledni neuspesne pokusy a dohleda nasledny uspesny login.
 * Vysledek je pouze podklad pro orientacni hodnoceni, nikoli dukaz identity.
 */
function cb_admin_prihlaseni_pokusy(mysqli $db, int $limit): array
{
    $limit = cb_admin_prihlaseni_limit($limit);
    $sql = '
        SELECT
            b.id_bad_login, b.email, b.ip, b.user_agent, b.screen_w, b.screen_h,
            b.is_touch, b.kdy,
            u.id_user, ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za, hp.aktivni,
            (
                SELECT ul.kdy
                FROM user_login ul
                WHERE ul.id_user = u.id_user
                  AND ul.akce = 1
                  AND ul.kdy BETWEEN b.kdy AND DATE_ADD(b.kdy, INTERVAL 30 MINUTE)
                ORDER BY ul.kdy ASC, ul.id_login ASC
                LIMIT 1
            ) AS uspesny_login_kdy,
            (
                SELECT ul.ip
                FROM user_login ul
                WHERE ul.id_user = u.id_user
                  AND ul.akce = 1
                  AND ul.kdy BETWEEN b.kdy AND DATE_ADD(b.kdy, INTERVAL 30 MINUTE)
                ORDER BY ul.kdy ASC, ul.id_login ASC
                LIMIT 1
            ) AS uspesny_login_ip,
            (
                SELECT us.user_agent
                FROM user_login ul
                LEFT JOIN user_spy us ON us.id_login = ul.id_login
                WHERE ul.id_user = u.id_user
                  AND ul.akce = 1
                  AND ul.kdy BETWEEN b.kdy AND DATE_ADD(b.kdy, INTERVAL 30 MINUTE)
                ORDER BY ul.kdy ASC, ul.id_login ASC
                LIMIT 1
            ) AS uspesny_login_user_agent,
            EXISTS(
                SELECT 1
                FROM user_login ul
                WHERE ul.id_user = u.id_user
                  AND ul.akce = 1
                  AND ul.kdy < b.kdy
                  AND b.ip <> \'\'
                  AND ul.ip = b.ip
            ) AS znama_ip,
            EXISTS(
                SELECT 1
                FROM user_login ul
                INNER JOIN user_spy us ON us.id_login = ul.id_login
                WHERE ul.id_user = u.id_user
                  AND ul.akce = 1
                  AND ul.kdy < b.kdy
                  AND b.user_agent IS NOT NULL
                  AND b.user_agent <> \'\'
                  AND us.user_agent = b.user_agent
            ) AS zname_zarizeni,
            (
                SELECT COUNT(DISTINCT LOWER(b2.email))
                FROM user_bad_login b2
                WHERE b.ip <> \'\'
                  AND b2.ip = b.ip
                  AND b2.kdy BETWEEN DATE_SUB(b.kdy, INTERVAL 1 DAY)
                                 AND DATE_ADD(b.kdy, INTERVAL 1 DAY)
            ) AS pocet_emailu_ze_stejne_ip
        FROM (
            SELECT id_bad_login, email, ip, user_agent, screen_w, screen_h, is_touch, kdy
            FROM user_bad_login
            ORDER BY kdy DESC, id_bad_login DESC
            LIMIT ' . $limit . '
        ) b
        LEFT JOIN user u ON LOWER(u.email) = LOWER(b.email)
        LEFT JOIN hr_person hp ON hp.id_person = u.id_user
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=hp.id_person
        ORDER BY b.kdy DESC, b.id_bad_login DESC
    ';
    $result = $db->query($sql);
    if (!($result instanceof mysqli_result)) {
        throw new RuntimeException('Nelze načíst přehled neúspěšných přihlášení.');
    }

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}

/** Priradi pokusu kratke orientacni hodnoceni podle dostupnych stop. */
function cb_admin_prihlaseni_hodnoceni(array $row): array
{
    $maUcet = (int)($row['id_user'] ?? 0) > 0;
    $maUspesnyLogin = trim((string)($row['uspesny_login_kdy'] ?? '')) !== '';
    $stejnaIp = $maUspesnyLogin
        && trim((string)($row['ip'] ?? '')) !== ''
        && hash_equals((string)$row['ip'], (string)($row['uspesny_login_ip'] ?? ''));
    $stejneZarizeni = $maUspesnyLogin
        && trim((string)($row['user_agent'] ?? '')) !== ''
        && hash_equals((string)$row['user_agent'], (string)($row['uspesny_login_user_agent'] ?? ''));
    $viceUctu = (int)($row['pocet_emailu_ze_stejne_ip'] ?? 0) >= 3;

    if (!$maUcet || $viceUctu) {
        return ['key' => 'podezrele', 'label' => 'Podezřelý nebo cizí pokus'];
    }
    if ($maUspesnyLogin && ($stejnaIp || $stejneZarizeni)) {
        return ['key' => 'preklep', 'label' => 'Pravděpodobně vlastní překlep'];
    }
    if ($maUspesnyLogin) {
        return ['key' => 'nove', 'label' => 'Nové zařízení nebo síť'];
    }
    if (!empty($row['znama_ip']) || !empty($row['zname_zarizeni'])) {
        return ['key' => 'znamy', 'label' => 'Známý účet nebo zařízení'];
    }
    return ['key' => 'nepotvrzeno', 'label' => 'Známý účet, nepotvrzeno'];
}

/** Nacte posledni 2FA vyzvy bez citliveho tokenu. */
function cb_admin_prihlaseni_2fa(mysqli $db, int $limit): array
{
    $limit = cb_admin_prihlaseni_limit($limit);
    $result = $db->query('
        SELECT p.id, p.id_user, p.stav, p.ip, p.prohlizec, p.vytvoreno,
               p.vyprsi, p.rozhodnuto, p.id_zarizeni,
               ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za, u.email
        FROM push_login_2fa p
        LEFT JOIN user u ON u.id_user = p.id_user
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=p.id_user
        ORDER BY p.vytvoreno DESC, p.id DESC
        LIMIT ' . $limit
    );
    if (!($result instanceof mysqli_result)) {
        throw new RuntimeException('Nelze načíst přehled 2FA výzev.');
    }

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}

/** Souhrn pracuje s účtem, nikoli s domnělou totožností zadavatele cizí e-mailové adresy. */
function cb_admin_prihlaseni_souhrn(mysqli $db): array
{
    require_once __DIR__.'/../../common/lib/parovani_zarizeni.php';
    require_once __DIR__.'/../../common/lib/zarizeni_diagnostika.php';
    $available = cb_zarizeni_diagnostika_schema($db);
    $deviceFields = [];
    // Pevné aliasy dovolí stejný detail i během postupného doplnění sloupců na serveru.
    foreach (cb_zarizeni_diagnostika_pole() as $key=>[$column,$type]) {
        $deviceFields[] = (isset($available[$key]) ? 'last_spy.`'.$column.'`' : 'NULL').' AS diag_'.$key;
    }
    $pairFields=cb_parovani_schema($db)
        ? 'r.poradi,r.duvod,r.stav,r.expirace,r.pouzito_kdy'
        : 'NULL poradi,NULL duvod,NULL stav,r.expirace,r.pouzito_kdy';
    $sql='SELECT u.id_user,u.email,o.jmeno,o.prijmeni,o.druhe_jmeno,o.titul_za,
        l.posledni,l.pocet,COALESCE(b.chyby,0) chyby,COALESCE(z.aktivni,0) aktivni,
        COALESCE(e.email_vstupy,0) email_vstupy,s.zarizeni,
        last_spy.user_agent,last_spy.screen_w,last_spy.screen_h,last_spy.is_touch,'.implode(',',$deviceFields).','.$pairFields.'
        FROM user u
        LEFT JOIN '.cb_osoby_zdroj_sql().' o ON o.id_person=u.id_user
        LEFT JOIN (SELECT id_user,MAX(kdy) posledni,COUNT(*) pocet FROM user_login WHERE akce=1 GROUP BY id_user) l ON l.id_user=u.id_user
        LEFT JOIN user_spy last_spy ON last_spy.id_login=(SELECT ul.id_login FROM user_login ul WHERE ul.id_user=u.id_user AND ul.akce=1 ORDER BY ul.kdy DESC,ul.id_login DESC LIMIT 1) AND last_spy.id_user=u.id_user
        LEFT JOIN (SELECT email,COUNT(*) chyby FROM user_bad_login WHERE kdy>=NOW()-INTERVAL 30 DAY GROUP BY email) b ON b.email=u.email
        LEFT JOIN (SELECT id_user,COUNT(*) aktivni FROM push_zarizeni WHERE aktivni=1 AND overeni_stav=\'potvrzena\' GROUP BY id_user) z ON z.id_user=u.id_user
        LEFT JOIN (SELECT id_user,COUNT(*) email_vstupy FROM user_login_email_token WHERE pouzito>=NOW()-INTERVAL 30 DAY GROUP BY id_user) e ON e.id_user=u.id_user
        LEFT JOIN (SELECT id_user,GROUP_CONCAT(DISTINCT CASE WHEN user_agent LIKE \'%Android%\' THEN \'Android\' WHEN user_agent LIKE \'%iPhone%\' THEN \'iPhone\' WHEN user_agent LIKE \'%iPad%\' THEN \'iPad\' WHEN user_agent LIKE \'%Windows%\' THEN \'Windows\' WHEN user_agent LIKE \'%Macintosh%\' THEN \'Mac\' ELSE \'Nezjištěno\' END SEPARATOR \', \') zarizeni FROM user_spy GROUP BY id_user) s ON s.id_user=u.id_user
        LEFT JOIN push_parovani r ON r.id=(SELECT MAX(pr.id) FROM push_parovani pr WHERE pr.id_user=u.id_user)
        WHERE l.posledni IS NOT NULL OR b.chyby IS NOT NULL OR r.id IS NOT NULL
        ORDER BY o.prijmeni,o.jmeno,u.id_user';
    $result=$db->query($sql);
    if (!$result) throw new RuntimeException('Nelze načíst souhrn přihlášení.');
    $rows=$result->fetch_all(MYSQLI_ASSOC);$result->free();return $rows;
}
