<?php
declare(strict_types=1);
/* Účel: Hromadně načte HR zařazení kandidátů pro plánované dny a jednou vyhodnotí každou dvojici osoba–den. Data žijí pouze v jednom načtení nabídky; zápis směny si načítá čerstvý stav. */
require_once __DIR__.'/../../common/lib/hr_pracoviste_main.php';

/** Šest společných dotazů zachovává přesné denní podmínky původních samostatných kontrol HR. */
function cb_smeny_planovani_hr_nacist(mysqli $db, array $personIds, array $dates): array
{
    $ids=array_values(array_unique(array_filter(array_map('intval',$personIds),static fn(int $id):bool=>$id>0)));
    $dates=array_values(array_unique(array_map('cb_hr_den',$dates)));
    if ($ids===[] || $dates===[]) return [];
    $people=implode(',',$ids);
    $calendar='('.implode(' UNION ALL ',array_map(static fn(string $date):string=>"SELECT '$date' datum",$dates)).')';
    $data=[];
    foreach ($dates as $date) foreach ($ids as $id) {
        $data[$date][$id]=['sloty'=>[],'main'=>[],'pokryti'=>[],'funkce'=>[],'hlavicky'=>0,'nazvy'=>[]];
    }
    $queries=[
        'sloty'=>'SELECT s.id_person,cal.datum,s.id_slot FROM hr_slot s CROSS JOIN '.$calendar.' cal
            WHERE s.id_person IN ('.$people.') AND '.cb_hr_ucinne_sql('s','cal.datum'),
        'main'=>'SELECT m.id_person,cal.datum,m.id_pob FROM hr_pracoviste_main m CROSS JOIN '.$calendar.' cal
            WHERE m.id_person IN ('.$people.') AND '.cb_hr_ucinne_sql('m','cal.datum'),
        'pokryti'=>'SELECT DISTINCT w.id_person,cal.datum,w.id_pob FROM '.cb_hr_mista_sql().' w CROSS JOIN '.$calendar.' cal
            WHERE w.id_person IN ('.$people.') AND '.cb_hr_ucinne_sql('w','cal.datum'),
        // Funkce záměrně přebírá pravidlo cb_hr_funkce_osoby: rozhoduje platny a interval, nikoli zruseno.
        'funkce'=>'SELECT f.id_person,cal.datum,c.zarazeni FROM hr_funkce f JOIN cis_funkce c ON c.id_funkce=f.id_funkce
            CROSS JOIN '.$calendar.' cal WHERE f.id_person IN ('.$people.') AND f.platny=1
            AND (f.platnost_od IS NULL OR f.platnost_od<=cal.datum) AND (f.platnost_do IS NULL OR f.platnost_do>=cal.datum)',
        'hlavicky'=>'SELECT h.id_person,cal.datum,COUNT(*) pocet FROM hr_misto_vykonu_prace h CROSS JOIN '.$calendar.' cal
            WHERE h.id_person IN ('.$people.') AND '.cb_hr_ucinne_sql('h','cal.datum').' GROUP BY h.id_person,cal.datum',
        'nazvy'=>'SELECT DISTINCT h.id_person,cal.datum,COALESCE(o.nazev,b.nazev) nazev
            FROM hr_misto_vykonu_prace h JOIN hr_misto_vykonu_prace_polozka i USING(id_hr_misto_vykonu_prace)
            LEFT JOIN cis_oblast_prace o ON o.id_oblast_prace=i.id_oblast_prace LEFT JOIN pobocka b ON b.id_pob=i.id_pob
            CROSS JOIN '.$calendar.' cal WHERE h.id_person IN ('.$people.') AND '.cb_hr_ucinne_sql('h','cal.datum').' ORDER BY nazev',
    ];
    foreach ($queries as $kind=>$sql) {
        $result=$db->query($sql);
        while ($row=$result->fetch_assoc()) {
            $person=&$data[$row['datum']][(int)$row['id_person']];
            switch ($kind) {
                case 'sloty': $person[$kind][]=['id_slot'=>$row['id_slot']]; break;
                case 'main': case 'pokryti': $person[$kind][]=(int)$row['id_pob']; break;
                case 'funkce': $person[$kind][]=['zarazeni'=>$row['zarazeni']]; break;
                case 'hlavicky': $person[$kind]=(int)$row['pocet']; break;
                case 'nazvy': $person[$kind][]=$row['nazev']; break;
            }
            unset($person);
        }
        $result->free();
    }
    return $data;
}

/** Výsledek sdílí všechny sloty osoby v daném dni; žádná mezipaměť nepřežívá načtení nabídky. */
function cb_smeny_planovani_hr_den(array &$data, int $idPerson, string $date): array
{
    $person=&$data[$date][$idPerson];
    if (!isset($person['vysledek'])) {
        if (count($person['funkce'])>1) throw new DomainException('Funkce osoby mají překrývající se platnost.');
        $person['vysledek']=[
            'chyby'=>cb_hr_zarazeni_chyby_z_dat($person['funkce'][0]??null,$person['sloty'],$person['main'],$person['pokryti'],$person['hlavicky']),
            'oblast'=>implode(', ',$person['nazvy']),
        ];
    }
    return $person['vysledek'];
}
