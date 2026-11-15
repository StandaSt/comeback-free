<?php
/* Nemenny zapis pracovniho kroku ve stejne transakci jako zmena zadani. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_historii_vlozit(mysqli $db,int $id,int $user,string $action,string $text='',array $data=[]): void
{
    uk_sql($db,'INSERT INTO uk_historie(zadani,akter,akce,obsah,data) VALUES(?,?,?,?,?)',[$id,$user,$action,$text,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    require_once __DIR__.'/../uk_lib/uk_cinnost.php';
    uk_cinnost($db,$id,$user,$action);
}
