<?php
declare(strict_types=1);
/* Čtecí polling původního PC oznámí odeslání e-mailu z jeho QR; nevydává přihlášení ani oprávnění registrovat. */
require_once __DIR__.'/telefon_odeslani_boot.php';
header('Content-Type: application/json; charset=utf-8');
try{
    $challenge=(string)($_SESSION['cb_telefon_cekani']??'');
    $sent=empty($_SESSION['login_ok']) && cb_login_email_format($challenge)?cb_telefon_email_z_qr(db(),$challenge):null;
    if($sent)$_SESSION['cb_login_email_odeslan']=$sent;
    echo json_encode(['ok'=>true,'email'=>$sent!==null]);
}catch(Throwable $error){http_response_code(503);echo '{"ok":false}';}
