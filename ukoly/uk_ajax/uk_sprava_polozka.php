<?php
/* JSON vstup automatickeho ukladani jedine polozky, s plnou session a CSRF ochranou. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_sprava_polozka.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try{
    [$db,$user]=uk_http();
    if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new DomainException('Požadavek je příliš velký.');
    $raw=file_get_contents('php://input',false,null,0,8193);
    if($raw===false||strlen($raw)>8192)throw new DomainException('Požadavek je příliš velký.');
    $d=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($d))throw new DomainException('Neplatný požadavek.');
    echo json_encode(['ok'=>true]+uk_sprava_polozka($db,$user,$d),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    http_response_code($e instanceof DomainException?409:500);
    if(!($e instanceof DomainException))error_log('UK_SPRAVA '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
    echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Změnu se nepodařilo potvrdit. Obnovte stránku před další úpravou.'],JSON_UNESCAPED_UNICODE);
}
