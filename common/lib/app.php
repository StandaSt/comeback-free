<?php
// lib/app.php * Verze: V7 * Aktualizace: 06.05.2026
declare(strict_types=1);
// Zpřístupní společné knihovny a nastavení účtu; limit nečinnosti je šest hodin od poslední akce.
require_once __DIR__.'/osoba_jmeno.php';

/* Samostatny E-mail se zapojuje s vlastnim pravem 800 a udalostmi navigace.

 * lib/app.php
 * - zadna DB logika navic
 * - PROSTREDI (LOCAL / SERVER)
 * - BASE_PATH: urcene na ROOT projektu (kvuli primemu volani /lib/*.php)
 * - cb_url() vraci absolutni URL od rootu webu
 * - cb_header_info(): jedno misto pro technicka data do hlavicky (bez HTML)
 * - cb_format(): jednotny format hodnot urcenych pro zobrazeni uzivateli
 * - hr_schema.php: prechod mezi starymi a novymi nazvy HR tabulek bez vypadku aplikace
 * - Co-Link je platny modul PP i samostatny mobilni vstup ve vlastnim adresari
 * - Přihlášení zahájené ze samostatného Co-Týmu se vrací do něj, bez změny ověření účtu
 */

date_default_timezone_set('Europe/Prague');
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/chyby_bootstrap.php';
require_once __DIR__ . '/../config/constants.php';

if (!function_exists('h')) {
    function h(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('db')) {
    function db(): mysqli
    {
        static $conn = null;

        if ($conn instanceof mysqli) {
            return $conn;
        }

        require_once __DIR__ . '/../db/db_connect.php';
        $conn = db_connect();

        return $conn;
    }
}

require_once __DIR__ . '/db_akce_log.php';
require_once __DIR__ . '/format.php';
require_once __DIR__ . '/objednavka_cislo.php';
require_once __DIR__ . '/hr_schema.php';
require_once __DIR__ . '/sesn_kontrola.php';
require_once __DIR__ . '/sesn_regenerate.php';
require_once __DIR__ . '/prava.php';

// ====== PROSTREDI ======
$HOST = strtolower($_SERVER['HTTP_HOST'] ?? '');
$IS_CLI = (PHP_SAPI === 'cli');
$JE_LOCAL =
    ($HOST === 'localhost') ||
    str_starts_with($HOST, 'localhost:') ||
    ($HOST === '127.0.0.1') ||
    str_starts_with($HOST, '127.0.0.1:');

$PROSTREDI = 'SERVER';
if ($JE_LOCAL || $IS_CLI) {
    $PROSTREDI = 'LOCAL';
}

// ====== BASE_PATH (neprustrelne) ======
// 1) Primarne z URL: root projektu (funguje i kdyz se vola /lib/*.php primo)
$CB_MODULES = ['provoz', 'hr', 'smeny', 'ukoly', 'helpdesk', 'administrace', 'co_link', 'email'];
$scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
$baseFromUrl = '';
$CURRENT_MODULE = '';
if ($scriptName !== '') {
    $dir = str_replace('\\', '/', dirname($scriptName));
    $dir = ($dir === '/' ? '' : rtrim($dir, '/'));

    if ($dir !== '') {
        $parts = explode('/', trim($dir, '/'));
        foreach ($parts as $part) {
            if (in_array($part, $CB_MODULES, true)) {
                $CURRENT_MODULE = $part;
                break;
            }
        }

        $stripDirs = ['common', 'lib', 'pages', 'includes', 'mobil', 'modaly', 'notifikace'];
        while ($parts !== []) {
            $last = (string)end($parts);
            if (!in_array($last, $stripDirs, true) && !in_array($last, $CB_MODULES, true)) {
                break;
            }
            array_pop($parts);
        }
        $dir = $parts ? '/' . implode('/', $parts) : '';
    }

    $baseFromUrl = $dir;
}

if ($CURRENT_MODULE === '') {
    $hostParts = explode('.', $HOST);
    $hostModule = strtolower((string)($hostParts[0] ?? ''));
    if (in_array($hostModule, $CB_MODULES, true)) {
        $CURRENT_MODULE = $hostModule;
    }
}

$BASE_PATH = $baseFromUrl;

// 2) Fallback z FS (kdyz by SCRIPT_NAME nebyl pouzitelny)
if ($BASE_PATH === '') {
    $PROJECT_ROOT_FS = realpath(__DIR__ . '/../..') ?: '';
    $DOCROOT_FS = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';

    if ($PROJECT_ROOT_FS !== '' && $DOCROOT_FS !== '') {
        $pr = str_replace('\\', '/', $PROJECT_ROOT_FS);
        $dr = str_replace('\\', '/', $DOCROOT_FS);

        if (str_starts_with($pr, $dr)) {
            $suffix = substr($pr, strlen($dr));
            $suffix = str_replace('\\', '/', $suffix);
            $suffix = '/' . ltrim($suffix, '/');
            $BASE_PATH = rtrim($suffix, '/');
            if ($BASE_PATH === '/') {
                $BASE_PATH = '';
            }
        }
    }
}

function cb_url(string $path): string
{
    $cleanPath = ltrim($path, '/');
    $query = '';
    $queryPos = strpos($cleanPath, '?');
    if ($queryPos !== false) {
        $query = substr($cleanPath, $queryPos);
        $cleanPath = substr($cleanPath, 0, $queryPos);
    }
    if (in_array($cleanPath, ['provoz.php', 'hr.php', 'smeny.php'], true)) {
        return cb_root_url('index.php' . $query);
    }

    $module = cb_current_module();
    if ($module !== '') {
        return cb_current_module_url($path);
    }

    return cb_root_url($path);
}

function cb_root_url(string $path = ''): string
{
    global $BASE_PATH, $PROSTREDI;
    $path = '/' . ltrim($path, '/');
    $basePath = (string)$BASE_PATH;
    if ($basePath !== '') {
        return $basePath . $path;
    }
    return $path;
}

function cb_url_abs(string $path): string
{
    $url = cb_url($path);
    if (preg_match('~^https?://~i', $url) === 1) {
        return $url;
    }

    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $forwardedSsl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
    $isHttps =
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        $forwardedProto === 'https' ||
        $forwardedSsl === 'on';

    $scheme = $isHttps ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');

    return $scheme . '://' . $host . $url;
}

function cb_public_url(string $path = ''): string
{
    global $PROSTREDI, $BASE_PATH;

    $path = '/' . ltrim($path, '/');

    if ($PROSTREDI === 'LOCAL') {
        return cb_root_url('common' . $path);
    }

    return 'https://comebacks.cz/common' . $path;
}

function cb_public_url_abs(string $path = ''): string
{
    $url = cb_public_url($path);
    if (preg_match('~^https?://~i', $url) === 1) {
        return $url;
    }

    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $forwardedSsl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
    $isHttps =
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        $forwardedProto === 'https' ||
        $forwardedSsl === 'on';

    $scheme = $isHttps ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');

    return $scheme . '://' . $host . $url;
}

function cb_login_url(): string
{
    global $PROSTREDI;

    if ($PROSTREDI === 'LOCAL') {
        return cb_root_url('');
    }

    return 'https://comebacks.cz/';
}

/** Vrati koren platneho modulu, vcetne mobilniho adresare Co-Linku. */
function cb_module_url(string $module): string
{
    global $PROSTREDI;

    $module = strtolower(trim($module));
    if ($module === 'is') {
        $module = 'provoz';
    }
    if (!in_array($module, ['provoz', 'hr', 'smeny', 'ukoly', 'helpdesk', 'administrace', 'co_link', 'email'], true)) {
        $module = 'provoz';
    }

    if ($PROSTREDI === 'LOCAL') {
        $root = rtrim(cb_root_url(''), '/');
        return rtrim($root, '/') . '/' . $module . '/';
    }

    return 'https://comebacks.cz/' . $module . '/';
}

/** Odlisi modulovy vstup do PP od samostatneho mobilniho indexu Co-Linku. */
function cb_module_entry_file(string $module): string
{
    $module = strtolower(trim($module));
    if ($module === 'is') {
        $module = 'provoz';
    }

    return match ($module) {
        'hr' => 'hr.php',
        'smeny' => 'smeny.php',
        'ukoly' => 'ukoly.php',
        'helpdesk' => 'helpdesk.php',
        'administrace' => 'administrace.php',
        'co_link' => 'modul.php',
        'email' => 'modul.php',
        default => 'provoz.php',
    };
}

function cb_module_entry_url(string $module): string
{
    return cb_root_url('');
}

function cb_current_module(): string
{
    return (string)($GLOBALS['CURRENT_MODULE'] ?? '');
}

function cb_current_module_url(string $path = ''): string
{
    $module = cb_current_module();
    if ($module === '') {
        return cb_url($path);
    }

    return rtrim(cb_module_url($module), '/') . '/' . ltrim($path, '/');
}

function cb_module_asset_url(string $path, string $module = ''): string
{
    $module = strtolower(trim($module));
    if ($module === '') {
        $module = cb_current_module();
    }

    if ($module === 'is') {
        $module = 'provoz';
    }
    if (!in_array($module, ['provoz', 'hr', 'smeny'], true)) {
        return cb_url($path);
    }

    return rtrim(cb_module_url($module), '/') . '/' . ltrim($path, '/');
}

/** Zachova povoleny cil prihlaseni nebo uzivateluv posledni modul, vcetne Co-Linku. */
function cb_login_target_module(): string
{
    $module = strtolower(trim((string)($_SESSION['cb_login_target_module'] ?? '')));
    if ($module === '' || $module === 'provoz') {
        $module = strtolower(trim((string)cb_user_setting('aktivni_modul', 'provoz')));
    }
    if ($module === 'is') {
        $module = 'provoz';
    }
    if (!in_array($module, ['provoz', 'hr', 'smeny', 'ukoly', 'helpdesk', 'administrace', 'co_link', 'email'], true)) {
        return 'provoz';
    }

    return $module;
}

/** Krátkodobý pevný návrat do Co-Týmu zachová všechny standardní kroky přihlášení IS. */
function cb_login_target_url(): string
{
    $app = $_SESSION['cb_login_target_app'] ?? null;
    if (is_array($app) && ($app['app'] ?? '') === 'co_tym' && (int)($app['do'] ?? 0) > time()) {
        return cb_root_url('ukoly/index.php');
    }
    unset($_SESSION['cb_login_target_app']);
    return cb_module_entry_url(cb_login_target_module());
}

if (!function_exists('cb_system_settings_defaults')) {
    /**
     * @return array<string, int>
     */
    function cb_system_settings_defaults(): array
    {
        return [
            'restia_online' => 0,
            'on_2fa' => 1,
            'system_logout' => 20,
            'log_akce' => 0,
            'log_1' => 0,
            'log_2' => 0,
            'log_3' => 0,
            'log_4' => 0,
            'notif_chyby' => 0,
            'notif_bad_login' => 0,
        ];
    }
}

if (!function_exists('cb_store_system_settings')) {
    /**
     * @param array<string, mixed> $values
     */
    function cb_store_system_settings(array $values): void
    {
        $data = cb_system_settings_defaults();

        $data['restia_online'] = ((int)($values['restia_online'] ?? $data['restia_online']) === 1) ? 1 : 0;
        $data['on_2fa'] = ((int)($values['on_2fa'] ?? $data['on_2fa']) === 1) ? 1 : 0;

        $logout = (int)($values['system_logout'] ?? $data['system_logout']);
        if (!in_array($logout, [2, 5, 10, 15, 20, 30, 60], true)) {
            $logout = 20;
        }
        $data['system_logout'] = $logout;

        $data['log_akce'] = ((int)($values['log_akce'] ?? $data['log_akce']) === 1) ? 1 : 0;

        foreach (['log_1', 'log_2', 'log_3', 'log_4', 'notif_chyby', 'notif_bad_login'] as $logKey) {
            $data[$logKey] = ((int)($values[$logKey] ?? $data[$logKey]) === 1) ? 1 : 0;
        }

        $_SESSION['cb_system'] = $data;
        $_SESSION['cb_timeout_min'] = 360;
    }
}

if (!function_exists('cb_system_settings')) {
    /**
     * @return array<string, int>
     */
    function cb_system_settings(): array
    {
        if (!isset($_SESSION['cb_system']) || !is_array($_SESSION['cb_system'])) {
            cb_store_system_settings([]);
        }

        /** @var array<string, int> $settings */
        $settings = $_SESSION['cb_system'];
        return $settings;
    }
}

if (!function_exists('cb_system_setting')) {
    function cb_system_setting(string $key, mixed $default = null): mixed
    {
        $settings = cb_system_settings();
        return $settings[$key] ?? $default;
    }
}

if (!function_exists('cb_user_settings_defaults')) {
    /**
     * @return array<string, mixed>
     */
    function cb_user_settings_defaults(): array
    {
        return [
            'pismo' => 2,
            'dark' => 0,
            'aktivni_modul' => 'provoz',
        ];
    }
}

if (!function_exists('cb_store_user_settings')) {
    /**
     * Obnovi nastaveni session a prijme pouze zname moduly vcetne Co-Linku.
     * @param array<string, mixed> $values
     */
    function cb_store_user_settings(array $values): void
    {
        $current = [];
        if (isset($_SESSION['cb_user_settings']) && is_array($_SESSION['cb_user_settings'])) {
            $current = $_SESSION['cb_user_settings'];
        }

        $data = array_merge(cb_user_settings_defaults(), $current);

        $pismo = (int)($values['pismo'] ?? $data['pismo']);
        if (!in_array($pismo, [1, 2, 3], true)) {
            $pismo = 2;
        }
        $data['pismo'] = $pismo;

        $dark = (int)($values['dark'] ?? $data['dark']);
        $data['dark'] = max(0, min(6, $dark));

        $aktivniModul = strtolower(trim((string)($values['aktivni_modul'] ?? $data['aktivni_modul'])));
        if ($aktivniModul === 'is') {
            $aktivniModul = 'provoz';
        }
        if (!in_array($aktivniModul, ['provoz', 'hr', 'smeny', 'ukoly', 'helpdesk', 'administrace', 'co_link', 'email'], true)) {
            $aktivniModul = 'provoz';
        }
        $data['aktivni_modul'] = $aktivniModul;

        $_SESSION['cb_user_settings'] = $data;
        $_SESSION['cb_timeout_min'] = 360;
    }
}

if (!function_exists('cb_user_settings')) {
    /**
     * @return array<string, mixed>
     */
    function cb_user_settings(): array
    {
        if (!isset($_SESSION['cb_user_settings']) || !is_array($_SESSION['cb_user_settings'])) {
            cb_store_user_settings([]);
        }

        /** @var array<string, mixed> $settings */
        $settings = $_SESSION['cb_user_settings'];
        return $settings;
    }
}

if (!function_exists('cb_user_setting')) {
    function cb_user_setting(string $key, mixed $default = null): mixed
    {
        $settings = cb_user_settings();
        return $settings[$key] ?? $default;
    }
}

if (!function_exists('cb_clean_query_array')) {
    /**
     * Odstrani prazdne/default query hodnoty (rekurzivne i pro pole).
     *
     * @param array<string,mixed> $params
     * @param array<string,mixed> $defaults
     * @return array<string,mixed>
     */
    function cb_clean_query_array(array $params, array $defaults = []): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $cleanNested = cb_clean_query_array($value, []);
                if ($cleanNested !== []) {
                    $out[(string)$key] = $cleanNested;
                }
                continue;
            }

            if ($value === null) {
                continue;
            }

            $v = trim((string)$value);
            if ($v === '') {
                continue;
            }

            if (array_key_exists((string)$key, $defaults)) {
                $d = trim((string)$defaults[(string)$key]);
                if ($v === $d) {
                    continue;
                }
            }

            $out[(string)$key] = $v;
        }

        return $out;
    }
}

if (!function_exists('cb_url_query')) {
    /**
     * Sestavi URL s kanonickou query (bez prazdnych/default hodnot).
     *
     * @param array<string,mixed> $params
     * @param array<string,mixed> $defaults
     */
    function cb_url_query(string $path, array $params, array $defaults = []): string
    {
        $base = cb_url($path);
        $clean = cb_clean_query_array($params, $defaults);
        if ($clean === []) {
            return $base;
        }
        return $base . '?' . http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
    }
}

/**
 * Jedine misto pro technicke informace do hlavicky.
 */
function cb_header_info(): array
{
    $httpHost = (string)($_SERVER['HTTP_HOST'] ?? '---');
    $serverName = (string)(php_uname('n') ?: '---');
    $phpVersion = (string)PHP_VERSION;
    $aktualizace = date('j.n.Y H:i');

    $dbInfo = '---';
    if (isset($GLOBALS['SECRETS']) && is_array($GLOBALS['SECRETS'])) {
        $SECRETS = $GLOBALS['SECRETS'];
        if (isset($SECRETS['db']) && is_array($SECRETS['db'])) {
            $cfg = null;
            if (isset($GLOBALS['PROSTREDI']) && $GLOBALS['PROSTREDI'] === 'LOCAL') {
                $cfg = $SECRETS['db']['local'] ?? null;
            } else {
                $cfg = $SECRETS['db']['server'] ?? null;
            }

            if (is_array($cfg)) {
                $dbHost = trim((string)($cfg['host'] ?? ''));
                $dbName = trim((string)($cfg['name'] ?? ''));
                if ($dbHost !== '' && $dbName !== '') {
                    $dbInfo = $dbHost . ' / ' . $dbName;
                } elseif ($dbName !== '') {
                    $dbInfo = $dbName;
                } elseif ($dbHost !== '') {
                    $dbInfo = $dbHost;
                }
            }
        }
    }

    return [
        'server' => $serverName,
        'db' => $dbInfo,
        'host' => $httpHost,
        'aktualizace' => $aktualizace,
        'php' => $phpVersion,
    ];
}

/* lib/app.php * Verze: V7 * Aktualizace: 06.05.2026 */
// Konec souboru
