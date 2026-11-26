<?php
// Samostatny kompaktni cteci prehled rozdilu reportu IS a Google s filtrem mesice, pobocky a rozbalenim neshod i spolecnych poznamek k vypoctum.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/config/secrets.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/format.php';
require_once __DIR__.'/../lib/rozdily_reportu_data.php';
require_once __DIR__.'/../lib/rozdily_reportu_poznamky.php';
if (!empty($_SESSION['login_ok']) && !cb_session_validate_after_login()) { cb_session_forget_auth(); }
if (empty($_SESSION['login_ok']) || !cb_rr_ma_pravo()) {
    http_response_code(empty($_SESSION['login_ok'])?401:403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Přístup odepřen';
    return;
}
// Neplatny filtr odmitneme srozumitelne; skutecne chyby databaze resi spolecna obsluha IS.
try {
    $rrData=cb_rr_data(db(),$_GET);
    $rrData['notes']=cb_rr_poznamky_stav(db());
} catch (InvalidArgumentException $rrError) {
    http_response_code(400);
    echo '<p class="txt_cervena">'.h($rrError->getMessage()).'</p>';
    return;
}
require __DIR__.'/../includes/rozdily_reportu_prehled.php';
