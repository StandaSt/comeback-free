<?php
/* Co-Tym: detail a jeho kontext se nacte davkove, pocet dotazu neroste s poctem lidi ani bodu. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
require_once __DIR__.'/../uk_lib/uk_tym_pristup.php';

/** Nacte cely projektovy kontext ctyrmi dotazy; tajny obsah se do sablony dostane az po autorizaci. */
function uk_tym_kontext(mysqli $db,int $id,array $actor): array
{
    $t=uk_sql($db,'SELECT * FROM uk_zadani WHERE id=?',[$id])->get_result()->fetch_assoc();
    if(!$t)throw new DomainException('Zadání není dostupné.');
    $root=(int)($t['projekt_id']?:$t['id']);
    $tasks=uk_sql($db,'SELECT * FROM uk_zadani WHERE id=? OR projekt_id=? ORDER BY id',[$root,$root])->get_result()->fetch_all(MYSQLI_ASSOC);
    $assign=uk_sql($db,'SELECT p.* FROM uk_prideleni p JOIN uk_zadani z ON z.id=p.zadani WHERE z.id=? OR z.projekt_id=? ORDER BY p.id',[$root,$root])->get_result()->fetch_all(MYSQLI_ASSOC);
    $members=uk_sql($db,'SELECT u.* FROM uk_ucastnik u JOIN uk_prideleni p ON p.id=u.prideleni JOIN uk_zadani z ON z.id=p.zadani WHERE z.id=? OR z.projekt_id=? ORDER BY u.id',[$root,$root])->get_result()->fetch_all(MYSQLI_ASSOC);
    return uk_tym_kontext_overit($actor,$t,$tasks,$assign,$members);
}

/** Stejna objektova kontrola slouzi detailu i hromadne nactenemu planovaci. */
function uk_tym_kontext_overit(array $actor,array $t,array $tasks,array $assign,array $members): array
{
    $project=null;foreach($tasks as $x)if($x['typ']==='projekt')$project=$x;
    $rights=uk_tym_opravneni($actor,$t,$project,$assign,$members);
    if(!$rights['vidi'])throw new DomainException('Zadání není dostupné.');
    return ['zadani'=>$t,'projekt'=>$project,'ukoly'=>$tasks,'prideleni'=>$assign,'ucastnici'=>$members,'pristup'=>$rights];
}

/** Jedna pojmenovana podminka chrani komunikaci i stahovani priloh pred prunikem mezi vetvemi. */
function uk_tym_obsah_viditelny(array $access,?int $branch): bool
{
    return $access['plny']||($branch===null&&(!empty($access['spolecne'])||!empty($access['prehled'])))||($branch!==null&&isset($access['vetve'][$branch]));
}
