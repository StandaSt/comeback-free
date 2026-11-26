<?php
declare(strict_types=1);

/* Integrační ověření rozsahu 223 nad lokální DB, výhradně v transakci READ ONLY.
 * Práva se simulují pouze v paměti; nemění uživatele, role, data ani schéma.
 * Spuštění: php www/common/testy/pobocky_pravo_223_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/secrets.php';
require_once __DIR__ . '/../lib/prava.php';
require_once __DIR__ . '/../db/db_user_pobocka.php';
require_once __DIR__ . '/../../provoz/lib/format_datum_cas.php';
require_once __DIR__ . '/../../provoz/lib/denni_report_data.php';
require_once __DIR__ . '/../../provoz/lib/archiv_reportu_data.php';
require_once __DIR__ . '/../../provoz/lib/kontrola_reportu_data.php';
require_once __DIR__ . '/../../provoz/lib/denni_report_vyroba.php';
require_once __DIR__ . '/../../hr/hr_db/hr_zamestnanci_pristup.php';

date_default_timezone_set('Europe/Prague');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$cfg = $SECRETS['db']['local'];
$db = new mysqli('127.0.0.1', $cfg['user'], $cfg['pass'], $cfg['name'], 3308);
$db->set_charset('utf8mb4');
$db->query('START TRANSACTION READ ONLY');
$checks = 0;
// Kontroly hodnotí skutečné veřejné funkce a SQL výsledky, nikoli jen text implementace.
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
try {
    $requestedUser = 0;
    foreach ($argv as $arg) if (preg_match('/^--user=(\d+)$/D', $arg, $match)) $requestedUser = (int)$match[1];
    $userFilter = $requestedUser > 0 ? ' AND p.id_user=' . $requestedUser : '';
    $viewer = $db->query('SELECT p.id_user,p.id_firma FROM hr_person p JOIN hr_pristupovy_profil r ON r.id_person=p.id_person WHERE p.aktivni=1 AND r.id_role=9' . $userFilter . ' ORDER BY p.id_user DESC LIMIT 1')->fetch_assoc();
    if (!$viewer) throw new RuntimeException('Test potřebuje aktivní osobu s rolí Zaměstnanec.');
    $user = (int)$viewer['id_user'];
    $firm = (int)$viewer['id_firma'];
    $_SESSION = ['cb_user'=>['id_user'=>$user], 'prava_stav'=>[200=>1,201=>1,202=>1,203=>1,204=>1,223=>1,300=>1,320=>1], 'prava'=>[200=>1,202=>1,300=>1], 'prava_vyjimky'=>[]];
    $ordinary = cb_reporty_pristup_nacti($db, $user);
    $check($ordinary['branches'] === [], 'Bez 223 zůstává zaměstnanci původní archivní rozsah.');
    $check(cb_pobocky_223_firma($db, $user) === 0, 'Nepřidělené právo nezpřístupní celou firmu.');

    $_SESSION['prava'][223] = 1;
    $renderSession = $_SESSION;
    $expected = array_map('intval', array_column($db->query('SELECT id_pob FROM pobocka WHERE aktivni=1 AND prvni_obj IS NOT NULL AND prvni_obj<=CURDATE() AND id_firma='.$firm)->fetch_all(MYSQLI_ASSOC), 'id_pob'));
    $scope = cb_reporty_pristup_nacti($db, $user);
    $actual = array_map('intval', array_keys($scope['branches'])); sort($actual); sort($expected);
    $check($expected !== [] && $actual === $expected, '223 otevře zaměstnanci všechny provozované pobočky firmy.');
    $check(!$scope['own_reports'], 'Autorství nesmí obejít hranici firmy držitele 223.');
    $archive = cb_archiv_reportu_data($db, []);
    $check($archive['error'] === '' && count($archive['branches']) === count($expected) && $archive['total'] > 0, 'Skutečná datová funkce archivu nabídne pobočky a reporty.');
    $check(!cb_pravo_ma(201) && !cb_pravo_ma(203) && !cb_pravo_ma(204), '223 nepřidává práva k zobrazení denního formuláře ani k zápisu.');
    $branch = $expected[0];
    $check(cb_pobocky_223_ma_pobocku($db, $user, $branch), 'Přímá kontrola přijme vlastní pobočku.');
    $check(cb_db_user_ma_pobocku($db, $user, $branch, true), 'Společná kontrola Provozu přijme vlastní pobočku.');
    $check(cb_kontrola_reportu_branch($db, $user, $branch) !== null, 'Kontrola reportů používá rozsah 223.');
    $check(cb_pobocka_provoz_branch($db, $branch, $user) !== null, 'Nastavení reportu používá rozsah 223.');
    $check(hr_zamestnanci_firmy($db, $user) === [$firm], 'HR zůstává ve vlastní firmě.');
    $hrSql = hr_zamestnanci_pobocka_sql($db, $user);
    $check($db->query('SELECT COUNT(*) FROM hr_person p WHERE p.id_firma<>'.$firm.' AND '.$hrSql)->fetch_row()[0] == 0, 'HR SQL nevydá osobu cizí firmy.');
    $check((int)$db->query('SELECT COUNT(*) FROM hr_person p WHERE p.id_firma='.$firm.' AND p.testovaci=0 AND NOT ('.$hrSql.')')->fetch_row()[0] === 0, 'HR SQL zahrne všechny běžné osoby vlastní firmy.');
    $check(count(hr_main_pobocky_uzivatele($db, $user)) === count(cb_db_user_pobocky($db, $user, true)), 'HR požadavky nabídnou všechny aktivní firemní pobočky.');
    $_SESSION['prava'][320] = 1;
    $check(hr_zamestnanci_firmy($db, $user) === [$firm], '223 má přednost i při souběhu s neomezeným HR právem 320.');
    $_SESSION['prava_vyjimky'][320] = false;
    $check(hr_zamestnanci_pobocka_sql($db, $user) === $hrSql, 'Individuální zákaz 320 neruší samostatně udělený firemní rozsah 223.');
    $_SESSION['prava_stav'][223] = 0;
    $check(cb_pobocky_223_firma($db, $user) === 0, 'Vypnutá kontrola práva neotevře firmu všem.');
    unset($_SESSION['prava_stav'][223]);
    $check(cb_pobocky_223_firma($db, $user) === 0, 'Starší relace bez 223 zachová původní rozsah.');

    // Převzatý profil jiné firmy umožní otestovat hranici bez založení firmy nebo pobočky v DB.
    $_SESSION = ['login_ok'=>true, 'cb_user'=>['id_user'=>1], 'cb_prebrani_prav'=>['id_user_zdroj'=>$user, 'id_firma'=>$firm+100000, 'prava_stav'=>[223=>1], 'prava'=>[223=>1]]];
    $check(!cb_pobocky_223_ma_pobocku($db, 1, $branch), 'Snímek cizí firmy nesmí získat původní pobočku správce.');
    $check(cb_db_user_pobocky($db, 1, true) === [], 'Snímek cizí firmy nesmí přimíchat pobočky správce.');
    $check(cb_firemni_pristup_firmy($db, 1, true) === [$firm+100000], 'Firemní nastavení respektuje firmu převzatého profilu.');
    $check(!cb_firemni_pristup_ma_firmu($db, 1, $firm, true), 'Firemní zápis odmítne cizí firmu.');
    $check(cb_kontrola_reportu_branch($db, 1, $branch) === null, 'Přímá Kontrola reportů nepřevezme původní pracoviště správce.');
    $check(cb_pobocka_provoz_branch($db, $branch, 1) === null, 'Přímé nastavení reportu nepřevezme původní pracoviště správce.');
    if (in_array('--render', $argv, true)) {
        // Izolovaný CLI náhled načte skutečnou stránku; přihlášení je testovací, DB zůstává READ ONLY.
        function db(): mysqli { return $GLOBALS['db']; }
        function cb_session_validate_after_login(): bool { return true; }
        $_SESSION = $renderSession;
        $_SESSION['login_ok'] = true;
        $_GET = [];
        ob_start();
        require __DIR__ . '/../../provoz/pages/archiv_reportu.php';
        $html = ob_get_clean();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xpath = new DOMXPath($document);
        $check($xpath->query('//select[@name="ar_branch"]/option')->length === count($expected)+1, 'Skutečný HTML filtr archivu obsahuje všechny pobočky a volbu Vše.');
        $check($xpath->query('//tbody/tr/td/a[contains(@href,"zr_archive")]')->length > 0, 'Skutečná stránka vykreslí odkazy do detailů reportů.');
    }
    echo 'OK: '.$checks.' kontrol práva 223; uživatel '.$user.', archiv '.$archive['total'].' řádků, '.count($expected).' poboček.'.PHP_EOL;
} finally {
    $db->rollback();
}
