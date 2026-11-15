<?php
/* Co-Tym: odevzdani a kontrola prace oddeluji 100 procent od potvrzeneho uzavreni. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';

/** Resitel odevzdava vlastni vetev; cely ukol uzavira jeho zadavatel nebo vedouci projektu. */
function uk_tym_dokoncit(mysqli $db,array $a,array $d): int
{
    return uk_tym_zmenit($db,$a,$d,static function(array $t,array $c)use($db,$a,$d):void{
        $action=(string)($d['rozhodnuti']??'odevzdat');$branch=(int)($d['prideleni']??0);$text=uk_text($d,'obsah',4000);
        if($action==='odevzdat'){
            uk_tym_vlastni_prideleni($a,$c,$branch);
            // Projekt nesmi skokem prepsat vypocteny postup na 100 %, pokud jeho ukoly jeste nejsou uzavrene.
            if($t['typ']==='projekt'&&uk_sql($db,"SELECT 1 FROM uk_zadani WHERE projekt_id=? AND stav<>'uzavreno' LIMIT 1",[(int)$t['id']])->get_result()->num_rows)throw new DomainException('Nejdříve uzavřete všechny úkoly projektu.');
            uk_sql($db,"UPDATE uk_prideleni SET stav='hotovo' WHERE id=?",[$branch]);
            uk_sql($db,"UPDATE uk_zadani SET stav='hotovo',procenta=100,posledni_prace=NOW() WHERE id=?",[(int)$t['id']]);
        }elseif(in_array($action,['uzavrit','vratit','zrusit'],true)){
            if(!$c['pristup']['plny'])throw new DomainException('Výsledek potvrzuje zadavatel.');
            if($action==='uzavrit'){
                if($t['stav']!=='hotovo')throw new DomainException('Řešitel ještě práci neodevzdal.');
                if($t['typ']==='projekt'&&uk_sql($db,"SELECT 1 FROM uk_zadani WHERE projekt_id=? AND stav<>'uzavreno' LIMIT 1",[(int)$t['id']])->get_result()->num_rows)throw new DomainException('Nejdříve uzavřete všechny úkoly projektu.');
            }
            if($action==='zrusit'&&$t['typ']==='projekt'&&uk_sql($db,"SELECT 1 FROM uk_zadani WHERE projekt_id=? AND stav<>'uzavreno' LIMIT 1",[(int)$t['id']])->get_result()->num_rows)throw new DomainException('Nejdříve dokončete nebo zrušte úkoly projektu.');
            uk_sql($db,'UPDATE uk_zadani SET stav=?,procenta_rucne=NULL WHERE id=?',[$action==='vratit'?'resi':'uzavreno',(int)$t['id']]);
        }else throw new DomainException('Neplatné rozhodnutí.');
        uk_tym_historie($db,(int)$t['id'],$a,$action,$text,[],$branch?:null);
        uk_tym_oznamit($db,(int)$t['id'],$action,'tym-stav:'.$t['id'].':'.((int)$t['verze']+1),$branch?:null);
    });
}
