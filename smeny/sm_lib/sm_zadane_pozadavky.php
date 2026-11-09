<?php
declare(strict_types=1);
/* Prehled osobnich pozadavku: vlastni data vidi prihlaseny uzivatel,
 * ostatni jen planovac se spolecnou MAIN. Rozsah nelze rozsirit parametrem URL.
 * Manazerske pozice se nezobrazuji; provozni funkce s nazvem manager zustavaji.
 */
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../../common/lib/hr_pracoviste_main.php';
require_once __DIR__.'/sm_zadane_pozadavky_data.php';

/** Nabidka pobocky je prunik aktualnich MAIN profilu a spolecneho pristupu k pobockam. */
function cb_smeny_zadane_kontext(mysqli $db, array $query): array
{
    $person=cb_smeny_sablony_id_person($db);
    $scopePerson=cb_smeny_planovani_rozsah_osoba($db);
    $main=$scopePerson>0 ? cb_hr_main_ids($db,$scopePerson) : [];
    $branches=$main===[] ? [] : array_intersect_key(cb_smeny_sablony_pobocky($db),array_flip($main));
    $requested=filter_var($query['smr_pob']??0,FILTER_VALIDATE_INT);
    $selected=$requested!==false && isset($branches[$requested]) ? (int)$requested : (int)(array_key_first($branches)??0);
    return ['person'=>$person,'branches'=>$branches,'branch'=>$selected,
        'others'=>cb_smeny_planovani_edituje() && $selected>0];
}

/** Opravneni se vzdy odvozuje ze session a HR, nikoli z osoby nebo rozsahu zadaneho v URL. */
function cb_smeny_zadane_pozadavky(mysqli $db, string $week, array $query): array
{
    $context=cb_smeny_zadane_kontext($db,$query);
    $days=array_fill(1,7,[]);
    if ($context['person']<=0) return $context+['days'=>$days];
    $branch=$context['branches'][$context['branch']]??[];
    foreach(cb_smeny_zadane_data($db,$context['person'],$context['others'],$branch,$week) as $row) {
        $day=(int)$row['den_tydne'];
        $row['dny']=[];
        if ($row['cas_od']!==null && $row['cas_do']!==null) {
            $row['dny'][$day]=substr($row['cas_od'],0,5).'–'.substr($row['cas_do'],0,5);
        }
        $row['text']=cb_smeny_zadane_den($row,['date'=>$row['datum']],$day);
        $days[$day][]=$row;
    }
    return $context+['days'=>$days];
}

/** HPP vybira volno; nezadany tyden a odevzdany prazdny den maji odlisny vyznam. */
function cb_smeny_zadane_den(array $person, array $day, int $number): string
{
    if($person['rezim']==='hpp' || ($person['id_smeny_pozadavek']===null && (int)$person['je_hpp']===1)) {
        return $person['volno_datum']===$day['date'] ? 'Chce volno' : 'HPP';
    }
    if($person['id_smeny_pozadavek']===null) return 'Nezadáno';
    if($person['rezim']==='kdykoliv') return 'Kdykoliv';
    return $person['dny'][$number]??'Nechce pracovat';
}
