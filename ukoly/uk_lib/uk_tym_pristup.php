<?php
/* Co-Tym: cista pravidla viditelnosti vetvi, bez HR levelu a bez pristupu z pouheho clenstvi ve firme. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_osoba.php';

/** Porovna oba dilky identity, nikoliv samotne cislo uctu. */
function uk_tym_je(array $a,int $typ,int $id): bool { return $a['typ']===$typ&&$a['id']===$id; }

/** Autor ma trvalou odpovednost a pristup az do uzavreni i pote pro historii. */
function uk_tym_autor(array $a,array $t): bool { return uk_tym_je($a,(int)$t['zadavatel_typ'],(int)$t['zadavatel']); }

/** Vypocita viditelne vetve z aktivnich clenstvi; nahoru se pristup nikdy nededi. */
function uk_tym_vetve(array $a,array $assignments,array $members): array
{
    $visible=[];
    foreach($members as $m)if($m['odebran']===null&&uk_tym_je($a,(int)$m['uzivatel_typ'],(int)$m['uzivatel']))$visible[(int)$m['prideleni']]=true;
    $children = [];
    foreach ($assignments as $branch) {
        if (!empty($branch['nadrazene_id'])) $children[(int)$branch['nadrazene_id']][] = (int)$branch['id'];
    }
    $queue = array_keys($visible);
    for ($i=0; $i<count($queue); $i++) {
        foreach ($children[$queue[$i]] ?? [] as $id) {
            if (isset($visible[$id])) continue;
            $visible[$id] = true;
            $queue[] = $id;
        }
    }
    return $visible;
}

/** Autor projektu a aktivni prijemce projektu vidi jeho cele rizeni, nikoli clen jineho ukolu. */
function uk_tym_ridi_projekt(array $a,?array $project,array $assignments,array $members): bool
{
    if(!$project)return false;
    if(uk_tym_autor($a,$project))return true;
    $ids=[];foreach($assignments as $p)if((int)$p['zadani']===(int)$project['id'])$ids[(int)$p['id']]=true;
    foreach($members as $m)if(isset($ids[(int)$m['prideleni']])&&$m['odebran']===null&&uk_tym_je($a,(int)$m['uzivatel_typ'],(int)$m['uzivatel']))return true;
    return false;
}

/** U zadani oddeli vlastni reseni od souhrnneho prehledu projektu dostupneho internim ucastnikum. */
function uk_tym_opravneni(array $a,array $t,?array $project,array $assignments,array $members): array
{
    if($project&&!uk_tym_autor($a,$project)){
        $projectBranches=[];foreach($assignments as $p)if((int)$p['zadani']===(int)$project['id'])$projectBranches[(int)$p['id']]=true;
        $past=false;$active=false;
        foreach($members as $m)if(isset($projectBranches[(int)$m['prideleni']])&&uk_tym_je($a,(int)$m['uzivatel_typ'],(int)$m['uzivatel'])){if($m['odebran']===null)$active=true;else $past=true;}
        if($past&&!$active)return ['plny'=>false,'vetve'=>[],'resi'=>[],'vidi'=>false,'prehled'=>false,'spolecne'=>false];
    }
    $all=uk_tym_autor($a,$t)||uk_tym_ridi_projekt($a,$project,$assignments,$members);
    $branches=uk_tym_vetve($a,$assignments,$members);
    $own=[];$accepted=[];$shared=false;
    // Spolecny obsah zadavatele patri primym prijemcum; dalsi delegace jej automaticky neotevira.
    foreach($assignments as $p)if((int)$p['zadani']===(int)$t['id']&&isset($branches[(int)$p['id']])){$own[(int)$p['id']]=true;if(empty($p['nadrazene_id']))$shared=true;}
    foreach($members as $m)if(isset($own[(int)$m['prideleni']])&&$m['odebran']===null&&$m['prijato']!==null&&uk_tym_je($a,(int)$m['uzivatel_typ'],(int)$m['uzivatel']))$accepted[(int)$m['prideleni']]=true;
    $overview=$t['typ']==='projekt'&&$a['typ']===1&&!!$branches;
    return ['plny'=>$all,'vetve'=>$own,'resi'=>$accepted,'vidi'=>$all||!!$own||$overview,'prehled'=>$overview,'spolecne'=>$all||$overview||$shared];
}
