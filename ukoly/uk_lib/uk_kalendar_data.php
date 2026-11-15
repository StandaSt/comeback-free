<?php
/* Mesicni program: udalosti zachovavaji puvodni pravidla, Co-Tym pouziva vlastni davkovou autorizaci ukolu. */
declare(strict_types=1);
require_once __DIR__.'/uk_udalost.php';
require_once __DIR__.'/uk_adresar.php';

/** Pracovni ukoly po migraci nacte davkove; opakovane udalosti zustavaji v puvodnim kalendari. */
function uk_kalendar_data(mysqli $db,int $user,string $month,int $person): array
{
    if(!uk_muze_kalendar($db,$user))throw new DomainException('Nemáte právo ke kalendáři.');
    if(!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D',$month))$month=date('Y-m');
    $month=max(substr(uk_kalendar_prvni_den(),0,7),min('9998-12',$month));
    $start=new DateTimeImmutable($month.'-01',new DateTimeZone('Europe/Prague'));$end=$start->modify('+1 month');
    $people=array_values(array_filter(uk_adresar($db,$user),static fn($p)=>uk_kalendar_osoba($db,$user,(int)$p['id_user'])));
    if($person&&!in_array($person,array_map('intval',array_column($people,'id_user')),true))$person=$user;
    $days=[];
    require_once __DIR__.'/uk_tym_schema.php';
    $tym=uk_tym_schema($db);
    if($tym){require_once __DIR__.'/../uk_db/uk_tym_kalendar_nacist.php';foreach(uk_tym_kalendar_nacist($db,$user,$person,$start->format('Y-m-d'),$end->format('Y-m-d')) as $t)$days[substr($t['termin'],0,10)][]=['kind'=>'ukol','row'=>$t];}
    if(!$tym){
    foreach(uk_sql($db,'SELECT * FROM uk_zadani WHERE termin>=? AND termin<? ORDER BY termin',[$start->format('Y-m-d'),$end->format('Y-m-d')])->get_result()->fetch_all(MYSQLI_ASSOC) as $t){
        $owner=(int)($t['resitel']?:$t['odpovedny']);if($person&&$person!==$owner)continue;
        if(!uk_muze_videt($db,$user,$t)&&!(!$t['soukrome']&&uk_kalendar_osoba($db,$user,$owner)))continue;
        if(($t['zdroj_typ']??'')==='email'&&!uk_muze_videt($db,$user,$t))continue;
        $days[substr($t['termin'],0,10)][]=['kind'=>'ukol','row'=>$t];
    }
    }
    $extended=uk_kalendar_schema($db);
    $query=$extended?'SELECT * FROM uk_udalost WHERE zruseno=0':'SELECT * FROM uk_udalost WHERE zacatek<? AND konec>?';
    $params=$extended?[]:[$end->format('Y-m-d H:i:s'),$start->format('Y-m-d H:i:s')];
    foreach(uk_sql($db,$query,$params)->get_result()->fetch_all(MYSQLI_ASSOC) as $base){
        $base=uk_udalost_podklady($db,$base);
        foreach(uk_udalost_vyskyty($base,$start,$end,$base['vyjimky']) as $e){
            if(!uk_udalost_viditelna($db,$user,$e))continue;
            if($person&&(int)$e['autor']!==$person&&!in_array($person,$e['prijemci'],true))continue;
            $e['reakce']=uk_udalost_reakce_nacist($db,$e);
            $e['osobni_predstih']=-3;
            if($extended){$pref=uk_sql($db,'SELECT predstih_minut FROM uk_udalost_preference WHERE udalost=? AND uzivatel=?',[(int)$e['id'],$user])->get_result()->fetch_assoc();if($pref)$e['osobni_predstih']=$pref['predstih_minut']===null?-2:(int)$pref['predstih_minut'];}
            // Podklady editoru jsou pouze autorovi; vyjimka nesmi zmenit pravidlo puvodni serie.
            if((int)$e['autor']===$user){$e['editor_serie']=array_intersect_key($base,array_flip(['nazev','popis','zacatek','konec','soukrome','celodenni','predstih_minut','opakovani','prijemci']));$e['vyjimky_pocet']=count($base['vyjimky']);}
            $first=new DateTimeImmutable(max(substr($e['zacatek'],0,10),$start->format('Y-m-d')));
            $last=min((new DateTimeImmutable($e['konec']))->modify('-1 second')->format('Y-m-d'),$end->modify('-1 day')->format('Y-m-d'));
            for($day=$first;$day->format('Y-m-d')<=$last;$day=$day->modify('+1 day'))$days[$day->format('Y-m-d')][]=['kind'=>'udalost','row'=>$e];
        }
    }
    foreach($days as &$items)usort($items,static fn($a,$b)=>strcmp($a['row']['zacatek']??$a['row']['termin'],$b['row']['zacatek']??$b['row']['termin']));unset($items);
    return ['start'=>$start,'end'=>$end,'people'=>$people,'person'=>$person,'days'=>$days,'extended'=>$extended];
}
