<?php
// Směruje ověřené dávky činnosti i obnovu šestihodinové platnosti skutečnou uživatelskou akcí.
/*
 * Ucel souboru: Hlavni vstup aplikace. Ridi prihlaseni, session, smerovani modulu
 * a casne zpracovani pozadavku pred jakymkoli HTML vystupem.
 * Jednorazovou kontrolu Restie po loginu vyrizuje az samostatny pozadavek nacteneho IS.
 * Selhání Restie po přihlášení předává jako upozornění bez přerušení práce v IS.
 * Samostatny blok Objednavek overuje pravo 220; objednavkovy blok Prehledu pouziva svou puvodni cestu.
 * Otazku na umisteni pobockoveho PC predava samostatnemu vstupu pred zobrazenim IS.
 * Přehled změn IS a jejich uložení vyřizuje před HTML společný vstup verzování.
 * Vyzvu PIN podle nastaveni uctu a povinnou prvni zmenu vyrizuje pred HTML oddeleny vstup.
 * Samostatné volby telefonu a odeslaný e-mail nikdy samy nevydávají přihlášení ani registraci.
 * Čtecí obnova hlavičky ukládá ověřenou session před výpočtem, aby neblokovala ostatní požadavky stejného uživatele.
 * Po odeslání resetovacího e-mailu zachová potvrzení namísto opakovaného formuláře.
 * Obnovu push odběru ověřeného telefonu vyřizuje před přihlášením bez změny jeho registrace.
 */
declare(strict_types=1);

require_once __DIR__ . '/common/lib/chyby_bootstrap.php';
require_once __DIR__ . '/common/lib/session_boot.php';
require_once __DIR__ . '/common/lib/ochrana_crf.php';
require_once __DIR__ . '/common/lib/app.php';
require_once __DIR__ . '/common/lib/system.php';
require_once __DIR__ . '/common/config/secrets.php';
require_once __DIR__ . '/common/lib/push_obnova_http.php';
require_once __DIR__ . '/common/lib/json_registrace.php';
require_once __DIR__ . '/common/lib/telefon_vstup.php';
if(($_GET['zavrit_telefon']??'')==='1'){
    if(empty($_SESSION['login_ok']) && !empty($_SESSION['cb_auth_ok']))cb_session_forget_auth();
    unset($_SESSION['cb_email_opakovat'],$_SESSION['cb_vstup_volba'],$_SESSION['cb_login_email_odeslan'],$_SESSION['cb_telefon_cekani']);
    header('Location: '.cb_login_url(),true,303);exit;
}
require_once __DIR__ . '/common/lib/prvni_vstup.php';
require_once __DIR__ . '/common/lib/prebrani_prav_handler.php';
require_once __DIR__ . '/common/lib/obnoveni_hesla.php';
require_once __DIR__ . '/common/lib/email_zmena.php';
require_once __DIR__ . '/common/lib/hr_user_sync.php';
require_once __DIR__ . '/common/lib/moduly.php';
require_once __DIR__ . '/common/lib/nastaveni_uzivatele.php';
require_once __DIR__ . '/common/lib/login_pin_vstup.php';
cb_pin_vstup();
// ID push oznámení uchováme i tehdy, když kontrola session přesměruje prošlé přihlášení.
require_once __DIR__ . '/smeny/sm_lib/sm_oznameni_navrat.php';
cb_smeny_oznameni_zapamatovat();

if (!isset($_GET['obnoveni_hesla'])) {
    cb_session_guard_entry();
}
require_once __DIR__ . '/provoz/lib/logout_handler.php';
// Odkaz z push směn přežije přihlášení i mezikrok důvěryhodného zařízení.
cb_smeny_oznameni_navrat();

// Akce prohlížeče obnoví limit až po kontrole dosud platné session a CRF ochrany.
if (!empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_SERVER['HTTP_X_COMEBACK_USER_ACTION'])) {
    cb_crf_vyzaduj();
    cb_session_aktivita_obnovit();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>true, 'server_ts'=>time(), 'session_end_ts'=>cb_session_aktivita_konec()], JSON_UNESCAPED_UNICODE);
    exit;
}

/* Heartbeat potvrzuje, ze prihlasene okno je stale otevrene a patri aktualni session zarizeni. */
if (
    !empty($_SESSION['login_ok'])
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_SERVER['HTTP_X_COMEBACK_HEARTBEAT'])
) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'server_ts' => time(), 'session_end_ts'=>cb_session_aktivita_konec()], JSON_UNESCAPED_UNICODE);
    exit;
}

/* Jednorazove zobrazi potvrzeni rychleho vstupu z duveryhodneho zarizeni. */
if (!empty($_SESSION['login_ok']) && !empty($_SESSION['cb_duveryhodne_zarizeni_nacitam'])) {
    unset($_SESSION['cb_duveryhodne_zarizeni_nacitam']);
    $cbDuveryhodneZarizeniTarget = cb_login_target_url();
    require __DIR__ . '/common/modaly/modal_nacitani_duveryhodneho_zarizeni.php';
    exit;
}

if (isset($_GET['potvrdit_email'])) {
    require __DIR__ . '/common/pages/potvrzeni_emailu.php';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['cb_action'] ?? '') === 'potvrdit_email') {
    try {
        $cbEmailZmena = cb_email_zmena_potvrd(db(), trim((string)($_POST['token'] ?? '')));
        $cbSessionUser = $_SESSION['cb_user'] ?? null;
        if (is_array($cbSessionUser) && (int)($cbSessionUser['id_user'] ?? 0) === (int)$cbEmailZmena['id_user']) {
            $_SESSION['cb_user']['email'] = (string)$cbEmailZmena['novy_email'];
        }
        $_SESSION['cb_flash'] = 'Přihlašovací e-mail byl změněn.';
    } catch (Throwable $e) {
        $_SESSION['cb_flash'] = cb_chyba_uzivatel($e, [
            'module' => 'SYSTEM',
            'action' => 'Potvrzení změny e-mailu',
            'allow_runtime_message' => true,
        ]);
    }
    header('Location: ' . cb_root_url(''), true, 303);
    exit;
}

if (!empty($_SESSION['login_ok'])) {
    // Pri nacteni IS pouze cteme stav osoby; konec smlouvy nesmi vypnout ucet.
    $cbIdentityId = (int)($_SESSION['cb_user']['id_user'] ?? 0);
    if (!cb_hr_session_profile_refresh(db(), $cbIdentityId)) {
        cb_session_invalidate_auth();
        if (cb_session_is_internal_request()) {
            http_response_code(401);
            exit;
        }
        header('Location: ' . cb_root_url(''));
        exit;
    }
    require_once __DIR__ . '/common/db/db_prava.php';
    $cbRightsUser = $_SESSION['cb_user'] ?? [];
    cb_db_prava_nacti_do_session(
        db(),
        is_array($cbRightsUser) ? (int)($cbRightsUser['id_user'] ?? 0) : 0
    );
}

if (!empty($_SESSION['login_ok']) && cb_crf_zapisova_metoda()) {
    cb_crf_vyzaduj();
}

// Potvrzeni PC ma vlastni vstup, kontrolu i sablonu; zde se pouze zapojuje do overene session.
require_once __DIR__ . '/common/lib/pobockove_pc_potvrzeni.php';
cb_pobockove_pc_vstup();

// Pozadavek sdili ochranu session a CRF; opakovane nacteni nesmi zakladat dalsi kontrolu po loginu.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (string)($_SERVER['HTTP_X_COMEBACK_RESTIA_AFTER_LOGIN'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $cbRestiaPoLoginu = !empty($_SESSION['cb_restia_po_loginu']);
    unset($_SESSION['cb_restia_po_loginu']);
    // Priznak ulozime a odemkneme relaci pred importem, aby IS mohl dal odpovidat.
    session_write_close();
    try {
        if ($cbRestiaPoLoginu) {
            cb_login_restia_kontrola();
        }
        echo json_encode(['ok' => true, 'checked' => $cbRestiaPoLoginu], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $error) {
        // Vypadek Restie nemeni dokoncene prihlaseni ani obsah nacteneho IS.
        error_log('Kontrola Restie po přihlášení: ' . $error->getMessage());
        echo json_encode(['ok' => false, 'checked' => false, 'error' => 'Selhala aktualizace dat z Restie.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
// Dávka aktivity má vlastní vstup; nesmí se vydávat za otevření stránky ani obnovovat zámek plánování.
if (($_GET['cb_aktivita'] ?? '') === '1') {
    require_once __DIR__.'/common/lib/user_aktivita.php';
    cb_aktivita_prijem();
    exit;
}
// Opusteni testu musi fungovat i bez prevzatych prav na modul Administrace.
cb_prebrani_prav_handle(db());

// Vlastní přihlašovací údaje mají společný vstup a nikdy se neukládají přes HR.
require_once __DIR__ . '/common/lib/profil.php';
cb_profil_vyrid_post();

// Sdělení mají vlastní tabulky a společný autorizovaný vstup nezávislý na modulu.
require_once __DIR__.'/common/lib/admin_sdeleni.php';
cb_sdeleni_vstup();

// Čtení změn je společné všem modulům; zápis navíc ověřuje práva 100 a 112.
require_once __DIR__ . '/common/lib/verzovani.php';
cb_verze_vstup();

$cbAuthOk = !empty($_SESSION['cb_auth_ok']);
$cb2faPending = !empty($_SESSION['cb_2fa_token']);

// Místní období má vlastní autorizovaný vstup a neukládá nic do user_set.
if (isset($_SERVER['HTTP_X_COMEBACK_PAGE_PERIOD'])) {
    require_once __DIR__ . '/common/lib/obdobi_stranky_vstup.php';
    cb_obdobi_stranky_vyrid_pozadavek();
    exit;
}

cb_nastaveni_uzivatele_vyrid_post();

// Osobní štítky hlavičky pouze čtou data; oprávnění se načetla společným loginovým tokem výše.
if (($_GET['cb_header_tags'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        echo json_encode(['ok'=>false], JSON_UNESCAPED_UNICODE);
    } else {
        try {
            require_once __DIR__ . '/common/lib/hlavicka_stitky.php';
            // Identita, PIN, profil i aktuální práva už prošly společným vstupem. Výpočet níže session pouze čte.
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            echo json_encode(['ok'=>true] + cb_hlavicka_stitky_data(db()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            cb_chyba_oznam($e, ['module'=>'SYSTEM','action'=>'Načtení štítků hlavičky']);
            http_response_code(500);
            echo json_encode(['ok'=>false], JSON_UNESCAPED_UNICODE);
        }
    }
    exit;
}

/* Otevre formular noveho hesla s jednorazove predvyplnenym emailem bez udaje v URL. */
if (empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['cb_action'] ?? '') === 'nove_heslo_formular') {
    $cbResetPrefillEmail = trim((string)($_POST['email'] ?? ''));
    if (filter_var($cbResetPrefillEmail, FILTER_VALIDATE_EMAIL) !== false) {
        $_SESSION['cb_password_reset_email_prefill'] = $cbResetPrefillEmail;
    } else {
        unset($_SESSION['cb_password_reset_email_prefill']);
    }
    unset($_SESSION['cb_2fa_token'], $_SESSION['cb_auth_ok']);
    header('Location: ' . cb_root_url('?zapomenute_heslo=1'), true, 303);
    exit;
}

if (empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['cb_action'] ?? '') === 'zapomenute_heslo') {
    try {
        unset($_SESSION['cb_reset_email_odeslan']);
        $cbResetEmailSent = cb_obnoveni_hesla_odeslat(db(), trim((string)($_POST['email'] ?? '')));
        // Potvrzení vzniká až po úspěšném odeslání a zůstane i po obnovení stránky.
        if($cbResetEmailSent)$_SESSION['cb_reset_email_odeslan']=['email'=>trim((string)$_POST['email'])];
        $_SESSION['cb_flash'] = $cbResetEmailSent
            ? 'E-mail byl odeslán'
            : "Neznámý E-mail,\nkontaktujte admina IS";
    } catch (Throwable $e) {
        $_SESSION['cb_flash'] = cb_chyba_uzivatel($e, [
            'module' => 'LOGIN',
            'action' => 'Odeslání obnovy hesla',
            'actor' => trim((string)($_POST['email'] ?? '')),
            'allow_runtime_message' => true,
        ]);
    }
    header('Location: ' . cb_root_url('?zapomenute_heslo=1'), true, 303);
    exit;
}

/* Ulozi obnovene heslo a vrati uzivatele k beznemu prihlaseni. */
if (empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['cb_action'] ?? '') === 'obnoveni_hesla_ulozit') {
    try {
        cb_obnoveni_hesla_uloz(db(), $_POST);
        $_SESSION['cb_flash'] = 'Nové heslo bylo uloženo. Nyní se přihlaste.';
    } catch (Throwable $e) {
        $_SESSION['cb_flash'] = cb_chyba_uzivatel($e, [
            'module' => 'LOGIN',
            'action' => 'Uložení nového hesla',
            'allow_runtime_message' => true,
        ]);
    }
    header('Location: ' . cb_root_url(''), true, 303);
    exit;
}

if (empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['cb_action'] ?? '') === 'prvni_vstup_ulozit') {
    try {
        cb_prvni_vstup_uloz(db(), $_POST);
        header('Location: ' . cb_login_target_url(), true, 303);
        exit;
    } catch (Throwable $e) {
        $_SESSION['cb_flash'] = cb_chyba_uzivatel($e, [
            'module' => 'LOGIN',
            'action' => 'Dokončení prvního vstupu',
            'allow_runtime_message' => true,
        ]);
        header('Location: ' . cb_root_url(''), true, 303);
        exit;
    }
}

/* Overi odkaz obnoveni hesla bez zahajeni prihlasovaciho toku. */
if (isset($_GET['obnoveni_hesla'])) {
    if (!cb_obnoveni_hesla_over_token(db(), trim((string)$_GET['obnoveni_hesla']))) {
        $_SESSION['cb_flash'] = 'Odkaz pro nastavení nového hesla není platný nebo již vypršel.';
        header('Location: ' . cb_root_url('?zapomenute_heslo=1'), true, 303);
        exit;
    }
    header('Location: ' . cb_root_url(''), true, 303);
    exit;
}

if (empty($_SESSION['login_ok']) && isset($_GET['prvni_vstup'])) {
    if (!cb_prvni_vstup_over_token(db(), trim((string)$_GET['prvni_vstup']))) {
        $_SESSION['cb_flash'] = 'Odkaz pro první vstup není platný nebo již vypršel.';
        header('Location: ' . cb_root_url(''), true, 303);
        exit;
    }
    header('Location: ' . cb_root_url(''), true, 303);
    exit;
}

if (
    !empty($_SESSION['login_ok'])
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'PUT'
    && isset($_SERVER['HTTP_X_COMEBACK_REPORT_PROMENNE'])
) {
    $GLOBALS['CURRENT_MODULE'] = 'provoz';
    define('CB_EMBEDDED_MODULE', 'provoz');
    require_once __DIR__ . '/provoz/lib/report_promenne.php';
    cb_report_promenne_handle_json_request();
    exit;
}

if (
    !empty($_SESSION['login_ok'])
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'PUT'
    && isset($_SERVER['HTTP_X_COMEBACK_POBOCKA_PROVOZ'])
) {
    $GLOBALS['CURRENT_MODULE'] = 'provoz';
    define('CB_EMBEDDED_MODULE', 'provoz');
    require_once __DIR__ . '/provoz/lib/pobocka_provoz.php';
    cb_pobocka_provoz_handle_json_request();
    exit;
}

if (!empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_SERVER['HTTP_X_COMEBACK_GN_BLOCK'])) {
    $cbGnModule = strtolower(trim((string)($_POST['module'] ?? '')));
    $cbGnPage = strtolower(trim((string)($_POST['page'] ?? '')));
    $cbGnBlock = strtolower(trim((string)($_POST['block'] ?? '')));
    if ($cbGnPage === 'dashboard') {
        $cbGnPage = 'prehled';
    }

    if (
        $cbGnModule === 'provoz'
        && $cbGnPage === 'prehled'
        // Reporty se obnovuji stejnou cestou i pri prechodu pres uzaverku v 05:00.
        && in_array($cbGnBlock, ['top_report', 'objednavky_online', 'uzivatele_online', 'denni_report_prehled'], true)
    ) {

        $GLOBALS['CURRENT_MODULE'] = 'provoz';
        define('CB_EMBEDDED_MODULE', 'provoz');
        header('Content-Type: text/html; charset=utf-8');
        echo '<div class="provoz_prehled_cell" data-pp-block="' . h($cbGnBlock) . '" data-gn="1">';
        require __DIR__ . '/provoz/bloky/' . $cbGnBlock . '.php';
        echo '</div>';
        exit;
    }

    if ($cbGnModule === 'provoz' && $cbGnPage === 'objednavky' && $cbGnBlock === 'objednavky_prehled') {
        require_once __DIR__ . '/provoz/lib/objednavky_prava.php';
        // Stejné omezení jako stránka a menu; nevztahuje se na objednavky_online v Přehledu.
        if (!cb_modul_ma_pristup('provoz') || !cb_objednavky_ma_pravo()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Nemáte právo zobrazit Objednávky.';
            exit;
        }

        $GLOBALS['CURRENT_MODULE'] = 'provoz';
        define('CB_EMBEDDED_MODULE', 'provoz');
        header('Content-Type: text/html; charset=utf-8');
        echo '<div class="provoz_objednavky_block" data-pp-block="objednavky_prehled" data-gn="1">';
        require __DIR__ . '/provoz/bloky/objednavky_prehled.php';
        echo '</div>';
        exit;
    }

    if ($cbGnModule === 'provoz' && $cbGnPage === 'kontrola_reportu' && $cbGnBlock === 'kontrola_reportu') {
        $GLOBALS['CURRENT_MODULE'] = 'provoz';
        define('CB_EMBEDDED_MODULE', 'provoz');
        require_once __DIR__ . '/provoz/lib/kontrola_reportu_data.php';
        $cbKontrolaPozadovanaPobocka = (int)($_SESSION['cb_kontrola_reportu_id_pob'] ?? 0);
        header('Content-Type: text/html; charset=utf-8');
        require __DIR__ . '/provoz/bloky/kontrola_reportu.php';
        exit;
    }

    http_response_code(404);
    exit;
}

// Nová činnost má vlastní ověřený vstup, který neotevírá stránku modulu ani jeho plánovací zámky.
if (isset($_GET['cinnost_modul'])) {
    require_once __DIR__.'/common/lib/cinnost_napojeni.php';
    cb_cinnost_napojeni_prijem(is_string($_GET['cinnost_modul'])?$_GET['cinnost_modul']:'');
    exit;
}
if (!empty($_SESSION['login_ok']) && (isset($_GET['helpdesk_action']) || isset($_POST['helpdesk_action']))) {
    cb_modul_nacti('helpdesk');
    exit;
}

if (
    !empty($_SESSION['login_ok'])
    && (
        isset($_SERVER['HTTP_X_COMEBACK_ADMIN_PRAVA'])
        || isset($_SERVER['HTTP_X_COMEBACK_ADMIN_INDIVIDUAL'])
        || isset($_SERVER['HTTP_X_COMEBACK_ADMIN_USER_DETAIL'])
    )
) {
    cb_modul_nacti('administrace');
    exit;
}

if (!empty($_SESSION['login_ok']) && isset($_SERVER['HTTP_X_COMEBACK_SHELL_MODULE'])) {
    $cbShellModule = strtolower(trim((string)($_POST['cb_shell_module'] ?? 'provoz')));
    $cbShellModule = cb_modul_normalizuj($cbShellModule);
    if ((string)($_SERVER['HTTP_X_COMEBACK_PP_ONLY'] ?? '') === '1' && !defined('CB_PP_ONLY')) {
        define('CB_PP_ONLY', true);
    }
    foreach ($_POST as $cbShellParamKey => $cbShellParamValue) {
        $cbShellParamKey = (string)$cbShellParamKey;
        if (str_starts_with($cbShellParamKey, 'cb_shell_') || $cbShellParamKey === 'cb_helpdesk_source_module') {
            continue;
        }
        if (is_array($cbShellParamValue)) {
            // Parametry odkazu typu filtr[nazev] PHP rozbalí do pole. Při interní
            // navigaci musí zůstat stejné jako při běžném GET požadavku.
            $_GET[$cbShellParamKey] = $cbShellParamValue;
        } elseif (is_scalar($cbShellParamValue) || $cbShellParamValue === null) {
            $_GET[$cbShellParamKey] = (string)$cbShellParamValue;
        }
    }
    if ($cbShellModule === 'helpdesk') {
        $cbHelpdeskSourceModule = strtolower(trim((string)($_POST['cb_helpdesk_source_module'] ?? $_SESSION['cb_helpdesk_source_module'] ?? 'provoz')));
        $cbHelpdeskSourceModule = in_array($cbHelpdeskSourceModule, ['provoz', 'hr', 'smeny', 'ukoly'], true) ? $cbHelpdeskSourceModule : 'provoz';
        $_SESSION['cb_helpdesk_source_module'] = $cbHelpdeskSourceModule;
    }

    header('Content-Type: text/html; charset=utf-8');

    $GLOBALS['CURRENT_MODULE'] = $cbShellModule;
    $cbShellOutputLevel = ob_get_level();
    ob_start();
    try {
        cb_modul_nacti($cbShellModule);
        ob_end_flush();
    } catch (Throwable $e) {
        while (ob_get_level() > $cbShellOutputLevel) {
            ob_end_clean();
        }

        $cbShellError = cb_chyba_uzivatel($e, [
            'module' => $cbShellModule,
            'action' => 'Načtení modulu',
        ]);

        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $cbShellError;
    }
    exit;
}

if (!empty($_SESSION['login_ok']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $cbPostedModule = strtolower(trim((string)($_GET['m'] ?? '')));
    // Kontrolu trzeb ulozime pred HTML i starsim presmerovanim POST v Provozu.
    if ($cbPostedModule === 'provoz' && (string)($_GET['page'] ?? '') === 'kontrola_trzeb') {
        require_once __DIR__ . '/provoz/lib/kontrola_trzeb_ulozeni.php';
        cb_kt_handle_post();
    }
    // Spravu pobocek vyridime pred HTML i starym PRG Provozu, aby se POST skutecne ulozil.
    if ($cbPostedModule === 'provoz' && (string)($_GET['page'] ?? '') === 'nastaveni_pobocky') {
        if (!cb_modul_ma_pristup('provoz')) {
            http_response_code(403);
            $cbNepovolenyModul = 'provoz';
            require __DIR__ . '/common/includes/modul_bez_pristupu.php';
            exit;
        }
        $GLOBALS['CURRENT_MODULE'] = 'provoz';
        define('CB_EMBEDDED_MODULE', 'provoz');
        require_once __DIR__ . '/provoz/lib/nastaveni_pobocky.php';
        cb_provoz_nastaveni_pobocky_handle_post();
        exit;
    }
    if (in_array($cbPostedModule, ['hr', 'smeny', 'administrace'], true)) {
        cb_modul_nacti($cbPostedModule);
        exit;
    }
}

if (!empty($_SESSION['login_ok'])) {
    $cbHasAsyncHeader = false;
    foreach (array_keys($_SERVER) as $cbServerKey) {
        if (strncmp((string)$cbServerKey, 'HTTP_X_COMEBACK_', 16) === 0) {
            $cbHasAsyncHeader = true;
            break;
        }
    }

    if ($cbHasAsyncHeader) {
        $cbAsyncModule = 'provoz';
        if ((string)($_SERVER['HTTP_X_COMEBACK_PARTIAL'] ?? '') === '1') {
            $cbAsyncModule = cb_modul_normalizuj(strtolower(trim((string)($_GET['m'] ?? 'provoz'))));
        }
        cb_modul_nacti($cbAsyncModule);
        exit;
    }
}

$cbLoginDbOk = false;
$cbLoginDbName = '---';

if (isset($SECRETS['db']) && is_array($SECRETS['db'])) {
    $cbLoginDbCfg = ($PROSTREDI === 'LOCAL')
        ? ($SECRETS['db']['local'] ?? null)
        : ($SECRETS['db']['server'] ?? null);

    if (is_array($cbLoginDbCfg)) {
        $cbLoginDbName = trim((string)($cbLoginDbCfg['name'] ?? ''));
        if ($cbLoginDbName === '') {
            $cbLoginDbName = '---';
        }
    }
}

try {
    $cbLoginDbConn = db();
    $cbLoginDbResult = $cbLoginDbConn->query('SELECT DATABASE() AS db_name');
    if ($cbLoginDbResult instanceof mysqli_result) {
        $cbLoginDbRow = $cbLoginDbResult->fetch_assoc();
        $cbLoginDbResult->free();
        $cbLoginDbRealName = trim((string)($cbLoginDbRow['db_name'] ?? ''));
        if ($cbLoginDbRealName !== '') {
            $cbLoginDbName = $cbLoginDbRealName;
        }
    }
    $cbLoginDbOk = true;
} catch (Throwable $e) {
    $cbLoginDbOk = false;
}

if (!empty($_SESSION['login_ok'])) {
    $cbInitialModuleRaw = isset($_GET['m'])
        ? (string)$_GET['m']
        : (string)cb_user_setting('aktivni_modul', 'provoz');
    $cbInitialModule = strtolower(trim($cbInitialModuleRaw));
    $cbInitialModule = cb_modul_normalizuj($cbInitialModule);

    $GLOBALS['CURRENT_MODULE'] = $cbInitialModule;
    require_once __DIR__ . '/provoz/lib/asset_url.php';

    require __DIR__ . '/common/lib/priprava_kostry_stranky.php';
    require __DIR__ . '/common/includes/kostra_stranky.php';
    exit;
}

$cbLoginBackgroundFiles = glob(__DIR__ . '/common/img/pozadi_login/login_pozadi_*.png');
$cbLoginBackgroundCount = is_array($cbLoginBackgroundFiles) ? count($cbLoginBackgroundFiles) : 0;
$cbLoginBackgroundUrl = cb_public_url('img/login_pozadi.png');
$cbLoginBackgroundLabel = '';
if ($cbLoginBackgroundCount > 0) {
    $cbLoginBackgroundIndex = random_int(1, $cbLoginBackgroundCount);
    $cbLoginBackgroundFile = __DIR__ . '/common/img/pozadi_login/login_pozadi_' . $cbLoginBackgroundIndex . '.png';
    $cbLoginBackgroundUrl = cb_public_url('img/pozadi_login/login_pozadi_' . $cbLoginBackgroundIndex . '.png?v=' . filemtime($cbLoginBackgroundFile));
    $cbLoginBackgroundLabel = $cbLoginBackgroundIndex . '/' . $cbLoginBackgroundCount;
}
?>
<!doctype html>
<html lang="cs">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Comeback - přihlášení</title>
  <link rel="icon" type="image/png" href="<?= h(cb_public_url('img/logo_comeback.png')) ?>">
<link rel="stylesheet" href="<?= h(cb_public_url('style/modal_alert.css?v=' . filemtime(__DIR__ . '/common/style/modal_alert.css'))) ?>">
</head>
<body class="modal-page modal-login-page" style="--cb-login-bg: url('<?= h($cbLoginBackgroundUrl) ?>');">
<div class="modal-login-container">
<?php
if (!empty($_SESSION['cb_login_email_odeslan'])) {
    require_once __DIR__ . '/common/modaly/modal_login_email_odeslan.php';
} elseif (!empty($_SESSION['cb_vstup_volba'])) {
    require_once __DIR__ . '/common/modaly/modal_telefon_volba.php';
} elseif ($cb2faPending) {
    require_once __DIR__ . '/common/modaly/modal_overeni.php';
} elseif (cb_obnoveni_hesla_zbyva() > 0) {
    require_once __DIR__ . '/common/modaly/modal_obnoveni_hesla.php';
} elseif (cb_prvni_vstup_zbyva() > 0) {
    require_once __DIR__ . '/common/modaly/modal_prvni_vstup.php';
} elseif ($cbAuthOk) {
    require_once __DIR__ . '/common/lib/kontrola_registrace.php';
    if (!empty($_SESSION['login_ok'])) {
        echo '<script>window.location.href=' . json_encode(cb_login_target_url(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';</script>';
    }
} elseif (isset($_GET['zapomenute_heslo'])) {
    require_once __DIR__ . '/common/modaly/modal_ztracene_heslo.php';
} else {
    // Výslovný návrat k přihlášení ukončí zobrazení potvrzení resetovacího e-mailu.
    unset($_SESSION['cb_reset_email_odeslan']);
    require_once __DIR__ . '/common/modaly/modal_login.php';
}
?>
</div>
</body>
</html>
