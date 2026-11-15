<?php
/* Pripominky konkretnich vyskytu ve stavajici fronte; osobni volby a opravneni se overi i pred odeslanim. */
declare(strict_types=1);
require_once __DIR__.'/uk_udalost.php';

// Vypnute osobni pripominky maji prednost pred organizatorem; vlastni volba se nesdili s ostatnimi.
function uk_udalost_predstih_pro(array $event,?array $global,?array $personal): ?int
{
    if($global&&(int)$global['pripominky']!==1)return null;
    $value=$personal!==null?$personal['predstih_minut']:($event['predstih_minut']??null);
    if($value!==null&&(int)$value===-1)return null;
    return $value===null?(int)($global['pripominka_hodin']??24)*60:(int)$value;
}
// Stejna podoba vyskytu a predstihu ma vzdy stejny klic, i pri opakovanem behu cron.
function uk_udalost_pripominka_klic(array $event,int $user,int $lead): string
{
    return 'uv:'.$event['id'].':'.$event['vyskyt'].':'.$user.':'.uk_udalost_otisk($event).':'.$lead;
}
// Predstih znamena skutecne uplynule minuty, nikoli posun hodin pres podzimni zmenu casu.
function uk_udalost_cas_pripominky(array $event,int $lead,DateTimeImmutable $now): bool
{
    $start=new DateTimeImmutable($event['zacatek'],new DateTimeZone('Europe/Prague'));
    return $start->getTimestamp()<=$now->getTimestamp()+$lead*60;
}
// Cron pocita pouze potrebny rocni horizont; zadne nekonecne serie se nematerializuji do DB.
function uk_udalost_pripominky(mysqli $db,DateTimeImmutable $now): void
{
    $globals=[];foreach(uk_sql($db,'SELECT * FROM uk_preference')->get_result()->fetch_all(MYSQLI_ASSOC) as $row)$globals[(int)$row['uzivatel']]=$row;
    $personal=[];foreach(uk_sql($db,'SELECT * FROM uk_udalost_preference')->get_result()->fetch_all(MYSQLI_ASSOC) as $row)$personal[$row['udalost'].':'.$row['uzivatel']]=$row;
    foreach(uk_sql($db,'SELECT * FROM uk_udalost WHERE zruseno=0')->get_result()->fetch_all(MYSQLI_ASSOC) as $base){
        $base=uk_udalost_podklady($db,$base);
        foreach(uk_udalost_vyskyty($base,$now,$now->modify('+366 days'),$base['vyjimky']) as $event){
            foreach(array_unique(array_merge([(int)$event['autor']],$event['prijemci'])) as $user){
                if(!uk_udalost_viditelna($db,$user,$event))continue;
                $lead=uk_udalost_predstih_pro($event,$globals[$user]??null,$personal[$event['id'].':'.$user]??null);
                if($lead===null||!uk_udalost_cas_pripominky($event,$lead,$now))continue;
                $key=uk_udalost_pripominka_klic($event,$user,$lead);
                uk_sql($db,'INSERT IGNORE INTO uk_upozorneni(klic,uzivatel,udalost,nadpis,obsah,vyskyt,otisk) VALUES(?,?,?,?,?,?,?)',[$key,$user,(int)$event['id'],'Blíží se událost',$event['nazev'].' — '.$event['zacatek'],$event['vyskyt'],uk_udalost_otisk($event)]);
            }
        }
    }
}
// Presun, zruseni, odebrani ucastnika nebo zmena upozorneni zneplatni cekajici polozku fronty.
function uk_udalost_job(mysqli $db,array $job,DateTimeImmutable $now): ?array
{
    $base=uk_sql($db,'SELECT * FROM uk_udalost WHERE id=?',[(int)$job['udalost']])->get_result()->fetch_assoc();
    if(!$base)return null;$user=(int)$job['uzivatel'];
    $event=!empty($job['vyskyt'])?uk_udalost_vyskyt($db,$base,$job['vyskyt']):uk_udalost_podklady($db,$base);
    if(!$event||!uk_udalost_viditelna($db,$user,$event)||((int)$event['autor']!==$user&&!in_array($user,$event['prijemci'],true)))return null;
    // Stare cekajici pripominky po migraci nahradi nova fronta s otiskem konkretniho vyskytu.
    if(empty($job['vyskyt'])&&str_starts_with($job['klic'],'udalost-termin:')){
        if(uk_kalendar_schema($db))return null;
        $global=uk_sql($db,'SELECT * FROM uk_preference WHERE uzivatel=?',[$user])->get_result()->fetch_assoc();
        $lead=uk_udalost_predstih_pro($event,$global,null);
        if($lead===null||$job['klic']!=='udalost-termin:'.$event['id'].':'.$event['zacatek'].':'.$user||$job['obsah']!==$event['nazev'].' — '.$event['zacatek']||$event['konec']<=$now->format('Y-m-d H:i:s')||!uk_udalost_cas_pripominky($event,$lead,$now))return null;
    }
    if(!empty($job['vyskyt'])){
        if(!hash_equals(uk_udalost_otisk($event),(string)$job['otisk'])||$event['konec']<=$now->format('Y-m-d H:i:s'))return null;
        $global=uk_sql($db,'SELECT * FROM uk_preference WHERE uzivatel=?',[$user])->get_result()->fetch_assoc();
        $personal=uk_sql($db,'SELECT * FROM uk_udalost_preference WHERE udalost=? AND uzivatel=?',[(int)$event['id'],$user])->get_result()->fetch_assoc();
        $lead=uk_udalost_predstih_pro($event,$global,$personal);
        if($lead===null||$job['klic']!==uk_udalost_pripominka_klic($event,$user,$lead)||!uk_udalost_cas_pripominky($event,$lead,$now))return null;
    }
    return $event;
}
