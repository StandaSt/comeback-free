<?php
/* JSON odpoved kalendarovych formularu; standardni POST bez JS zachova bezpecny puvodni navrat. */
declare(strict_types=1);
require_once __DIR__.'/uk_http.php';
require_once __DIR__.'/uk_odpoved.php';
function uk_kalendar_http(callable $operation): void
{
    if(!str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json'))uk_odpoved('kalendar',$operation);
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try{[$db,$user]=uk_http();$result=$operation($db,$user);echo json_encode(['ok'=>true,'id'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
    catch(Throwable $e){http_response_code($e instanceof DomainException?422:500);if(!($e instanceof DomainException))error_log('UK KALENDAR '.get_class($e).' '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Operaci se nepodařilo uložit. Zadané údaje zůstávají ve formuláři.'],JSON_UNESCAPED_UNICODE);}
}
