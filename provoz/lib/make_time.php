<?php
// Sdili vypocet MT z cookingTimeMinutes nad 4 minuty; storna zahrnuje jen se zaznamenanym dokoncenim pripravy.
declare(strict_types=1);

/** Jednotny popis bezne hodnoty reportu a jejiho vazeneho mesicniho souhrnu. */
function cb_mt_popis(): string
{
    return 'Make time = součet zahrnutých hodnot cookingTimeMinutes z Restie větších než 4 minuty / počet zahrnutých objednávek. Storna (canceled, rejected, expired, not_accepted, cancel_accepted) se započítají jen s vyplněným preparedAt, tedy časem dokončení přípravy. Ostatní objednávky včetně předobjednávek mají pouze podmínku nad 4 minuty. Každá objednávka se započítá jednou. Denní průměr se převádí na sekundy a zaokrouhlí. Měsíční souhrn váží uložené denní průměry počtem zahrnutých objednávek.';
}

/** Stejne objednavky musi vstupovat do denniho prumeru, historie i vah mesicnich souhrnu. */
function cb_mt_sql_podminka(string $alias='c',string $statusAlias='s'): string
{
    if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$alias)||!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$statusAlias)){throw new InvalidArgumentException('Neplatný alias časů nebo stavu objednávek.');}
    return $alias.'.cas_pripravy>4 AND (COALESCE('.$statusAlias.".nazev,'') NOT IN ('canceled','rejected','expired','not_accepted','cancel_accepted') OR ".$alias.'.cas_pripr_v IS NOT NULL)';
}

/** SQL vyraz se pouziva primo mezi ostatnimi hodnotami bezneho reportu i v historickem prepoctu. */
function cb_mt_sql_cas(string $alias='c',string $statusAlias='s'): string
{
    return 'CASE WHEN '.cb_mt_sql_podminka($alias,$statusAlias).' THEN '.$alias.'.cas_pripravy*60 ELSE NULL END';
}

/** Vaha denniho snapshotu se cte z objednavek; nevyzaduje nove sloupce ani samostatny zapis MT. */
function cb_mt_sql_pocet(string $reportAlias='r'): string
{
    if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$reportAlias)){throw new InvalidArgumentException('Neplatný alias reportu.');}
    return '(SELECT COUNT(*) FROM objednavky_restia mt_o JOIN obj_casy mt_c ON mt_c.id_obj=mt_o.id_obj
        LEFT JOIN cis_obj_stav mt_s ON mt_s.id_stav=mt_o.id_stav
        WHERE mt_o.id_pob='.$reportAlias.'.id_pob AND mt_c.report='.$reportAlias.'.datum_reportu AND '.cb_mt_sql_podminka('mt_c','mt_s').')';
}

/** Hromadny cteci vypocet po dnech pro kontrolni a historicky prepocet; zdrojove objednavky se nemeni. */
function cb_mt_dny(mysqli $db,int $branch,string $from,string $to): array
{
    $where='c.report>=? AND c.report<?'.($branch>0?' AND o.id_pob=?':'');
    $stmt=$db->prepare('SELECT o.id_pob,c.report datum,SUM('.cb_mt_sql_cas().') soucet,COUNT('.cb_mt_sql_cas().') pocet
        FROM objednavky_restia o JOIN obj_casy c ON c.id_obj=o.id_obj LEFT JOIN cis_obj_stav s ON s.id_stav=o.id_stav WHERE '.$where.' GROUP BY c.report,o.id_pob ORDER BY c.report,o.id_pob');
    $params=[$from,$to];$types='ss';if($branch>0){$params[]=$branch;$types.='i';}
    $stmt->bind_param($types,...$params);$stmt->execute();$out=[];
    foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r){$sum=(int)$r['soucet'];$count=(int)$r['pocet'];$out[$r['datum'].':'.$r['id_pob']]=['sum'=>$sum,'count'=>$count,'average'=>$count?(int)round($sum/$count):null];}
    $stmt->close();return $out;
}
