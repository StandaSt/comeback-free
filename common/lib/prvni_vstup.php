<?php
declare(strict_types=1);
// Udaje a zobrazovane jmeno osoby vcetne titulu sdili centralni cteci zdroj.
require_once __DIR__ . '/osoba_jmeno.php';

/*
 * Prvni vstup do IS.
 * Resi overeni pozvanky, ulozeni lokalniho hesla a pripravu identity.
 * Dokonceni loginu muze jednorazove aktivovat vyvojove prebrani prav USER 1.
 * Dokonceny login pouze naplanuje kontrolu Restie po nacteni prihlaseneho IS.
 * Pri novem ci dokoncenem loginu uklizi priznak obnovy registrace 2FA notifikaci.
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
        throw $e;
    }
    require_once __DIR__ . '/../db/db_login_blok_info.php';
    cb_db_fill_login_info_session($db, $idUser, $idLogin);
    cb_login_load_settings_to_session($idUser);
    $_SESSION['login_ok'] = 1;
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
    unset($_SESSION['cb_2fa_obnova_registrace']);
    if ((int)($user['aktivni'] ?? 0) !== 1) {
        throw new RuntimeException('Osoba je v HR neaktivní a nemůže se přihlásit do IS.');
    }
    $idUser = (int)$user['id_user'];
    // Nastaveni se cte z uctu; PIN nevylucuje odeslani notifikace a nezavisi na ID osoby.
    $on2fa = 1;
    $row = $db->query('SELECT on_2fa FROM set_system WHERE id_set=1 LIMIT 1')->fetch_assoc();
    if (is_array($row)) { $on2fa = (int)$row['on_2fa']; }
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

    $idAktualnihoZarizeni = cb_duveryhodne_zarizeni_podle_endpointu($db, $idUser, $deviceEndpoint);
    $stejneZarizeni = ($idAktualnihoZarizeni === $idZarizeni);
    $token = bin2hex(random_bytes(32));
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '')) ?: 'UNKNOWN';
    $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: null;
    $limit = defined('CB_2FA_LIMIT_SEC') ? max(1, (int)CB_2FA_LIMIT_SEC) : 60;
    $stmt = $db->prepare("INSERT INTO push_login_2fa (id_user, token, stav, ip, prohlizec, vytvoreno, vyprsi, rozhodnuto, id_zarizeni) VALUES (?, ?, 'ceka', ?, ?, NOW(), (NOW() + INTERVAL ? SECOND), NULL, ?)");
    $stmt->bind_param('isssii', $idUser, $token, $ip, $ua, $limit, $idZarizeni);
    $stmt->execute();
    $stmt->close();
    $_SESSION['cb_2fa_token'] = $token;
    unset($_SESSION['cb_auth_ok']);

    if ($stejneZarizeni) {
        return cb_module_url('provoz') . 'mobil/mobil_overeni.php?t=' . rawurlencode($token);
    }

    require_once __DIR__ . '/../notifikace/notifikace_2fa.php';
    cb_push_send_2fa($idUser, $token);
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
