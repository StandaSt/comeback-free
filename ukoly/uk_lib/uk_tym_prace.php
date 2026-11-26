<?php
/* Co-Tym: prijeti prace, zapis vysledku a pruhledne korekce procent zadavatelem. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';
require_once __DIR__.'/uk_tym_oznameni.php';

/** Samotny komentar nemeni postup ani hodiny stagnace; pracovni zaznam je samostatna akce. */
function uk_tym_prace(mysqli $db,array $a,array $d,string $action): int
{
    return uk_tym_zmenit($db,$a,$d,static function(array $t,array $c)use($db,$a,$d,$action):void{
        $id=(int)$t['id'];$branch=(int)($d['prideleni']??0);
        if($action==='prijmout'){
            uk_tym_vyzaduj_pravo($a,$t['typ']==='projekt'?'resi_projekty':'resi_ukoly');
            $assigned = uk_tym_vlastni_prideleni($a,$c,$branch,false);
            if (in_array($assigned['stav'], ['hotovo','uzavreno'], true)) {
                throw new DomainException('Tato práce již byla odevzdána.');
            }
            uk_sql($db,'UPDATE uk_ucastnik SET prijato=COALESCE(prijato,NOW()) WHERE prideleni=? AND uzivatel_typ=? AND uzivatel=? AND odebran IS NULL',[$branch,$a['typ'],$a['id']]);
            uk_sql($db,"UPDATE uk_prideleni SET stav='resi',prijato=COALESCE(prijato,NOW()) WHERE id=?",[$branch]);
            uk_sql($db,"UPDATE uk_zadani SET stav='resi',posledni_prace=NOW() WHERE id=? AND stav='nabidnuto'",[$id]);
            uk_tym_historie($db,$id,$a,'prijato','Přijal/a zadání k řešení.',[],$branch);
        }else{
            $text=uk_text($d,'obsah',10000);$manager=$c['pristup']['plny'];
            $shared=$action==='komentar'&&!empty($c['pristup']['spolecne'])&&$branch===0;
            if(!$manager&&!$shared)uk_tym_vlastni_prideleni($a,$c,$branch,$action!=='komentar');
            if($branch&&!isset($c['pristup']['vetve'][$branch])&&!$manager)throw new DomainException('Nepřístupná komunikace.');
            if(!$branch&&!$manager&&!$shared)throw new DomainException('Vyberte vlastní řešení.');
            if($action==='postup'){
                if ($t['stav'] === 'hotovo') throw new DomainException('Před změnou postupu vraťte práci k dopracování.');
                if (!$manager) {
                    $assigned = uk_tym_vlastni_prideleni($a, $c, $branch);
                    if ($assigned['stav'] !== 'resi') throw new DomainException('Tato práce již byla odevzdána.');
                }
                if(!$manager)uk_tym_vyzaduj_pravo($a,$t['typ']==='projekt'?'resi_projekty':'resi_ukoly');
                $raw=trim((string)($d['procenta']??''));$pct=(int)$t['procenta'];
                if($t['typ']==='projekt'&&count($c['ukoly'])>1&&!$manager&&$raw!=='')throw new DomainException('Postup rozděleného projektu se počítá z úkolů.');
                if($raw!==''){
                    $pct=uk_tym_procenta($raw,(int)($t['procenta_rucne']??$t['procenta']),$manager);
                    uk_sql($db,'UPDATE uk_zadani SET procenta=?,procenta_rucne=? WHERE id=?',[$pct,$t['typ']==='projekt'&&$manager?$pct:null,$id]);
                }
                uk_sql($db,'UPDATE uk_zadani SET posledni_prace=NOW() WHERE id=?',[$id]);
                uk_tym_historie($db,$id,$a,$manager&&$raw!==''?'korekce':'prace',$text,['predtim'=>(int)($t['procenta_rucne']??$t['procenta']),'procenta'=>$pct],$branch?:null);
            }else uk_tym_historie($db,$id,$a,'komentar',$text,[],$branch?:null);
        }
        uk_tym_oznamit_zmenu($db,$a,$c,$action,$branch?:null);
    });
}

/** Resitel smi pouze zvysovat; zadavatel muze opravovat obema smery a vzdy s vysvetlenim v historii. */
function uk_tym_procenta(string $raw,int $current,bool $manager): int
{
    if(!preg_match('/^(?:100|[1-9]?[0-9])$/D',$raw))throw new DomainException('Procenta musí být celé číslo od 0 do 100.');
    $pct=(int)$raw;if(!$manager&&$pct<=$current)throw new DomainException('Nové procento musí být vyšší než dosavadní. Pro zápis beze změny nechte pole prázdné.');
    return $pct;
}
