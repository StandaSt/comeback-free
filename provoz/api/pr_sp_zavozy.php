<?php
declare(strict_types=1);
/* Autorizovany POST editoru zavozu: kontrola relace, skutecneho prava 224, CSRF,
 * rozsahu pobocky a otisku kalendare. GET nikdy nezapisuje. */
require_once __DIR__ . '/../../common/lib/session_boot.php';
require_once __DIR__ . '/../../common/lib/app.php';
require_once __DIR__ . '/../../common/db/db_prava.php';
require_once __DIR__ . '/../db/pr_sp_zavozy.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new RuntimeException('Použijte POST.', 405);
    if (empty($_SESSION['login_ok']) || !cb_session_validate_after_login()) throw new RuntimeException('Přihlaste se znovu.', 401);
    $token = $_POST['token'] ?? null;
    if (!is_string($token) || empty($_SESSION['pr_sp_zavozy_token']) || !hash_equals($_SESSION['pr_sp_zavozy_token'], $token)) throw new RuntimeException('Neplatný bezpečnostní token.', 403);
    if (!pr_sp_muze_editovat()) throw new RuntimeException('Chybí právo 224.', 403);
    $db = db(); $user = (int)($_SESSION['cb_user']['id_user'] ?? 0);
    $profile = cb_prebrani_prav_profil($user);
    if (!pr_sp_zapis_prava($profile ?? cb_db_prava_cti($db, $user))) throw new RuntimeException('Oprávnění k editaci již není platné.', 403);
    $branch = pr_sp_zavozy_int($_POST['branch'] ?? '', 1, PHP_INT_MAX, 'Pobočka');
    $expected = $_POST['version'] ?? null;
    if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)) throw new InvalidArgumentException('Neplatný otisk kalendáře.');
    pr_sp_zavozy_uloz($db, $branch, $_POST, $expected, date('Y-m-d'));
    echo json_encode(['ok' => true, 'message' => 'Závozový kalendář byl uložen.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(in_array($e->getCode(), [401,403,405,409], true) ? $e->getCode() : 400);
    if ($e instanceof mysqli_sql_exception) error_log('Spotřeba surovin: zápis kalendáře závozů selhal.');
    echo json_encode(['ok' => false, 'message' => $e instanceof mysqli_sql_exception ? 'Kalendář se nepodařilo uložit.' : $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
