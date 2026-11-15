<?php
/* Nacitani konkretnich vyskytu, vyjimek a reakci; identita vyskytu prezije jeho presun. */
declare(strict_types=1);
require_once __DIR__.'/uk_kalendar_schema.php';
require_once __DIR__.'/uk_udalost_opakovani.php';

function uk_udalost_klic(string $key): string
{
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$key,new DateTimeZone('Europe/Prague'));
    if(!$d||$d->format('Y-m-d H:i:s')!==$key)throw new DomainException('Neplatný výskyt události.');
    return $key;
}
// Ucastniky ukladame jako snimek; pozdejsi zmena HR skupiny je automaticky neprepise.
function uk_udalost_podklady(mysqli $db,array $event): array
{
    $event['ucastnici']=uk_sql($db,'SELECT * FROM uk_udalost_ucastnik WHERE udalost=?',[(int)$event['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
    $event['prijemci']=array_map('intval',array_column($event['ucastnici'],'uzivatel'));
    $event['vyjimky']=[];
    if(uk_kalendar_schema($db))foreach(uk_sql($db,'SELECT * FROM uk_udalost_vyjimka WHERE udalost=?',[(int)$event['id']])->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
        $event['vyjimky'][$row['vyskyt']]=['zruseno'=>(int)$row['zruseno'],'data'=>json_decode($row['data'],true,512,JSON_THROW_ON_ERROR)];
    }
    return $event;
}
// Zapisove vstupy overuji skutecny puvodni vyskyt, nikoli jen libovolny datum dodany klientem.
function uk_udalost_vyskyt(mysqli $db,array $base,string $key): ?array
{
    uk_udalost_klic($key);$base=isset($base['prijemci'])?$base:uk_udalost_podklady($db,$base);
    $from=new DateTimeImmutable($key,new DateTimeZone('Europe/Prague'));
    $rows=uk_udalost_vyskyty($base,$from,$from->modify('+1 second'));
    $found=null;foreach($rows as $row)if($row['vyskyt']===$key)$found=$row;
    if(!$found)return null;
    $exception=$base['vyjimky'][$key]??null;
    if($exception){if($exception['zruseno'])return null;$found=array_replace($found,$exception['data']);}
    return $found;
}
// Potvrzeni je platne pouze pro aktualni podobu konkretniho vyskytu.
function uk_udalost_reakce_nacist(mysqli $db,array $event): array
{
    $out=[];foreach($event['prijemci'] as $id)$out[$id]=['uzivatel'=>$id,'reakce'=>'ceka','poznamka'=>null];
    if(empty($event['opakovani'])&&(int)($event['verze']??1)===1&&!isset($event['vyjimky'][$event['vyskyt']])){
        foreach($event['ucastnici'] as $row)if(isset($out[(int)$row['uzivatel']]))$out[(int)$row['uzivatel']]=$row;
    }
    if(uk_kalendar_schema($db))foreach(uk_sql($db,'SELECT * FROM uk_udalost_reakce WHERE udalost=? AND vyskyt=? AND otisk=?',[(int)$event['id'],$event['vyskyt'],uk_udalost_otisk($event)])->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
        if(isset($out[(int)$row['uzivatel']]))$out[(int)$row['uzivatel']]=$row;
    }
    return array_values($out);
}
