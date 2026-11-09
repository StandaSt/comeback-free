<?php
/* Co-Link: počítá soukromé zprávy z účastníků, skupinová odeslání a aktuálně dostupné nepřečtené bez evidence příjemců. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../co_lib/co_pristup_sql.php';

/** Zdroje přidávají oddělené události; více příjemců ani příloh tak nenásobí odeslané zprávy. */
function co_vyuziti_data_nacist(string $from,string $to,?int $user=null,string $dimension='uzivatel',array $readers=[]): array
{
    if (!in_array($dimension,['uzivatel','den','typ'],true)) throw new InvalidArgumentException('Neplatné seskupení statistiky.');
    // Nepřečtené používají stejný přístup jako komunikátor; právo 700 a aktivní osoby dodává služba.
    $readers=array_values(array_unique(array_filter(array_map('intval',$readers),static fn(int $id): bool=>$id>0)));
    $allowed=$readers?implode(',',$readers):'0';
    $access=co_pristup_podminka_sql('u.id_user','k');
    $source="SELECT z.autor uzivatel,z.vytvoreno cas,k.typ,'odeslano' druh FROM co_zprava z JOIN co_konverzace k ON k.id=z.konverzace WHERE z.vytvoreno>=? AND z.vytvoreno<?
        UNION ALL SELECT c.uzivatel,z.vytvoreno,k.typ,'prijato'
        FROM co_zprava z JOIN co_konverzace k ON k.id=z.konverzace AND k.typ='soukroma'
        JOIN co_clen c ON c.konverzace=k.id AND c.uzivatel<>z.autor WHERE z.vytvoreno>=? AND z.vytvoreno<?
        UNION ALL SELECT u.id_user,z.vytvoreno,k.typ,'neprecteno'
        FROM co_zprava z JOIN co_konverzace k ON k.id=z.konverzace
        JOIN user u ON u.id_user IN ($allowed) AND u.id_user<>z.autor
        WHERE z.vytvoreno>=? AND z.vytvoreno<? AND z.smazano IS NULL AND $access
        AND NOT EXISTS(SELECT 1 FROM co_precteni p WHERE p.zprava=z.id AND p.uzivatel=u.id_user)
        UNION ALL SELECT n.uzivatel,n.otevreno,'',CONCAT('otevreno_',n.platforma) FROM co_vyuziti_navsteva n WHERE n.otevreno>=? AND n.otevreno<?
        UNION ALL SELECT d.uzivatel,CAST(d.den AS DATETIME),'','aktivita' FROM co_vyuziti_den d WHERE d.den>=DATE(?) AND d.den<DATE_ADD(DATE(?),INTERVAL 1 DAY)
        UNION ALL SELECT p.uzivatel,p.kdy,k.typ,'aktivita' FROM co_precteni p JOIN co_zprava z ON z.id=p.zprava JOIN co_konverzace k ON k.id=z.konverzace WHERE p.kdy>=? AND p.kdy<?";
    $params=[];
    for ($i=0;$i<6;$i++) array_push($params,$from,$to);
    $key=match($dimension) {'den'=>'DATE(e.cas)','typ'=>'e.typ',default=>'e.uzivatel'};
    $where=$user===null?'':' WHERE e.uzivatel=?';
    if ($user!==null) $params[]=$user;
    $sql="SELECT $key skupina,MAX(e.uzivatel) uzivatel,
        SUM(e.druh='odeslano') odeslano,
        SUM(e.druh='odeslano' AND e.typ='soukroma') soukrome_out,
        SUM(e.druh='prijato') soukrome_in,
        SUM(e.druh='odeslano' AND e.typ IN ('skupina','kanal')) skupiny_out,
        SUM(e.druh='neprecteno') neprectene,
        SUM(e.druh='otevreno_pc') pc,SUM(e.druh='otevreno_mobil') mobil,SUM(e.druh='otevreno_nezname') nezname,
        COUNT(DISTINCT CASE WHEN e.druh NOT IN ('prijato','neprecteno') THEN DATE(e.cas) END) aktivni_dny,
        MAX(CASE WHEN e.druh='odeslano' THEN e.cas END) posledni_odeslani,
        MAX(CASE WHEN e.druh LIKE 'otevreno_%' THEN e.cas END) posledni_otevreni
        FROM ($source) e$where GROUP BY $key";
    if ($dimension==='uzivatel') $sql='SELECT s.*,COALESCE('.cb_osoba_jmeno_sql('s.uzivatel').',CONCAT(\'Uživatel #\',s.uzivatel)) jmeno FROM ('.$sql.') s';
    return co_rows($sql,$params);
}
