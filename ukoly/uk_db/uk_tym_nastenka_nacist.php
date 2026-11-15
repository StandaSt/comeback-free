<?php
/* Co-Tym: strankovana nastenka vyhledava jen vlastni zadani a aktivni clenstvi po indexech. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';

/** Vlastni projekty a ukoly se spoji pred LIMIT; cizi zadani se nikdy nefiltuji az v HTML. */
function uk_tym_nastenka(mysqli $db,array $a,string $filter,int $page,string $search=''): array
{
    $page=max(1,$page);$offset=($page-1)*40;
    $scope="SELECT z.id FROM uk_zadani z WHERE z.zadavatel_typ=? AND z.zadavatel=?
        UNION SELECT p.zadani FROM uk_ucastnik u JOIN uk_prideleni p ON p.id=u.prideleni WHERE u.uzivatel_typ=? AND u.uzivatel=? AND u.odebran IS NULL
        UNION SELECT z.id FROM uk_zadani z JOIN uk_zadani root ON root.id=z.projekt_id WHERE root.zadavatel_typ=? AND root.zadavatel=?
        UNION SELECT z.id FROM uk_zadani z JOIN uk_prideleni p ON p.zadani=z.projekt_id JOIN uk_ucastnik u ON u.prideleni=p.id WHERE u.uzivatel_typ=? AND u.uzivatel=? AND u.odebran IS NULL";
    $params=[$a['typ'],$a['id'],$a['typ'],$a['id'],$a['typ'],$a['id'],$a['typ'],$a['id']];
    if($a['typ']===1){$scope.=' UNION SELECT z.projekt_id FROM uk_zadani z JOIN uk_prideleni p ON p.zadani=z.id JOIN uk_ucastnik u ON u.prideleni=p.id WHERE z.projekt_id IS NOT NULL AND u.uzivatel_typ=1 AND u.uzivatel=? AND u.odebran IS NULL';$params[]=$a['id'];}
    $where="z.stav<>'uzavreno'";
    if($filter==='archiv')$where="z.stav='uzavreno'";
    if($filter==='zadal'){$where.=' AND z.zadavatel_typ=? AND z.zadavatel=?';array_push($params,$a['typ'],$a['id']);}
    if($filter==='projekty')$where.=" AND z.typ='projekt'";
    if($search!==''){$where.=' AND z.nazev LIKE ?';$params[]='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';}
    // Odebrany prijemce projektu nesmi pres vlastni stare podukoly obejit odebrani projektu.
    $where.=' AND NOT EXISTS(SELECT 1 FROM uk_prideleni rp JOIN uk_ucastnik ru ON ru.prideleni=rp.id JOIN uk_zadani root ON root.id=rp.zadani WHERE rp.zadani=z.projekt_id AND NOT(root.zadavatel_typ=ru.uzivatel_typ AND root.zadavatel=ru.uzivatel) AND ru.uzivatel_typ=? AND ru.uzivatel=? AND ru.odebran IS NOT NULL AND NOT EXISTS(SELECT 1 FROM uk_ucastnik au WHERE au.prideleni=rp.id AND au.uzivatel_typ=ru.uzivatel_typ AND au.uzivatel=ru.uzivatel AND au.odebran IS NULL))';
    array_push($params,$a['typ'],$a['id']);
    return uk_sql($db,"SELECT z.id,z.typ,z.nazev,z.projekt_id,z.zadavatel,z.zadavatel_typ,z.stav,z.termin,z.procenta,z.procenta_rucne,z.zmeneno FROM uk_zadani z JOIN ($scope) own ON own.id=z.id WHERE $where ORDER BY z.termin IS NULL,z.termin,z.id LIMIT 41 OFFSET $offset",$params)->get_result()->fetch_all(MYSQLI_ASSOC);
}
