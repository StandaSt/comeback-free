<?php
// Samostatný POST editor receptur: nové verze pouze v povolené pobočce, s CSRF a kontrolou souběhu.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/db/db_prava.php';
require_once __DIR__.'/../db/pr_sp_konfigurace.php';
require_once __DIR__.'/../db/pr_sp_receptury_zapis.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { throw new RuntimeException('Použijte POST.',405); }
    if (empty($_SESSION['login_ok']) || !cb_session_validate_after_login()) { throw new RuntimeException('Přihlaste se znovu.',401); }
    if (!pr_sp_muze_editovat()) { throw new RuntimeException('Chybí právo 224.',403); }
    $token=$_POST['token']??null;
    if (!is_string($token) || empty($_SESSION['pr_sp_token']) || !hash_equals($_SESSION['pr_sp_token'],$token)) { throw new RuntimeException('Neplatný bezpečnostní token.',403); }
    $db=db(); $user=(int)($_SESSION['cb_user']['id_user']??0);
    $profile=cb_prebrani_prav_profil($user);
    $rights=$profile===null?cb_db_prava_cti($db,$user):$profile;
    if (!pr_sp_zapis_prava($rights)) { throw new RuntimeException('Oprávnění k editaci již není platné.',403); }
    $branch=(int)pr_sp_cislo($_POST['branch']??0,1,PHP_INT_MAX,'Pobočka');
    pr_sp_over_editaci($db,$branch);
    $config=pr_sp_konfigurace($db,$branch);
    if ($config===null) { throw new RuntimeException('Nejprve je nutné spustit připravené SQL.'); }
    $change=pr_sp_zmena_receptury($_POST,$config,date('Y-m-d'));
    $expected=$_POST['version']??null;
    if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D',$expected)) { throw new InvalidArgumentException('Neplatný otisk receptur.'); }
    pr_sp_receptury_uloz($db,$branch,$change,$expected);
    echo json_encode(['ok'=>true,'message'=>'Receptura byla uložena s účinností od '.$change['date'].'.'],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(in_array($e->getCode(),[401,403,405,409],true)?$e->getCode():400);
    if ($e instanceof mysqli_sql_exception) { error_log('Spotřeba surovin: zápis receptury selhal.'); }
    echo json_encode(['ok'=>false,'message'=>$e instanceof mysqli_sql_exception?'Recepturu se nepodařilo uložit.':$e->getMessage()],JSON_UNESCAPED_UNICODE);
}
