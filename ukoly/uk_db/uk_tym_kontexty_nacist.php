<?php
/* Co-Tym: cele kontexty davky upozorneni ctyrmi dotazy bez ohledu na pocet prijemcu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_detail_nacist.php';

/** Data jeste nejsou autorizovana; kazdy prijemce musi projit uk_tym_kontext_overit. */
function uk_tym_kontexty_nacist(mysqli $db,array $ids): array
{
    $ids=array_values(array_unique(array_map('intval',$ids)));if(!$ids)return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $roots=array_column(uk_sql($db,'SELECT DISTINCT COALESCE(projekt_id,id) koren FROM uk_zadani WHERE id IN ('.$marks.')',$ids)->get_result()->fetch_all(MYSQLI_ASSOC),'koren');
    if(!$roots)return [];$marks=implode(',',array_fill(0,count($roots),'?'));$params=[...$roots,...$roots];
    $tasks=uk_sql($db,'SELECT * FROM uk_zadani WHERE id IN ('.$marks.') OR projekt_id IN ('.$marks.')',$params)->get_result()->fetch_all(MYSQLI_ASSOC);
    $assign=uk_sql($db,'SELECT p.*,COALESCE(z.projekt_id,z.id) koren FROM uk_prideleni p JOIN uk_zadani z ON z.id=p.zadani WHERE z.id IN ('.$marks.') OR z.projekt_id IN ('.$marks.')',$params)->get_result()->fetch_all(MYSQLI_ASSOC);
    $members=uk_sql($db,'SELECT u.*,COALESCE(z.projekt_id,z.id) koren FROM uk_ucastnik u JOIN uk_prideleni p ON p.id=u.prideleni JOIN uk_zadani z ON z.id=p.zadani WHERE z.id IN ('.$marks.') OR z.projekt_id IN ('.$marks.')',$params)->get_result()->fetch_all(MYSQLI_ASSOC);
    $groups=[];$out=[];
    foreach($tasks as $t)$groups[(int)($t['projekt_id']?:$t['id'])]['ukoly'][]=$t;
    foreach($assign as $p)$groups[(int)$p['koren']]['prideleni'][]=$p;
    foreach($members as $m)$groups[(int)$m['koren']]['ucastnici'][]=$m;
    foreach($tasks as $t)if(in_array((int)$t['id'],$ids,true))$out[(int)$t['id']]=['zadani'=>$t]+$groups[(int)($t['projekt_id']?:$t['id'])]+['prideleni'=>[],'ucastnici'=>[]];
    return $out;
}
