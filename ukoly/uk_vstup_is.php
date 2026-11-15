<?php
declare(strict_types=1);
/* Co-Tým: zahájí standardní přihlášení IS s pevným, časově omezeným návratem do samostatné aplikace. */
require_once __DIR__ . '/uk_lib/uk_tym_auth.php';
header('Cache-Control: private, no-store');
// U již ověřeného účtu není důvod otevírat obal IS ani opakovat přihlášení.
if (!empty($_SESSION['login_ok']) && uk_tym_auth(db_connect())) {
    header('Location: ' . cb_root_url('ukoly/index.php'), true, 303);
    exit;
}
// Cíl se nikdy nepřebírá z URL návštěvníka; nemění se ověření účtu, práv ani telefonu.
$_SESSION['cb_login_target_app'] = ['app' => 'co_tym', 'do' => time() + 1800];
header('Location: ' . cb_root_url('index.php?m=ukoly'), true, 303);
