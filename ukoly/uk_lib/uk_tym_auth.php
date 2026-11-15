<?php
/* Co-Tým ověřuje IS nebo samostatnou externí session; úspěšné externí přihlášení eviduje bez vytváření identity IS. */
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/db/db_connect.php';
require_once __DIR__.'/../../common/lib/ochrana_crf.php';
require_once __DIR__.'/uk_tym_schema.php';
require_once __DIR__.'/uk_tym_osoba.php';
require_once __DIR__.'/uk_tym_url.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';

/** Prednost ma overeny vlastni ucet IS; externi session nikdy nenastavuje login_ok ani cb_user. */
function uk_tym_auth(mysqli $db): ?array
{
    if(!empty($_SESSION['login_ok'])){
        if(!empty($_SESSION['cb_prebrani_prav'])||!cb_session_validate_after_login())return null;
        return uk_tym_osoba($db,1,(int)($_SESSION['cb_user']['id_user']??0));
    }
    $s=$_SESSION['uk_externi']??null;
    if(!is_array($s)||($s['do']??0)<time())return null;
    $a=uk_tym_osoba($db,2,(int)$s['id']);
    if(!$a||(int)$a['auth_verze']!==(int)$s['verze']){unset($_SESSION['uk_externi']);return null;}
    $_SESSION['uk_externi']['do']=time()+21600;return $a;
}

/** Ochrana jedineho noveho HTTP vstupu se pouziva i pro soubory a registraci zarizeni. */
function uk_tym_http(bool $write=true): array
{
    $db=db_connect();
    if(!uk_tym_schema($db))throw new DomainException('Co-Tým čeká na přípravu databáze.');
    $a=uk_tym_auth($db);if(!$a)throw new DomainException('Přihlaste se do Co-Týmu.');
    if($write){
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Změna vyžaduje POST.');
        cb_crf_vyzaduj();
        if((int)($_SERVER['CONTENT_LENGTH']??0)>22*1024*1024)throw new DomainException('Požadavek je příliš velký.');
    }
    return [$db,$a];
}

/** Externi login regeneruje session proti fixaci a eviduje verzi odvolatelneho prihlaseni. */
function uk_tym_externi_prihlasit(array $row, ?mysqli $db = null): void
{
    cb_zarizeni_udalost($db??db_connect(),'co_tym',(int)$row['id'],2,null,'prihlaseni_dokonceno','Vlastní externí účet Co-Týmu.',(int)$row['id']);
    if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
    $_SESSION['uk_externi']=['id'=>(int)$row['id'],'verze'=>(int)$row['auth_verze'],'do'=>time()+21600];
    $_SESSION['uk_zarizeni_nabidnout']=true;
}
