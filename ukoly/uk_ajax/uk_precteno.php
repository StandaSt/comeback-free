<?php
/* Jednorazove potvrzeni otevreni nabidky; nemeni verzi ani prijeti ukolu. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
try{
    [$db,$user]=uk_http();$d=json_decode(file_get_contents('php://input'),true,8,JSON_THROW_ON_ERROR);
    $t=uk_ukol_nacist($db,(int)($d['id']??0));if(!$t)throw new DomainException('Zadání neexistuje.');uk_vyzaduj_viditelnost($db,$user,$t);
    uk_sql($db,"UPDATE uk_nabidka SET precteno=COALESCE(precteno,NOW()) WHERE zadani=? AND prijemce=? AND reakce='ceka'",[(int)$t['id'],$user]);
    http_response_code(204);
}catch(Throwable $e){http_response_code(403);}
