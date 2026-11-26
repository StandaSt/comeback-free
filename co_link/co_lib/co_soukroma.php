<?php
/* Co-Link: overi ucastniky a nazev a v transakci zalozi soukromou konverzaci nebo skupinu s pevnymi cleny. */
declare(strict_types=1);
require_once __DIR__ . '/co_chyba.php';
require_once __DIR__ . '/co_audit_kontext.php';
require_once __DIR__ . '/co_lide.php';
require_once __DIR__ . '/co_transakce.php';
require_once __DIR__ . '/../co_db/co_soukromou_vlozit.php';
require_once __DIR__ . '/../co_db/co_soukromeho_clena_vlozit.php';

/** Soukromy chat jedne dvojice ma stabilni klic; skupina ma pevne vybrane cleny. */
function co_soukroma(int $user, array $d): array
{
    $members=co_soukrome_cleny_overit($user,(array)($d['lide']??[]));
    $name = trim((string)($d['nazev'] ?? ''));
    if (count($members)>2 && ($name === '' || mb_strlen($name) > 100)) co_chyba('Pojmenujte skupinu (nejvýše 100 znaků).');
    return co_transakce(static fn(): array=>['id'=>co_soukromou_ulozit($user,$members,$name)]);
}

/** Stejné ověření aktivních uživatelů platí pro běžné otevření chatu i přeposlání. */
function co_soukrome_cleny_overit(int $user,array $people): array
{
    $members=array_values(array_unique(array_merge([$user],array_map('intval',$people))));
    sort($members);
    if(count($members)<2 || count($members)>100 || array_diff($members,array_column(co_lide(),'id')))co_chyba('Vyberte 1 až 99 dalších aktivních uživatelů linku.');
    return $members;
}

/** Použije ověřené členy v transakci volajícího, aby chat mohl vzniknout společně se zprávou. */
function co_soukromou_ulozit(int $user,array $members,string $name=''): int
{
    $pair=count($members)===2?implode(':',$members):null;
    $type=$pair?'soukroma':'skupina';
    $id=co_soukromou_vlozit($type,$name,$user,$pair,$created);
    foreach($members as $member)co_soukromeho_clena_vlozit($id,$member);
    if($created)co_audit($user,'konverzace_vytvorena',$id,co_audit_kontext($user,['id'=>$id,'typ'=>$type,'nazev'=>$name]));
    return $id;
}
