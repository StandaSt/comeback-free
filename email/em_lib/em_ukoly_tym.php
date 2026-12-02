<?php
/* E-mail: dostupne akce a srozumitelny prehled cekajicich osob u propojeneho ukolu Co-Tymu. */
declare(strict_types=1);
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_osoba.php';
require_once __DIR__.'/../../ukoly/uk_db/uk_tym_detail_nacist.php';
require_once __DIR__.'/../../ukoly/uk_db/uk_tym_lide_nacist.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_vetve_stav.php';

/** Stejne jednoznacne vlastni prideleni pouziva nabidka tlacitek i skutecna akce. */
function em_ukoly_tym_moznosti(array $actor,array $context): array
{
    $out=['claim'=>[], 'done'=>[], 'resume'=>[]];$task=$context['zadani'];
    $right=$task['typ']==='projekt'?'resi_projekty':'resi_ukoly';
    if(empty($context['pristup']['vidi'])||$task['stav']==='uzavreno'||empty($actor['prava'][$right]))return $out;
    $branches=uk_tym_vetve_stav($context);
    foreach($branches as $id=>$branch){
        foreach($branch['clenove'] as $member){
            if(!uk_tym_je($actor,(int)$member['uzivatel_typ'],(int)$member['uzivatel']))continue;
            if($member['prijato']===null&&in_array($branch['stav'],['nabidnuto','resi'],true))$out['claim'][]=$member;
            // Odpoved na jiz prijaty ukol obnovuje pouze zamek rozepsaneho e-mailu.
            if($member['prijato']!==null&&$branch['stav']==='resi')$out['resume'][]=$member;
            if($member['prijato']!==null&&uk_tym_vetev_k_odevzdani($branches,$id))$out['done'][]=$member;
            break;
        }
    }
    // Projekt navic nelze odevzdat pred uzavrenim jeho jednotlivych ukolu.
    if($task['typ']==='projekt')foreach($context['ukoly'] as $child)if(!empty($child['projekt_id'])&&$child['stav']!=='uzavreno')$out['done']=[];
    return $out;
}

/** Uvadi lidi na tahu, nikoli pouze puvodni prijemce; skryte delegace nezverejnuje. */
function em_ukoly_tym_ceka(array $context): array
{
    $task=$context['zadani'];$out=[];
    $add=static function(int $type,int $id)use(&$out): void{if($id>0)$out[$type.':'.$id]=['typ'=>$type,'id'=>$id];};
    if($task['stav']==='uzavreno')return [];
    if(in_array($task['stav'],['hotovo','namitka'],true)){
        $add((int)$task['zadavatel_typ'],(int)$task['zadavatel']);return array_values($out);
    }
    $branches=uk_tym_vetve_stav($context);
    foreach($branches as $id=>$branch){
        if(empty($context['pristup']['plny'])&&empty($context['pristup']['vetve'][$id]))continue;
        if($branch['stav']==='uzavreno')continue;
        if($branch['stav']==='hotovo'){
            if($branch['nadrazene_id'])$add((int)$branch['zadal_typ'],(int)$branch['zadal']);continue;
        }
        $pending=array_filter($branch['clenove'],static fn($m)=>$m['prijato']===null);
        if($pending){foreach($pending as $m)$add((int)$m['uzivatel_typ'],(int)$m['uzivatel']);continue;}
        // Pri cekani na delegaci je na tahu jeji resitel nebo kontrolujici, ne nadrazena vetev.
        $waiting=false;foreach($branches as $child)if((int)$child['nadrazene_id']===$id&&$child['stav']!=='uzavreno')$waiting=true;
        if(!$waiting)foreach($branch['clenove'] as $m)$add((int)$m['uzivatel_typ'],(int)$m['uzivatel']);
    }
    return array_values($out);
}

/** Bez pristupu k detailu nejsou dostupne zadne akce; cteni posty tim zustava funkcni. */
function em_ukoly_tym_prehled(mysqli $db,int $user,int $task): array
{
    $out=['claim'=>false,'done'=>false,'task_open'=>false,'cekajici'=>''];
    $actor=em_ukoly_tym_ctenar($db,$user);if(!$actor)return $out;
    try{$context=uk_tym_kontext($db,$task,$actor);}catch(DomainException){return $out;}
    $options=em_ukoly_tym_moznosti($actor,$context);
    $out['claim']=count($options['claim'])===1;$out['done']=count($options['done'])===1;$out['task_open']=true;
    $people=em_ukoly_tym_ceka($context);$names=uk_tym_jmena($db,$people);$labels=[];
    foreach($people as $person){$name=$names[uk_tym_klic($person)]??'';if($name!==''&&!str_starts_with($name,'Účet #'))$labels[]=$name;else $labels[]='uživatel, jehož jméno není dostupné';}
    $out['cekajici']=implode(', ',array_unique($labels));return $out;
}

/** Seznam muze obsahovat desitky zprav; identitu pro cteni nacitame jen jednou za pozadavek. Zapis ji overuje cerstve. */
function em_ukoly_tym_ctenar(mysqli $db,int $user): ?array
{
    static $cache;$cache??=new WeakMap();$users=$cache[$db]??[];
    if(!array_key_exists($user,$users)){$users[$user]=uk_tym_osoba($db,1,$user);$cache[$db]=$users;}
    return $users[$user];
}

/** Dostupnost tlacitka se po migraci ridi novymi pravy, pred migraci zachova puvodni chovani. */
function em_ukoly_dostupne(mysqli $db,array $account,int $user): bool
{
    if($account['typ']==='osobni'||!uk_pripraveno($db))return false;
    if(!uk_tym_schema($db))return uk_ma_pravo($db,$user,505);
    $a=em_ukoly_tym_ctenar($db,$user);return $a&&!empty($a['prava']['zaklada_ukoly']);
}

/** Presna vlastni vetev se znovu overi v transakci Co-Tymu; autorstvi samo neopravnuje k prevzeti. */
function em_ukoly_tym_akce(mysqli $db,int $user,int $task,string $action): void
{
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_prace.php';
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_dokoncit.php';
    try{
        $a=uk_tym_osoba($db,1,$user);if(!$a)throw new DomainException('Nemáte přístup do Co-Týmu.');
        $c=uk_tym_kontext($db,$task,$a);
        $options=em_ukoly_tym_moznosti($a,$c);$mine=$options[$action]??[];
        if($action==='claim'&&!$mine)$mine=$options['resume'];
        if(count($mine)!==1)throw new DomainException('Tuto akci dokončete v detailu úkolu v Co-Týmu.');
        $member=$mine[0];
        $d=['id'=>$task,'verze'=>(int)$c['zadani']['verze'],'prideleni'=>(int)$member['prideleni'],'obsah'=>'Vyřešeno přímo v E-mailu.','rozhodnuti'=>'odevzdat'];
        if($action==='done')uk_tym_dokoncit($db,$a,$d);
        elseif($member['prijato']===null)uk_tym_prace($db,$a,$d,'prijmout');
    }catch(DomainException $e){throw new EmailValidace($e->getMessage(),'task_workflow');}
}
