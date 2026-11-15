<?php
/* Co-Tym: verejne POST akce externiho prihlaseni, registrace a obnovy hesla s CSRF ochranou. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_prihlaseni.php';
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Použijte formulář.');cb_crf_vyzaduj();
    if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)throw new DomainException('Příliš velký požadavek.');
    $db=db_connect();if(!uk_tym_schema($db))throw new DomainException('Co-Tým čeká na přípravu databáze.');
    if(!empty($_SESSION['login_ok']))throw new DomainException('Jste přihlášeni účtem IS.');
    switch((string)($_POST['akce']??'')){
        case 'login':uk_tym_prihlasit($db,$_POST);break;
        case 'registrace':uk_tym_pokus($db,mb_strtolower(trim((string)($_POST['email']??''))),'registrace');uk_tym_registrovat($db,$_POST,(string)($_SESSION['uk_pozvanka']??''));break;
        case 'reset_zadost':uk_tym_reset_pozadat($db,(string)($_POST['email']??''));$_SESSION['uk_tym_flash']=['ok'=>true,'text'=>'Pokud adresa patří aktivnímu účtu, přijde na ni odkaz pro nové heslo.'];break;
        case 'reset':uk_tym_pokus($db,(string)($_SESSION['uk_reset']??''),'reset_zmena');uk_tym_reset_dokoncit($db,$_POST,(string)($_SESSION['uk_reset']??''));$_SESSION['uk_tym_flash']=['ok'=>true,'text'=>'Heslo bylo změněno. Přihlaste se.'];break;
        default:throw new DomainException('Neplatná akce.');
    }
}catch(Throwable $e){
    if(!($e instanceof DomainException))error_log('Co-Tym registrace '.get_class($e));
    $_SESSION['uk_tym_flash']=['ok'=>false,'text'=>$e instanceof DomainException?$e->getMessage():'Operaci se nepodařilo dokončit.'];
}
header('Location: '.uk_tym_url(),true,303);
