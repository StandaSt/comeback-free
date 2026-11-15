<?php
/* Clenstvi skupin a levelu ze stejne HR identity jako autorizace; prijemci se pri odeslani zmrazi. */
declare(strict_types=1);
require_once __DIR__.'/uk_prava.php';
// Kandidaty sdilime v ramci pozadavku; pracovni skupinu i nejvyssi level urcuje uk_identita.
function uk_aktivni_uzivatele(mysqli $db): array
{
    static $cache;$cache??=new WeakMap();
    if(!isset($cache[$db])){
        $rows=uk_sql($db,'SELECT DISTINCT id_user FROM hr_person WHERE aktivni=1 AND testovaci=0 AND id_user>0')->get_result()->fetch_all(MYSQLI_ASSOC);
        $cache[$db]=array_map('intval',array_column($rows,'id_user'));
    }
    return $cache[$db];
}
// Spolecna fronta i eskalace potrebuji totozne clenstvi jako schopnosti a kalendar.
function uk_clenove_levelu(mysqli $db,int $level): array
{
    $users=[];
    foreach(uk_aktivni_uzivatele($db) as $id){
        try{$person=uk_identita($db,$id);}catch(DomainException){continue;}
        if((int)($person['level']['id']??0)===$level&&uk_ma_pravo($db,$id,500))$users[]=$id;
    }
    return $users;
}
// Vyber skupin sjednotime pred kontrolou pusobnosti, aby clovek nevypadl kvuli profilu uctu.
function uk_prijemci(mysqli $db,int $user,array $d): array
{
    $ids=array_map('intval',(array)($d['prijemci']??[]));
    $roles=array_values(array_unique(array_filter(array_map('intval',(array)($d['role_prijemci']??[])))));
    $levels=array_values(array_unique(array_filter(array_map('intval',(array)($d['level_prijemci']??[])))));
    if(count($roles)>100||count($levels)>100||count($ids)>200)throw new DomainException('Příliš mnoho vybraných skupin nebo osob.');
    if($roles||$levels)foreach(uk_aktivni_uzivatele($db) as $id){
        try{$person=uk_identita($db,$id);}catch(DomainException){continue;}
        $selected=(bool)array_intersect($roles,$person['pracovni_role'])||in_array((int)($person['level']['id']??0),$levels,true);
        if($selected&&uk_pusobnost($db,$user,$id))$ids[]=$id;
    }
    $ids=array_values(array_unique(array_filter($ids)));sort($ids);
    return $ids;
}
