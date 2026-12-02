<?php
// Připravuje čtecí podklady jednoduchého návrhu pro vlastní MAIN pobočku.
declare(strict_types=1);
require_once __DIR__.'/pr_sp_predikce.php';
require_once __DIR__.'/pr_sp_objednavka.php';

/** Tržba srovnává stejné dny závozového cyklu před týdnem, bez tržby stornovaných objednávek. */
function pr_sp_predikce_main(array $history, array $config, array $resources, string $today, array $event): array
{
    $from=(new DateTimeImmutable($event['delivery']))->modify('-7 days');
    $end=(new DateTimeImmutable($event['next_delivery']))->modify('-7 days');
    $result=['from'=>$from->format('Y-m-d'),'to'=>$end->modify('-1 day')->format('Y-m-d'),'revenue'=>null,'rows'=>[],'ready'=>false];
    $byCode=array_column($resources,null,'kod');
    foreach (['testo_male','testo_stredni','testo_velke','syr'] as $code) {
        $resource=$byCode[$code]??null;
        if ($resource===null || (float)$resource['mnozstvi_v_baleni']<=0) {
            throw new RuntimeException('Pro návrh objednávky chybí nastavení surovin nebo balení.');
        }
        $result['rows'][]=$resource;
    }

    $revenue=0.0;
    $complete=true;
    for ($day=$from;$day<$end;$day=$day->modify('+1 day')) {
        $date=$day->format('Y-m-d');
        $sample=$history['days'][$date]??null;
        if ($date>=$today || $sample===null) { return $result; }
        $complete=$complete && pr_sp_uplny_den($sample,$history['reports'][$date]??null);
        $revenue+=(float)$sample['trzba'];
    }
    $result['revenue']=round($revenue,2);
    if (!$complete || $result['revenue']<=0) { return $result; }

    $forecast=pr_sp_predikce($history,$config,$today,$event['until']);
    if (!$forecast['ready']) { return $result; }
    $cycleRevenue=0.0;
    foreach ($forecast['days'] as $date=>$day) {
        if ($date>=$event['delivery'] && $date<$event['next_delivery']) { $cycleRevenue+=$day['revenue']; }
    }
    if ($cycleRevenue<=0) { return $result; }

    // Směs výrobků a denní průběh zůstávají z historie. Jejich základ přepočteme na tržbu minulého cyklu.
    // Poptávka před dozráním čerpá sklad; do objednávky jde jen zbytek ve dnech použitelnosti nového závozu.
    $factor=$result['revenue']/$cycleRevenue;
    $stockExpiry=pr_sp_main_nejzazsi_konec_testa($config['zavozy'],$today);
    foreach ($result['rows'] as &$row) {
        $dough=$row['jednotka']==='ks';
        [,$ready,$expiry]=pr_sp_okno_nove_suroviny($event,$dough,false);
        $id=(int)$row['id_surovina'];
        $row['days']=[];
        foreach ($forecast['days'] as $date=>$day) {
            $row['days'][]=[($day['resources'][$id]??0)*$factor*1.10,$date>=$ready && $date<=$expiry,
                !$dough || $date<=$stockExpiry];
        }
    }
    unset($row);
    $result['ready']=true;
    return $result;
}

/** Bez šarží známe jen nejzazší možnou použitelnost těsta z dosavadních plánovaných závozů. */
function pr_sp_main_nejzazsi_konec_testa(array $rules, string $today): string
{
    $end=$today;
    foreach ($rules as $rule) {
        $offset=(int)$rule['posun_zavozu_dni'];
        $lastOrder=(new DateTimeImmutable($today))->modify('-'.$offset.' days');
        if (!empty($rule['platnost_do']) && $lastOrder->format('Y-m-d')>$rule['platnost_do']) {
            $lastOrder=new DateTimeImmutable($rule['platnost_do']);
        }
        // Najdeme poslední objednávací den pravidla, jehož závoz už mohl být na skladě.
        $daysBack=((int)$lastOrder->format('N')-(int)$rule['den_objednani']+7)%7;
        $lastOrder=$lastOrder->modify('-'.$daysBack.' days');
        if (!pr_sp_plati($rule,$lastOrder->format('Y-m-d'))) { continue; }
        $expiry=$lastOrder->modify('+'.($offset+(int)$rule['max_stari_dni']).' days')->format('Y-m-d');
        $end=max($end,$expiry);
    }
    return $end;
}
