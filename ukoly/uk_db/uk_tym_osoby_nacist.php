<?php
/* Co-Tym: davkove identity prijemcu upozorneni bez samostatneho nacitani prav kazde osoby. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_prava_nacist.php';
require_once __DIR__.'/../uk_lib/uk_tym_osoba.php';

/** Nejvyse tri cteci dotazy pro celou davku internich i externich prijemcu. */
function uk_tym_osoby_nacist(mysqli $db,array $refs): array
{
    $ids=[1=>[],2=>[]];foreach($refs as $r)$ids[(int)$r['typ']][(int)$r['id']]=(int)$r['id'];
    $out=[];$rights=uk_tym_prava_davka($db,array_values($ids[1]));
    foreach($ids as $typ=>$group){
        if(!$group)continue;$marks=implode(',',array_fill(0,count($group),'?'));
        $sql=$typ===1?'SELECT p.id_user id,p.id_firma firma_id,u.email FROM hr_person p JOIN user u ON u.id_user=p.id_user WHERE p.aktivni=1 AND p.testovaci=0 AND p.id_user IN ('.$marks.')':'SELECT id,firma_id,email,zaklada_projekty,zaklada_ukoly,predava_ukoly,resi_projekty,resi_ukoly,zve_lidi FROM uk_externista WHERE aktivni=1 AND id IN ('.$marks.')';
        foreach(uk_sql($db,$sql,array_values($group))->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
            $id=(int)$row['id'];if($typ===1&&empty($rights[$id][500]))continue;
            $row['id']=$id;$row['typ']=$typ;$row['firma_id']=(int)$row['firma_id'];$row['prava']=[];
            foreach(uk_tym_prava() as $name=>$right)$row['prava'][$name]=$typ===1?!empty($rights[$id][$right]):(bool)$row[$name];
            if($row['prava']['zaklada_projekty'])$row['prava']['zaklada_ukoly']=true;$out[$typ.':'.$id]=$row;
        }
    }
    return $out;
}
