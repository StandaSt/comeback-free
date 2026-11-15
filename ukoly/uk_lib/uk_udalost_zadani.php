<?php
/* Validace udalosti od spusteni kalendare, vychozi pripominky a povolenych ucastniku; bez zapisu. */
declare(strict_types=1);
require_once __DIR__.'/uk_prijemci.php';
require_once __DIR__.'/uk_stavy.php';
require_once __DIR__.'/uk_udalost_nacist.php';

// Jednotna dolni hranice plati pro prohlizeni kalendare i zadavani udalosti.
function uk_kalendar_prvni_den(): string {return '2026-11-01';}
function uk_udalost_predstih(mixed $value): ?int
{
    $v=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>-2,'max_range'=>525600]]);
    if($v===false)throw new DomainException('Zadejte platný předstih upozornění v minutách.');
    return $v===-2?null:$v;
}
// Celodenni konec je v DB vyhradni; ve formulari uzivatel zadava posledni zahrnuty den.
function uk_udalost_zadani(mysqli $db,int $user,array $d): array
{
    if(!uk_muze_kalendar($db,$user))throw new DomainException('Nemáte přístup ke kalendáři.');
    $all=!empty($d['celodenni']);
    if(isset($d['datum_od'])){
        $od=uk_udalost_den((string)$d['datum_od']);$do=uk_udalost_den((string)($d['datum_do']??''));
        if($all){$start=$od.' 00:00:00';$end=(new DateTimeImmutable($do,new DateTimeZone('Europe/Prague')))->modify('+1 day')->format('Y-m-d H:i:s');}
        else{$start=uk_datum($od.' '.(string)($d['cas_od']??''),true);$end=uk_datum($do.' '.(string)($d['cas_do']??''),true);}
    }else{$start=uk_datum((string)($d['zacatek']??''),true);$end=uk_datum((string)($d['konec']??''),true);}
    if(substr($start,0,10)<uk_kalendar_prvni_den())throw new DomainException('Kalendář začíná 1. listopadu 2026.');
    if($end<=$start)throw new DomainException('Konec musí být později než začátek.');
    $rule=uk_udalost_pravidlo($d,$start);
    if($rule&&(new DateTimeImmutable($end))>(new DateTimeImmutable($start))->modify('+366 days'))throw new DomainException('Jeden výskyt opakované události může trvat nejvýše rok.');
    $private=!empty($d['soukrome']);$targets=$private?[]:uk_prijemci($db,$user,$d);
    if(count($targets)>200)throw new DomainException('Nejvýše 200 účastníků.');
    foreach($targets as $target)if(!uk_ma_pravo($db,$user,501)||!uk_muze_kalendar($db,$target)||!uk_vztah($db,$user,$target,'zadat'))throw new DomainException('Tomuto člověku nelze poslat pozvání.');
    // Nove udalosti maji vlastnich 24 hodin; starsi schema zachova dosavadni bezpecny rezim.
    $lead=uk_udalost_predstih($d['predstih_minut']??(uk_kalendar_schema($db)?1440:-2));
    if(!uk_kalendar_schema($db)&&($rule||$all||$lead!==null))throw new DomainException('Opakování, celodenní události a vlastní upozornění vyžadují import SQL kalendáře.');
    return ['nazev'=>uk_text($d,'nazev',200),'popis'=>uk_text($d,'popis',10000,false),'zacatek'=>$start,'konec'=>$end,'soukrome'=>$private?1:0,'celodenni'=>$all?1:0,'predstih_minut'=>$lead,'opakovani'=>$rule?json_encode($rule,JSON_THROW_ON_ERROR):null,'prijemci'=>$targets];
}
