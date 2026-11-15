<?php
/* E-mail: uzky adapter prijeti a odevzdani propojeneho ukolu Co-Tymu, bez zmen pracovnich zamku posty. */
declare(strict_types=1);
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_osoba.php';

/** Dostupnost tlacitka se po migraci ridi novymi pravy, pred migraci zachova puvodni chovani. */
function em_ukoly_dostupne(mysqli $db,array $account,int $user): bool
{
    if($account['typ']==='osobni'||!uk_pripraveno($db))return false;
    if(!uk_tym_schema($db))return uk_ma_pravo($db,$user,505);
    $a=uk_tym_osoba($db,1,$user);return $a&&!empty($a['prava']['zaklada_ukoly']);
}

/** Presna vlastni vetev se znovu overi v transakci Co-Tymu; autorstvi samo neopravnuje k prevzeti. */
function em_ukoly_tym_akce(mysqli $db,int $user,int $task,string $action): void
{
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_prace.php';
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_dokoncit.php';
    try{
        $a=uk_tym_osoba($db,1,$user);if(!$a)throw new DomainException('Nemáte přístup do Co-Týmu.');
        $c=uk_tym_kontext($db,$task,$a);$mine=null;
        foreach($c['ucastnici'] as $m)if($m['odebran']===null&&(int)$m['uzivatel_typ']===1&&(int)$m['uzivatel']===$user){
            foreach($c['prideleni'] as $p)if((int)$p['id']===(int)$m['prideleni']&&(int)$p['zadani']===$task){if($action==='claim'||$m['prijato']!==null)$mine=$m;}
        }
        if(!$mine)throw new DomainException('Tento úkol vám není přidělený. Otevřete jeho detail v Co-Týmu.');
        $d=['id'=>$task,'verze'=>(int)$c['zadani']['verze'],'prideleni'=>(int)$mine['prideleni'],'obsah'=>'Vyřešeno přímo v E-mailu.','rozhodnuti'=>'odevzdat'];
        if($action==='done')uk_tym_dokoncit($db,$a,$d);
        elseif($mine['prijato']===null)uk_tym_prace($db,$a,$d,'prijmout');
    }catch(DomainException $e){throw new EmailValidace($e->getMessage(),'task_workflow');}
}
