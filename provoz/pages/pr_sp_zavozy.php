<?php
declare(strict_types=1);
/* Stranka editoru zavozoveho kalendare: pouze cte data a pripravi formular pro
 * opravnenou pobocku. Ulozeni je oddelene v autorizovanem POST endpointu. */
require_once __DIR__ . '/../../common/lib/session_boot.php';
require_once __DIR__ . '/../../common/lib/app.php';
require_once __DIR__ . '/../db/pr_sp_zavozy.php';
if (empty($_SESSION['login_ok']) || !cb_session_validate_after_login() || !pr_sp_muze_editovat()) {
    http_response_code(403); echo '<p>Přístup odepřen.</p>'; return;
}
$spCalendarError = null;
try {
    $spDb = db();
    $spCalendarBranches = pr_sp_pristup_nacti($spDb, (int)($_SESSION['cb_user']['id_user'] ?? 0));
    if ($spCalendarBranches === []) throw new InvalidArgumentException('Nemáte přiřazenou dostupnou pobočku.');
    $spCalendarBranch = pr_sp_zavozy_int($_GET['sp_pob'] ?? array_key_first($spCalendarBranches), 1, PHP_INT_MAX, 'Pobočka');
    pr_sp_over_pobocku($spCalendarBranches, $spCalendarBranch);
    $spCalendarRows = pr_sp_zavozy_nacti($spDb, $spCalendarBranch);
    $spCalendarToday = date('Y-m-d');
    $spCalendarTomorrow = (new DateTimeImmutable($spCalendarToday))->modify('+1 day')->format('Y-m-d');
    $_SESSION['pr_sp_zavozy_token'] ??= bin2hex(random_bytes(24));
} catch (Throwable $e) {
    if ($e instanceof mysqli_sql_exception) error_log('Spotřeba surovin: kalendář závozů se nepodařilo načíst.');
    $spCalendarError = $e instanceof mysqli_sql_exception ? 'Kalendář se nepodařilo načíst.' : $e->getMessage();
}
?>
<link rel="stylesheet" href="<?= h(cb_module_asset_url('style/pr_sp_spotreba.css', 'provoz') . '?v=' . filemtime(__DIR__ . '/../style/pr_sp_spotreba.css')) ?>">
<section class="pr-sp" data-pr-sp>
<?php if ($spCalendarError !== null): ?>
  <p class="sp-alert" role="alert"><?= h($spCalendarError) ?></p>
<?php else:
    $spCalendarUrl = cb_root_url('index.php') . '?m=provoz&page=pr_sp_zavozy&sp_pob=' . $spCalendarBranch;
    $spCalendarBack = cb_root_url('index.php') . '?m=provoz&page=spotreba_surovin&sp_pob=' . $spCalendarBranch;
    $spCalendarAction = cb_module_asset_url('api/pr_sp_zavozy.php', 'provoz');
    require __DIR__ . '/../includes/pr_sp_zavozy.php';
endif; ?>
</section>
