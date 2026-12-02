<?php
// Návrh doplnění pro závoz jen z dostupné predikce; deficit před dozráním se odděluje od nové objednávky.
declare(strict_types=1);
require_once __DIR__ . '/pr_sp_zasoby.php';

/** Výpočet pracuje po dnech a balení zaokrouhluje až na konci, zbytky jsou viditelné. */
function pr_sp_objednavka(array $forecast, array $resources, array $lots, array $event, float $reserve, bool $young, float $cheeseBox): array
{
    if (($forecast['ready']??true)===false) { throw new InvalidArgumentException('Bez dostatečných podkladů nelze sestavit objednávku.'); }
    $out = []; $daily = [];
    foreach ($resources as $id=>$resource) {
        $dough = $resource['jednotka']==='ks';
        [$maturity,$ready,$expiry] = pr_sp_okno_nove_suroviny($event,$dough,$young);
        $row = ['need'=>0.0, 'stock_used'=>0.0, 'order'=>0.0, 'uncovered'=>0.0, 'packs'=>0, 'supplied'=>0.0, 'excess'=>0.0];
        foreach ($forecast['days'] as $date=>$day) {
            $need = (float)($day['resources'][$id] ?? 0)*(1+$reserve/100);
            if ($dough) { $need = ceil($need-0.0000001); }
            $remaining = pr_sp_vydej($lots,(int)$id,$need,$date,$dough?$maturity:0);
            $row['need'] += $need; $row['stock_used'] += $need-$remaining;
            $canOrder = $date>=$ready && $date<=$expiry;
            $row[$canOrder?'order':'uncovered'] += $remaining;
            $daily[$date][$id] = ['need'=>$need,'stock'=>$need-$remaining,'new'=>$canOrder?$remaining:0,'gap'=>$canOrder?0:$remaining];
        }
        $pack = $dough ? (float)$resource['mnozstvi_v_baleni'] : $cheeseBox*1000;
        if ($pack<=0) { throw new RuntimeException('Balení suroviny musí být kladné.'); }
        $row['packs'] = (int)ceil($row['order']/$pack-0.0000001);
        $row['supplied'] = $row['packs']*$pack; $row['excess'] = $row['supplied']-$row['order'];
        $row['ready'] = $ready; $row['expiry'] = $dough?$expiry:null;
        $row['remaining_stock'] = array_sum(array_map(static fn($l)=>$l['resource']===$id?$l['qty']:0,$lots));
        $lastDate=array_key_last($forecast['days']);
        $row['expiring_stock']=array_sum(array_map(static fn($l)=>$l['resource']===$id && $l['expiry']<$lastDate?$l['qty']:0,$lots));
        $out[$id] = $row;
    }
    return ['resources'=>$out,'daily'=>$daily,'young'=>$young];
}

/** Stejná data použitelnosti nového závozu platí pro detail i jednoduchý návrh. */
function pr_sp_okno_nove_suroviny(array $event, bool $dough, bool $young): array
{
    $maturity = $dough ? (int)$event[$young?'pouzitelne_od_dne':'preferovane_od_dne'] : 1;
    $arrival = new DateTimeImmutable($event['delivery']);
    $ready = $arrival->modify('+' . $maturity . ' days')->format('Y-m-d');
    $expiry = $dough ? $arrival->modify('+' . (int)$event['max_stari_dni'] . ' days')->format('Y-m-d') : '9999-12-31';
    return [$maturity,$ready,$expiry];
}
