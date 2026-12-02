<?php
// Sdílené izolované podklady testů Spotřeby surovin; žádná databáze ani síťová volání.
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }

/** Dohodnuté normy dovolují kontrolovat nezávislé očekávané kilogramy a balení. */
function pr_sp_fixture(): array
{
    $resources=[];
    foreach ([['testo_male','Malé těsto 120 g','ks',120,15],['testo_stredni','Střední těsto 280 g','ks',280,8],
        ['testo_velke','Velké těsto 380 g','ks',380,6],['syr','Sýr','g',null,7000]] as $i=>$r) {
        $resources[]=['id_surovina'=>$i+1,'kod'=>$r[0],'nazev'=>$r[1],'jednotka'=>$r[2],'hmotnost_kusu_g'=>$r[3],
            'mnozstvi_v_baleni'=>$r[4],'nazev_baleni'=>$i===3?'bedna':'trey','aktivni'=>1];
    }
    $products=[]; $recipes=[];
    foreach ([['pizza_18',1,56],['pizza_32',2,130],['pizza_40',3,180],['roll_pepperoni',1,25],
        ['roll_jalapenos',1,25],['roll_choco',1,0],['roll_jablecne',1,0],['chleb',1,25]] as $i=>$r) {
        $products[]=['id_vyrobek'=>$i+1,'kod'=>$r[0],'nazev'=>$r[0],'kategorie_kod'=>$r[0],'jednotka'=>'ks','aktivni'=>1];
        foreach ($resources as $s) {
            $recipes[]=['id_receptura'=>count($recipes)+1,'id_pob'=>1,'id_vyrobek'=>$i+1,'id_surovina'=>$s['id_surovina'],
                'mnozstvi'=>$s['id_surovina']===4?$r[2]:($s['id_surovina']===$r[1]?1:0),'platnost_od'=>'2020-01-01','platnost_do'=>null];
        }
    }
    return ['branch'=>1,'suroviny'=>$resources,'vyrobky'=>$products,'receptury'=>$recipes,'mapovani'=>[],
        'zavozy'=>array_map(static fn($n)=>['den_objednani'=>$n,'posun_zavozu_dni'=>2,'pouzitelne_od_dne'=>1,
            'preferovane_od_dne'=>2,'max_stari_dni'=>5,'platnost_od'=>'2020-01-01','platnost_do'=>null],[2,4,7])];
}
