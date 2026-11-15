<?php
/* Co-Tym: hromadne jmenovky a firemne omezeny adresar bez dotazu pro kazdy radek. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
require_once __DIR__.'/../uk_lib/uk_tym_osoba.php';
require_once __DIR__.'/uk_tym_prava_nacist.php';

/** Jmena z celeho kontextu nacte nejvyse dvema dotazy; autorum z minulosti zachova oznaceni. */
function uk_tym_jmena(mysqli $db,array $identities): array
{
    $groups=[1=>[],2=>[]];$out=[];
    foreach($identities as $a)if(isset($groups[$a['typ']])){$groups[$a['typ']][$a['id']]=$a['id'];$out[uk_tym_klic($a)]='Účet #'.$a['id'];}
    foreach($groups as $typ=>$ids){
        if(!$ids)continue;$marks=implode(',',array_fill(0,count($ids),'?'));
        $sql=$typ===1?'SELECT p.id_user id,'.cb_osoba_jmeno_sql('p.id_person').' jmeno FROM hr_person p WHERE p.id_user IN ('.$marks.')':'SELECT id,jmeno FROM uk_externista WHERE id IN ('.$marks.')';
        foreach(uk_sql($db,$sql,array_values($ids))->get_result()->fetch_all(MYSQLI_ASSOC) as $r)$out[$typ.':'.$r['id']]=$r['jmeno'];
    }
    return $out;
}

/** Interni lide nabizi jen vlastni firemni strom; externista pouze svou firmu. Prijeti se overi pri zapisu. */
function uk_tym_adresar(mysqli $db,array $actor): array
{
    $firms=[$actor['firma_id']];
    if($actor['typ']===1){
        $rows=uk_sql($db,'SELECT id_firma,id_firma_nadrazena FROM firma WHERE aktivni=1 AND platnost_do IS NULL')->get_result()->fetch_all(MYSQLI_ASSOC);
        do{$old=count($firms);foreach($rows as $r)if(in_array((int)$r['id_firma_nadrazena'],$firms,true)&&!in_array((int)$r['id_firma'],$firms,true))$firms[]=(int)$r['id_firma'];}while($old!==count($firms));
    }
    $marks=implode(',',array_fill(0,count($firms),'?'));
    // HR a externiste mohou mit ruzne vychozi kolace; UNION i ceske razeni proto sjednocujeme vyslovne.
    $people=uk_sql($db,'SELECT 1 typ,p.id_user id,p.id_firma firma_id,CONVERT('.cb_osoba_jmeno_sql('p.id_person').' USING utf8mb4) COLLATE utf8mb4_czech_ci jmeno,0 zaklada_projekty,0 zaklada_ukoly,0 predava_ukoly,0 resi_projekty,0 resi_ukoly,0 zve_lidi FROM hr_person p WHERE p.aktivni=1 AND p.testovaci=0 AND p.id_user IS NOT NULL AND p.id_firma IN ('.$marks.') UNION ALL SELECT 2,id,firma_id,CONVERT(jmeno USING utf8mb4) COLLATE utf8mb4_czech_ci,zaklada_projekty,zaklada_ukoly,predava_ukoly,resi_projekty,resi_ukoly,zve_lidi FROM uk_externista WHERE aktivni=1 AND firma_id IN ('.$marks.') ORDER BY jmeno',[...$firms,...$firms])->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($people as &$p){$p['typ']=(int)$p['typ'];$p['id']=(int)$p['id'];$p['firma_id']=(int)$p['firma_id'];}unset($p);
    $ids=[];foreach($people as $p)if($p['typ']===1)$ids[]=$p['id'];$rights=uk_tym_prava_davka($db,$ids);
    $out=[];foreach($people as $p){
        if($p['typ']===1&&empty($rights[$p['id']][500]))continue;
        $p['prava']=[];foreach(uk_tym_prava() as $name=>$right)$p['prava'][$name]=$p['typ']===1?!empty($rights[$p['id']][$right]):(bool)$p[$name];
        if($p['prava']['zaklada_projekty'])$p['prava']['zaklada_ukoly']=true;$out[]=$p;
    }
    return $out;
}
