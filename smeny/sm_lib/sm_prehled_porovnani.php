<?php
declare(strict_types=1);
/* Ciste porovnani zverejneneho planu s evidovanymi hodinami reportu podle dne, pobocky a slotu.
 * Vic intervalu stejneho dne spojuje do jednoho souctu; report se nikdy nerozdeli odhadem.
 */

/** Cesky nazev mesice je spolecny pro souhrn i nabidku dostupne historie. */
function cb_smeny_prehled_mesic_nazev(string $month): string
{
    $names=[1=>'leden','únor','březen','duben','květen','červen','červenec','srpen','září','říjen','listopad','prosinec'];
    $date=DateTimeImmutable::createFromFormat('!Y-m',$month);
    if (!$date || $date->format('Y-m')!==$month) throw new InvalidArgumentException('Neplatný měsíc.');
    return $names[(int)$date->format('n')];
}

/** Detail konci dnes; budouci zacatky smen se neobjevi ani v dnesnim dni. */
function cb_smeny_prehled_porovnani(array $reports, array $plans, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): array
{
    $rows=[];$first=$from->format('Y-m-d');$last=min($to->format('Y-m-d'),$now->format('Y-m-d'));
    $key=static fn(array $r): string=>$r['datum'].'|'.(int)$r['id_pob'].'|'.(int)$r['id_slot'];
    $base=static fn(array $r): array=>['datum'=>$r['datum'],'id_pob'=>(int)$r['id_pob'],'id_slot'=>(int)$r['id_slot'],
        'pobocka'=>$r['pobocka'],'slot'=>$r['slot'],'poradi'=>$r['datum'].' 99:99:99','plan_min'=>null,'report_min'=>null,'report_hodiny'=>null,'plan_casy'=>[],'report_casy'=>[]];
    foreach ($plans as $plan) {
        if ($plan['datum']<$first || $plan['datum']>$last || $plan['zacatek']>$now->format('Y-m-d H:i:s')) continue;
        $id=$key($plan); $rows[$id]??=$base($plan);
        $rows[$id]['poradi']=min($rows[$id]['poradi'],$plan['zacatek']);
        // Rozdil mistnich casu odpovida TIMESTAMPDIFF v planovaci, vcetne prechodu pulnoci.
        $start=new DateTimeImmutable($plan['zacatek'],new DateTimeZone('UTC'));
        $end=new DateTimeImmutable($plan['konec'],new DateTimeZone('UTC'));
        $minutes=max(0,(int)round(($end->getTimestamp()-$start->getTimestamp())/60));
        $rows[$id]['plan_min']=($rows[$id]['plan_min']??0)+$minutes;
        $rows[$id]['plan_casy'][]=substr($plan['zacatek'],11,5).'–'.substr($plan['konec'],11,5);
    }
    foreach ($reports as $report) {
        if ($report['datum']<$first || $report['datum']>$last) continue;
        $id=$key($report);$rows[$id]??=$base($report);
        if ($rows[$id]['plan_min']===null && $report['smena_od']!==null) {
            $date=new DateTimeImmutable($report['datum']);
            if (substr($report['smena_od'],0,5)<'06:00') $date=$date->modify('+1 day');
            $rows[$id]['poradi']=min($rows[$id]['poradi'],$date->format('Y-m-d').' '.$report['smena_od']);
        }
        // Skutecne hodiny uz zahrnuji pauzy; neprepocitavame je ze zacatku a konce.
        $rows[$id]['report_hodiny']=($rows[$id]['report_hodiny']??0)+(float)$report['odpracovano'];
        if ($report['smena_od']!==null && $report['smena_do']!==null) $rows[$id]['report_casy'][]=substr($report['smena_od'],0,5).'–'.substr($report['smena_do'],0,5);
    }
    foreach ($rows as &$row) {
        // Minuty zaokrouhlime az po souctu, stejne jako souhrn hodin v hlavicce.
        $row['report_min']=$row['report_hodiny']===null?null:(int)round($row['report_hodiny']*60);
        $row['casy']=$row['plan_casy']!==[]?$row['plan_casy']:$row['report_casy'];
        $row['shoda']=$row['plan_min']!==null && $row['report_min']!==null && $row['plan_min']===$row['report_min'];
        $row['otevreny_den']=$row['datum']>=$now->modify('-6 hours')->format('Y-m-d');
    } unset($row);
    $rows=array_values($rows);
    usort($rows,static fn(array $a,array $b): int=>[$a['datum'],$a['poradi'],$a['id_pob'],$a['id_slot']]<=>[$b['datum'],$b['poradi'],$b['id_pob'],$b['id_slot']]);
    return $rows;
}
