<?php
declare(strict_types=1);
/* Účel: Připraví obě tabulky náhledu z jedné již autorizované verze rozpisu, bez dotazů a zápisů do DB. */
require_once __DIR__.'/../../common/lib/format.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';

/** Celé hodiny zkracujeme jen ve výstupu náhledu; půlhodiny a jiné minuty zůstávají přesné. */
function cb_smeny_nahled_cas(string $time): string
{
    $formatted=cb_format('t',$time);
    return str_ends_with($formatted,':00') ? (string)(int)substr($formatted,0,2) : $formatted;
}

/** Délka směny a součty sdílejí tentýž počet minut; necelé hodiny nezaokrouhlujeme na celé. */
function cb_smeny_nahled_hodiny(int $minutes): string
{
    return ($minutes%60===0 ? cb_format('i',$minutes/60) : rtrim(rtrim(cb_format('n',$minutes/60),'0'),',' )).' hod.';
}

/** Volající předává pouze povolený rozpis; náhled nemá vlastní cestu k načtení cizí pobočky či jiné verze. */
function cb_smeny_nahled_pripravit(array $plan, array $week, array $branch): array
{
    $days=[];
    $positions=[];
    foreach (cb_smeny_sloty_zakladni_id($branch) as $id) $positions[$id]=$plan['sloty_nazvy'][$id]??('Slot #'.$id);
    foreach ($week['days'] as $day) $days[$day['date']]=['name'=>$day['name'],'date'=>$day['date'],'roles'=>[]];
    $people=[];
    $axisStart=600; $axisEnd=1620;
    // SQL rozpis pracuje s místními kalendářními časy, stejně počítáme délku i přes půlnoc a změnu letního času.
    $zone=new DateTimeZone('UTC');
    foreach ($plan['blocks'] as $block) {
        $date=(string)$block['datum'];
        if (!isset($days[$date])) throw new UnexpectedValueException('Směna náhledu nepatří do zvoleného týdne.');
        $start=new DateTimeImmutable((string)$block['zacatek'],$zone);
        $end=new DateTimeImmutable((string)$block['konec'],$zone);
        $midnight=new DateTimeImmutable($date,$zone);
        $from=(int)(($start->getTimestamp()-$midnight->getTimestamp())/60);
        $to=(int)(($end->getTimestamp()-$midnight->getTimestamp())/60);
        if ($to<=$from) throw new UnexpectedValueException('Směna náhledu nemá platný interval.');
        $id=(int)$block['id_person']; $role=(int)$block['id_slot'];
        $name=cb_osoba_jmeno(['jmeno'=>$block['pracovnik_jmeno']??'','prijmeni'=>$block['pracovnik_prijmeni']??'',
            'druhe_jmeno'=>$block['pracovnik_druhe_jmeno']??'','titul_za'=>$block['pracovnik_titul_za']??'']);
        if ($name==='') $name=trim((string)($block['pracovnik']??'')) ?: 'Osoba #'.$id;
        $positions[$role]=$plan['sloty_nazvy'][$role]??('Slot #'.$role);
        $shift=['name'=>$name,'from'=>$from,'to'=>$to,'minutes'=>$to-$from,
            'time'=>cb_smeny_nahled_cas($start->format('H:i')).'–'.cb_smeny_nahled_cas($end->format('H:i')),
            'role'=>$positions[$role]];
        $days[$date]['roles'][$role]['shifts'][]=$shift;
        if (!isset($people[$id])) $people[$id]=['name'=>$name,'sort'=>trim((string)($block['pracovnik_prijmeni']??'')).' '.$name,'days'=>[]];
        $people[$id]['days'][$date][]=$shift;
        $axisStart=min($axisStart,(int)(floor($from/60)*60));
        $axisEnd=max($axisEnd,(int)(ceil($to/60)*60));
    }
    uasort($people,static fn(array $a,array $b): int=>strnatcasecmp($a['sort'],$b['sort']));
    ksort($positions);
    // Nejmenší počet řádků určuje souběh směn, nikoli původní sloupec plánovače; návaznost sdílí řádek.
    foreach ($days as &$day) {
        $dayRoles=[];
        foreach ($positions as $id=>$label) {
            $shifts=$day['roles'][$id]['shifts']??[];
            usort($shifts,static fn(array $a,array $b): int=>($a['from']<=>$b['from']) ?: ($a['to']<=>$b['to']));
            $lanes=[]; $ends=[]; $total=0;
            foreach ($shifts as $shift) {
                $lane=0;
                while (isset($ends[$lane]) && $ends[$lane]>$shift['from']) $lane++;
                $shift['joined']=isset($ends[$lane]) && $ends[$lane]===$shift['from'];
                $lanes[$lane][]=$shift; $ends[$lane]=$shift['to']; $total+=$shift['minutes'];
            }
            $dayRoles[$id]=['label'=>$label,'lanes'=>$lanes,'minutes'=>$total];
        }
        $day['roles']=$dayRoles;
    }
    unset($day);
    return ['people'=>$people,'days'=>$days,'axis_start'=>$axisStart,'axis_end'=>$axisEnd];
}
