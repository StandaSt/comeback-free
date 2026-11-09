<?php
declare(strict_types=1);
/* Nacte osobni dostupnost pro sedm dni. Pobocka pouze omezuje viditelne lidi pres MAIN,
 * nikdy se nepouziva jako vlastnost pozadavku. Manazerske pozice urcuje kategorie HR.
 * Volajici predava serverem overeny rozsah; dotaz nic nezapisuje.
 */

/** Jeden radek osoby a dne; EXISTS zabrani nasobeni pri vice soubeznych MAIN nebo vztazich. */
function cb_smeny_zadane_data(mysqli $db, int $person, bool $others, array $branch, string $week): array
{
    $start=new DateTimeImmutable(cb_hr_den($week));
    $calendar=[]; $values=[];
    for ($i=0;$i<7;$i++) {
        $calendar[]='SELECT '.($i+1).' AS den_tydne,CAST(? AS DATE) AS datum';
        $values[]=$start->modify('+'.$i.' days')->format('Y-m-d');
    }
    $sql='SELECT hp.id_person,'.cb_osoba_jmeno_sql('ou.id_person',true).' AS jmeno,
        cal.den_tydne,cal.datum,q.id_smeny_pozadavek,q.rezim,q.volno_datum,q.ulozeno,d.cas_od,d.cas_do,
        EXISTS(SELECT 1 FROM hr_pracovni_vztah pv WHERE pv.id_person=hp.id_person
            AND pv.platny=1 AND pv.zruseno IS NULL AND pv.id_pracovni_vztah_typ=1
            AND (pv.datum_nastupu IS NULL OR pv.datum_nastupu<=cal.datum)
            AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni>=cal.datum)) AS je_hpp
        FROM hr_person hp
        JOIN ('.implode(' UNION ALL ',$calendar).') cal ON 1=1
        LEFT JOIN '.cb_osoby_zdroj_sql().' ou ON ou.id_person=hp.id_person
        LEFT JOIN smeny_pozadavek q ON q.id_person=hp.id_person AND q.tyden_od=?
        LEFT JOIN smeny_pozadavek_den d ON d.id_smeny_pozadavek=q.id_smeny_pozadavek AND d.den_tydne=cal.den_tydne
        WHERE (hp.aktivni=1 OR q.id_smeny_pozadavek IS NOT NULL)
        AND (hp.id_person=? OR (?=1 AND hp.id_firma=? AND EXISTS(
            SELECT 1 FROM hr_pracoviste_main m WHERE m.id_person=hp.id_person AND m.id_pob=?
            AND m.platny=1 AND m.zruseno IS NULL
            AND (m.platnost_od IS NULL OR m.platnost_od<=cal.datum)
            AND (m.platnost_do IS NULL OR m.platnost_do>=cal.datum))))
        AND NOT EXISTS(SELECT 1 FROM hr_funkce f JOIN cis_funkce c ON c.id_funkce=f.id_funkce
            WHERE f.id_person=hp.id_person AND c.zarazeni=\'manazerske\' AND f.platny=1
            AND (f.platnost_od IS NULL OR f.platnost_od<=cal.datum)
            AND (f.platnost_do IS NULL OR f.platnost_do>=cal.datum))
        ORDER BY cal.den_tydne,jmeno,hp.id_person';
    $values[]=$week; $values[]=$person; $values[]=(int)$others;
    $values[]=(int)($branch['id_firma']??0); $values[]=(int)($branch['id_pob']??0);
    $stmt=$db->prepare($sql);
    $stmt->bind_param('ssssssssiiii',...$values); $stmt->execute();
    $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    return $rows;
}
