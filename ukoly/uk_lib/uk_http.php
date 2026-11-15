<?php
/* Stare HTTP vstupy Ukolu: po migraci zustavaji kalendar, jeho sprava a preference; praci obsluhuje Co-Tym. */
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/system.php';
require_once __DIR__.'/../../common/db/db_connect.php';
require_once __DIR__.'/../../common/lib/ochrana_crf.php';
require_once __DIR__.'/uk_pripraveno.php';
require_once __DIR__.'/uk_prava.php';
function uk_http(bool $write=true): array
{
    cb_session_guard_entry();
    $user=(int)($_SESSION['cb_user']['id_user']??0);
    if(empty($_SESSION['login_ok'])||!$user||!empty($_SESSION['cb_prebrani_prav']))throw new DomainException('Přihlaste se pod vlastním účtem.');
    $db=db_connect();
    require_once __DIR__.'/uk_tym_schema.php';
    if(uk_tym_schema($db)){
        $entry=basename((string)($_SERVER['SCRIPT_FILENAME']??''));
        if(!str_starts_with($entry,'uk_udalost_')&&!str_starts_with($entry,'uk_sprava_')&&!in_array($entry,['uk_kalendar_obsah.php','uk_preference.php'],true))throw new DomainException('Tuto akci otevřete v Co-Týmu.');
    }
    if(!uk_ma_pravo($db,$user,500))throw new DomainException('Nemáte přístup do Úkolů.');
    if($write){
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Změna vyžaduje POST.');cb_crf_vyzaduj();
        if((int)($_SERVER['CONTENT_LENGTH']??0)>24*1024*1024)throw new DomainException('Požadavek překračuje limit 24 MB.');
        if((int)($_SERVER['CONTENT_LENGTH']??0)>0&&empty($_POST)&&str_starts_with((string)($_SERVER['CONTENT_TYPE']??''),'multipart/form-data'))throw new DomainException('Upload překročil technický limit serveru.');
    }
    if(!uk_pripraveno($db))throw new DomainException('Nejprve je nutné spustit připravené SQL Úkolů.');
    return [$db,$user];
}
