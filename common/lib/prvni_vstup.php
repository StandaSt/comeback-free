<?php
declare(strict_types=1);
// Udaje a zobrazovane jmeno osoby vcetne titulu sdili centralni cteci zdroj.
require_once __DIR__ . '/osoba_jmeno.php';

/*
 * Prvni vstup do IS.
 * Resi overeni pozvanky, ulozeni lokalniho hesla a pripravu identity.
 * Dokonceni loginu muze jednorazove aktivovat vyvojove prebrani prav USER 1.
 * Dokonceny login pouze naplanuje kontrolu Restie po nacteni prihlaseneho IS.
 * Podepsanou v2 či prošlou v2/v3 cookie obnoví po správném hesle jen vůči platné registraci; v1 ani cizí podpis nestačí.
 * Zaznamenává metodu vstupu, posouzení cookie a skutečný název ověřeného prohlížeče do historie zařízení.
 * Při nerozpoznaném mobilu s existující registrací uloží důvod odmítnutí cookie bez její hodnoty a bez notifikace.
 * Pro ověřovací odkazy používá přihlašovací adresu účtu user.email.
 * Výsledek odeslání push odděluje od existence registrovaného zařízení, aby UI nehlásilo neodeslanou zprávu.
 * Novému loginu uloží začátek šestihodinové posuvné platnosti od uživatelské aktivity.
 * Ucet s nastavenym PINem nabizi PIN i push; otevreny PIN musi byt zmenen pred dokoncenim kterekoli cesty.
 */

require_once __DIR__ . '/duveryhodne_zarizeni.php';
require_once __DIR__ . '/login_nastaveni.php';
require_once __DIR__ . '/pc_session.php';
require_once __DIR__ . '/prebrani_prav.php';
require_once __DIR__ . '/login_pin.php';

/* Nacte lokalniho uzivatele podle jeho id. */
function cb_prvni_vstup_user(mysqli $db, int $idUser): ?array
{
    $stmt = $db->prepare('
        SELECT
            u.id_user,
            osobni.jmeno,
            osobni.prijmeni,osobni.druhe_jmeno,osobni.titul_za,
            u.email,
            (SELECT t.telefon FROM hr_telefon t WHERE t.id_person = p.id_person AND t.platny = 1 AND t.hlavni = 1 ORDER BY t.id_telefon DESC LIMIT 1) AS telefon,
            p.aktivni,
            u.heslo_hash
        FROM user u
        INNER JOIN hr_person p ON p.id_person = u.id_user AND p.id_user = u.id_user
        INNER JOIN ' . cb_osoby_zdroj_sql() . ' osobni ON osobni.id_person = p.id_person AND osobni.platny = 1
        WHERE u.id_user = ?
        LIMIT 1
    ');
    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return is_array($row) ? $row : null;
}

/* Pripravi kratkou session vyhradne pro prvni vstup. */
function cb_prvni_vstup_priprav(array $user): void
{
    $_SESSION['cb_prvni_vstup_user_id'] = (int)$user['id_user'];
    $_SESSION['cb_prvni_vstup_platnost_do'] = time() + 180;
}

/* Vrati zbyvajici platnost prvniho vstupu v sekundach. */
function cb_prvni_vstup_zbyva(): int
{
    $idUser = (int)($_SESSION['cb_prvni_vstup_user_id'] ?? 0);
    $platnostDo = (int)($_SESSION['cb_prvni_vstup_platnost_do'] ?? 0);
    $zbyva = $platnostDo - time();
    if ($idUser > 0 && $zbyva > 0) {
        return $zbyva;
    }
    unset($_SESSION['cb_prvni_vstup_user_id'], $_SESSION['cb_prvni_vstup_platnost_do']);
    return 0;
}

/* Vytvori jednorazovy token prvniho vstupu a ulozi jeho hash. */
function cb_prvni_vstup_vytvor_token(mysqli $db, int $idUser): string
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $stmt = $db->prepare('UPDATE user_prvni_vstup_token SET zruseno=NOW() WHERE id_user=? AND pouzito IS NULL AND zruseno IS NULL');
    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $stmt->close();
    $stmt = $db->prepare('INSERT INTO user_prvni_vstup_token (id_user, token_hash, platnost_do) VALUES (?, UNHEX(SHA2(?,256)), NOW() + INTERVAL 3 DAY)');
    $stmt->bind_param('is', $idUser, $token);
    $stmt->execute();
    $stmt->close();
    return $token;
}

/* Overi jednorazovy token a pripravi session prvniho vstupu. */
function cb_prvni_vstup_over_token(mysqli $db, string $token): bool
{
    // Prefix reset. obsahuje znak mimo base64url pozvanky a nesmi otevrit tok prvniho vstupu.
    if (strlen($token) < 40 || str_starts_with($token, 'reset.')) {
        return false;
    }
    $stmt = $db->prepare('SELECT id_user FROM user_prvni_vstup_token WHERE token_hash=UNHEX(SHA2(?,256)) AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW() LIMIT 1');
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return false;
    }
    $user = cb_prvni_vstup_user($db, (int)$row['id_user']);
    if (!is_array($user) || (int)$user['aktivni'] !== 1 || trim((string)$user['heslo_hash']) !== '') {
        return false;
    }
    cb_prvni_vstup_priprav($user);
    return true;
}

/* Samostatny pozadavek po nacteni IS pouzije spolecnou kontrolu a vycka na dokonceni importu. */
function cb_login_restia_kontrola(): void
{
    $resumeSession = session_status() === PHP_SESSION_ACTIVE;
    try {
        if (!function_exists('cb_restia_online_kontrola')) {
            require_once __DIR__ . '/../../provoz/lib/restia_online_kontrola.php';
        }
        // Vypnuta integrace v set_system nedefinuje kontrolni funkci.
        if (!function_exists('cb_restia_online_kontrola')) {
            return;
        }
        cb_restia_online_kontrola(false, 120);

        // Souběžný login nezaklada dalsi import; vycka na stejny aktivni beh.
        $deadline = microtime(true) + 180;
        while (true) {
            $result = db()->query('SELECT 1 FROM online_restia WHERE aktivni = 1 LIMIT 1');
            $running = $result->num_rows > 0;
            $result->free();
            if (!$running) {
                break;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Aktualizace Restie běží příliš dlouho.');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            usleep(500000);
        }
    } finally {
        // Import uvolnuje session; volajicimu vratime puvodni stav jejiho otevreni.
        if ($resumeSession && session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
}

/* Dokončí přihlášení s evidencí aktivity; Restii prohlížeč ověří až po načtení IS. */
function cb_prvni_vstup_dokonci_login(mysqli $db, array $user): bool
{
    unset($_SESSION['cb_prebrani_prav']);
    if ((int)($user['aktivni'] ?? 0) !== 1) {
        throw new RuntimeException('Osoba je v HR neaktivní a nemůže se přihlásit do IS.');
    }
    $idUser = (int)$user['id_user'];
    // Tato centralni kontrola plati i pro schvalene QR, push, e-mail a duveryhodny telefon.
    if (cb_pin_pred_dokoncenim($db, $user)) return false;
    // Profil pro zobrazeni vzdy pochazi ze stejneho aktualniho HR zdroje, i po prihlaseni jinou metodou.
    $personal = cb_osoby_nacist($db,[$idUser])[$idUser] ?? [];
    cb_session_regenerate_after_login();
    $_SESSION['cb_user'] = [
        'id_user' => $idUser,
        'name' => (string)$user['jmeno'],
        'surname' => (string)$user['prijmeni'],
        'druhe_jmeno' => (string)($personal['druhe_jmeno'] ?? ''),
        'titul_za' => (string)($personal['titul_za'] ?? ''),
        'email' => (string)$user['email'],
        'telefon' => (string)($user['telefon'] ?? ''),
        'active' => (bool)$user['aktivni'],
        'roles' => [],
        'sloty' => [],
    ];
    cb_session_bind_after_login();
    require_once __DIR__ . '/../db/db_user.php';
    require_once __DIR__ . '/../db/db_prava.php';
    require_once __DIR__ . '/../db/db_login_zapis.php';
    cb_db_ensure_user_set($db, $idUser);
    cb_db_prava_nacti_do_session($db, $idUser);
    $idLogin = cb_db_insert_login_and_spy($db, $idUser);
    try {
        cb_pc_session_activate($db, $idUser, $idLogin);
    } catch (Throwable $e) {
        cb_db_clear_online_login_flags($db, $idUser, $idLogin);
        cb_pc_session_revoke_current($db,'evidence_prihlaseni_chyba');
        throw $e;
    }
    require_once __DIR__ . '/../db/db_login_blok_info.php';
    cb_db_fill_login_info_session($db, $idUser, $idLogin);
    cb_login_load_settings_to_session($idUser);
    $_SESSION['login_ok'] = 1;
    // Pouze dokončení opraveným tokem vydává relaci nové bezpečnostní verze.
    $_SESSION['cb_auth_policy'] = 2;
    unset($_SESSION['cb_pin_ceka'], $_SESSION['cb_pin_zprava']);
    unset($_SESSION['cb_auth_ok'], $_SESSION['cb_2fa_token'], $_SESSION['cb_token'], $_SESSION['cb_prvni_vstup_user_id'], $_SESSION['cb_prvni_vstup_platnost_do'], $_SESSION['cb_local_login_user_id'], $_SESSION['cb_2fa_obnova_registrace']);
    $_SESSION['cb_timeout_min'] = 360;
    $_SESSION['cb_session_start_ts'] = time();
    $_SESSION['cb_last_activity_ts'] = $_SESSION['cb_session_start_ts'];
    $_SESSION['cb_activity_policy'] = 'idle6h';
    try {
        // Evidence používá skutečný začátek session; její chyba musí projít stejným bezpečným úklidem.
        cb_db_login_aktivita_ulozit($db, $idUser, $idLogin, date('Y-m-d H:i:s', $_SESSION['cb_last_activity_ts']),
            cb_login_platnost_do($_SESSION['cb_last_activity_ts'])->format('Y-m-d H:i:s'));
        cb_prebrani_prav_po_loginu($db, $idUser);
        // Úspěch zapisujeme až po všech povinných krocích, nikoli před případným selháním dokončení.
        cb_zarizeni_udalost($db,'is',$idUser,1,null,'prihlaseni_dokonceno',
            (string)($_SESSION['cb_login_metoda']??'overeny_vstup'),$idUser,$idLogin);
        unset($_SESSION['cb_pin_metoda']);
    } catch (Throwable $error) {
        // Chybne prevzeti nesmi nechat otevrenou session s plnymi adminskymi pravy.
        cb_db_clear_online_login_flags($db, $idUser, $idLogin);
        cb_pc_session_revoke_current($db, 'prebrani_prav_chyba');
        cb_session_forget_auth();
        throw $error;
    }
    // Nova session musi dorazit do prohlizece drive nez zacne pomaly import.
    $_SESSION['cb_restia_po_loginu'] = 1;
    return true;
}

/* Zahaji lokalni login a vrati prime presmerovani pro overeni na stejnem mobilu. */
function cb_lokalni_login_zahaj(mysqli $db, array $user, string $deviceEndpoint = ''): ?string
{
    $_SESSION['cb_login_metoda']='heslo';
    unset($_SESSION['cb_2fa_obnova_registrace']);
    if ((int)($user['aktivni'] ?? 0) !== 1) {
        throw new RuntimeException('Osoba je v HR neaktivní a nemůže se přihlásit do IS.');
    }
    $idUser = (int)$user['id_user'];
    // Nastaveni se cte z uctu; PIN nevylucuje odeslani notifikace a nezavisi na ID osoby.
    $on2fa = 1;
    $row = $db->query('SELECT on_2fa FROM set_system WHERE id_set=1 LIMIT 1')->fetch_assoc();
    if (is_array($row)) { $on2fa = (int)$row['on_2fa']; }
    // Stejný registrovaný prohlížeč již dokazuje druhý faktor. Povinnou první změnu PINu nadále hlídá centrální dokončení.
    $knownDevice = cb_duveryhodne_zarizeni_cookie_id($db, $idUser, $deviceCookieReason);
    $cookie=(string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]??'');
    // Tato funkce se volá až po správném hesle; obnova nikdy nevychází jen z čitelného ID v cookie.
    $recover=$knownDevice>0 ? $knownDevice : cb_duveryhodne_zarizeni_cookie_id($db,$idUser,$recoverReason,true);
    // Název patří ke skutečně ověřené cookie tohoto požadavku, nikoli jen k účtu nebo modelu telefonu.
    if($knownDevice>0)cb_telefon_prohlizec_zaznamenej($db,$idUser,$knownDevice);
    if($recover>0)cb_zarizeni_opravneni($db,'is',$idUser,1,$recover,(string)($_POST['oznameni_stav']??'unknown'));
    cb_zarizeni_udalost($db,'is',$idUser,1,$recover?:null,'cookie_posouzena',$deviceCookieReason,$idUser,null,'',$knownDevice>0?'platna':'odmitnuta');
    if($recover>0 && (str_starts_with($cookie,'v2.') || $knownDevice===0 || (int)(explode('.',$cookie)[2]??0)<time()+30*86400)){
        if(!cb_duveryhodne_zarizeni_uloz_cookie($db,$idUser,$recover,'prihlaseni')) throw new RuntimeException(cb_duveryhodne_zarizeni_chyba_ulozeni());
        cb_zarizeni_udalost($db,'is',$idUser,1,$recover,'cookie_obnova_vydana',$knownDevice>0?'Převod nebo prodloužení platného podepsaného dokladu.':'Po správném hesle ověřen podpis prošlého dokladu.',$idUser);
        $knownDevice=$recover;
    }
    if ($knownDevice > 0 && $on2fa === 1 && (string)($GLOBALS['PROSTREDI'] ?? '') !== 'LOCAL') {
        $_SESSION['cb_login_metoda']='heslo_registrovany_telefon';
        if (cb_prvni_vstup_dokonci_login($db, $user)) $_SESSION['cb_duveryhodne_zarizeni_nacitam'] = 1;
        return cb_login_url();
    }
    $pinSettings = cb_pin_nastaveni($db, $idUser);
    if ($pinSettings !== null && cb_pin_nastaven($pinSettings)) {
        cb_pin_zahaj($db, $user, (string)($GLOBALS['PROSTREDI'] ?? '') !== 'LOCAL' && $on2fa === 1);
        return cb_login_url();
    }
    $personal = cb_osoby_nacist($db,[$idUser])[$idUser] ?? [];
    $_SESSION['cb_user'] = ['id_user' => $idUser, 'name' => (string)$user['jmeno'], 'surname' => (string)$user['prijmeni'],
        'druhe_jmeno'=>(string)($personal['druhe_jmeno']??''),'titul_za'=>(string)($personal['titul_za']??''),
        'email' => (string)$user['email'], 'telefon' => (string)($user['telefon'] ?? ''), 'active' => true, 'roles' => [], 'sloty' => []];
    $_SESSION['cb_auth_ok'] = 1;
    $_SESSION['cb_local_login_user_id'] = $idUser;
    require_once __DIR__ . '/../db/db_user.php';
    cb_db_ensure_user_set($db, $idUser);
    if ((string)($GLOBALS['PROSTREDI'] ?? '') === 'LOCAL' || $on2fa !== 1) {
        $_SESSION['cb_login_metoda']='heslo_bez_2fa_dle_nastaveni';
        cb_prvni_vstup_dokonci_login($db, $user);
        return null;
    }

    $idZarizeni = cb_duveryhodne_zarizeni_aktivni_id($db, $idUser);
    if ($idZarizeni <= 0) {
        require_once __DIR__ . '/push_odber.php';
        // Obnova funguje i pri novem pokusu o login po predchozim zjisteni zanikleho odberu.
        if (cb_push_obnova_drivejsi_registrace($db, $idUser)) $_SESSION['cb_2fa_obnova_registrace'] = 1;
        return null;
    }

    if (cb_duveryhodne_zarizeni_cookie_id($db, $idUser) === $idZarizeni) {
        cb_prvni_vstup_dokonci_login($db, $user);
        $_SESSION['cb_duveryhodne_zarizeni_nacitam'] = 1;
        return cb_login_url();
    }

    // Jediná úzká stopa pro nerozpoznaný mobil: proč neprošla stávající cookie. O přístupu nerozhoduje.
    if (($_SESSION['wait_spy_info']['typ'] ?? '') === 'mobil') {
        try {
            require_once __DIR__.'/../db/zapis_log_chyby.php';
            $cookieName = cb_duveryhodne_zarizeni_cookie_nazev();
            $data = ['id_zarizeni'=>$idZarizeni, 'duvod'=>$deviceCookieReason,
                'ocekavana_cookie'=>$cookieName, 'https_cookie'=>(bool)session_get_cookie_params()['secure'],
                'bezna_cookie_pritomna'=>isset($_COOKIE['cb_duveryhodne_zarizeni']),
                'host_cookie_pritomna'=>isset($_COOKIE['__Host-cb_duveryhodne_zarizeni'])];
            db_zapis_log_chyby($db,$idUser,'LOGIN','Rozpoznání registrovaného telefonu','LOGIN_DEVICE_COOKIE',
                'Registrovaný mobil nerozpoznán: '.$deviceCookieReason,null,__FILE__,null,null,
                json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),sendPush:false);
        } catch (Throwable $error) {
            // Selhání diagnostiky nesmí změnit ani přerušit původní bezpečný přihlašovací tok.
            error_log('Přihlášení: důvod nerozpoznání mobilu se nepodařilo zaznamenat.');
        }
    }
    // Endpoint zaslaný klientem není důkaz držení telefonu; neotevírá schvalovací stránku ani nezakládá důvěru.
    $token = bin2hex(random_bytes(32));
    $_SESSION['cb_login_metoda']='heslo_schvaleni_telefonem';
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '')) ?: 'UNKNOWN';
    $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: null;
    $limit = defined('CB_2FA_LIMIT_SEC') ? max(1, (int)CB_2FA_LIMIT_SEC) : 60;
    $stmt = $db->prepare("INSERT INTO push_login_2fa (id_user, token, stav, ip, prohlizec, vytvoreno, vyprsi, rozhodnuto, id_zarizeni) VALUES (?, ?, 'ceka', ?, ?, NOW(), (NOW() + INTERVAL ? SECOND), NULL, ?)");
    $stmt->bind_param('isssii', $idUser, $token, $ip, $ua, $limit, $idZarizeni);
    $stmt->execute();
    $stmt->close();
    $_SESSION['cb_2fa_token'] = $token;
    $_SESSION['cb_2fa_push_odeslan'] = false;
    unset($_SESSION['cb_auth_ok']);

    require_once __DIR__ . '/../notifikace/notifikace_2fa.php';
    try { $_SESSION['cb_2fa_push_odeslan'] = cb_push_send_2fa($idUser, $token); }
    catch (Throwable $pushError) {
        // Výpadek transportu nezruší bezpečnou QR výzvu pro dříve ověřený prohlížeč ani nabídku e-mailové obnovy.
        try{cb_push_audit_try_insert($idUser,$idZarizeni,'2fa_login','fail',null,get_class($pushError).': '.$pushError->getMessage());}
        catch(Throwable $auditError){error_log('2FA: výsledek transportu se nepodařilo uložit do DB; user='.$idUser.'; device='.$idZarizeni);}
        error_log('2FA: notifikaci se nepodařilo odeslat.');
    }
    return null;
}

/* Ulozi udaje a heslo zadane pri prvnim vstupu. */
function cb_prvni_vstup_uloz(mysqli $db, array $post): void
{
    if (cb_prvni_vstup_zbyva() <= 0) {
        throw new RuntimeException('Čas pro nastavení hesla vypršel. Přihlaste se znovu.');
    }
    $idUser = (int)($_SESSION['cb_prvni_vstup_user_id'] ?? 0);
    $user = cb_prvni_vstup_user($db, $idUser);
    $email = trim((string)($post['email'] ?? ''));
    $heslo = (string)($post['heslo'] ?? '');
    $hesloZnovu = (string)($post['heslo_znovu'] ?? '');
    if (!is_array($user) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Vyplňte platný přihlašovací e-mail.');
    }
    if (
        strlen($heslo) < 8
        || preg_match('/[a-z]/', $heslo) !== 1
        || preg_match('/[A-Z]/', $heslo) !== 1
        || preg_match('/[0-9]/', $heslo) !== 1
    ) {
        throw new RuntimeException('Heslo musí mít alespoň 8 znaků, malé a velké písmeno a číslici.');
    }
    if ($heslo !== $hesloZnovu) {
        throw new RuntimeException('Hesla se neshodují.');
    }
    $hash = password_hash($heslo, PASSWORD_DEFAULT);
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('UPDATE user SET email=?, heslo_hash=? WHERE id_user=? AND heslo_hash IS NULL');
        $stmt->bind_param('ssi', $email, $hash, $idUser);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            throw new RuntimeException('První vstup už byl dokončen.');
        }
        $stmt->close();
        $stmt = $db->prepare('UPDATE user_prvni_vstup_token SET pouzito=NOW() WHERE id_user=? AND pouzito IS NULL AND zruseno IS NULL');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $stmt->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    $user = cb_prvni_vstup_user($db, $idUser);
    if (!is_array($user)) {
        throw new RuntimeException('Uživatel po uložení neexistuje.');
    }
    cb_lokalni_login_zahaj($db, $user);
}
