<?php
/* Autor meni ci rusi jeden vyskyt, budouci cast nebo celou serii se zamkem a kontrolou verze. */
declare(strict_types=1);
require_once __DIR__.'/uk_udalost.php';

function uk_udalost_upravit(mysqli $db,int $user,array $d,bool $cancel=false): int
{
    if(!uk_muze_kalendar($db,$user)||!uk_kalendar_schema($db))throw new DomainException('Úpravy událostí vyžadují přístup ke kalendáři a import SQL kalendáře.');
    $id=(int)($d['udalost']??0);$scope=(string)($d['rozsah']??'jeden');
    if(!in_array($scope,['jeden','dalsi','vse'],true))throw new DomainException('Neplatný rozsah změny.');
    $new=$cancel?null:uk_udalost_zadani($db,$user,$d);
    $db->begin_transaction();
    try{
        $base=uk_sql($db,'SELECT * FROM uk_udalost WHERE id=? FOR UPDATE',[$id])->get_result()->fetch_assoc();
        if(!$base||(int)$base['autor']!==$user||$base['zruseno'])throw new DomainException('Událost může měnit pouze její autor.');
        if((int)$base['verze']!==(int)($d['verze']??0))throw new DomainException('Událost se mezitím změnila. Obnovte kalendář.');
        $before=uk_udalost_podklady($db,$base);
        $event=uk_udalost_vyskyt($db,$base,(string)($d['vyskyt']??''));
        if(!$event)throw new DomainException('Tento výskyt již neexistuje.');
        if(!$base['opakovani'])$scope='vse';
        $result=$id;
        if($scope==='jeden'){
            // Pravidlo serie se vyjimkou nemeni; vyjimka obsahuje pouze konkretni podobu a ucastniky.
            $payload=$new;unset($payload['opakovani']);
            uk_sql($db,'INSERT INTO uk_udalost_vyjimka(udalost,vyskyt,data,zruseno) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data),zruseno=VALUES(zruseno)',[$id,$event['vyskyt'],json_encode($payload??[],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$cancel?1:0]);
            uk_sql($db,'UPDATE uk_udalost SET verze=verze+1 WHERE id=?',[$id]);
        }elseif($scope==='dalsi'){
            $rule=json_decode($base['opakovani'],true,512,JSON_THROW_ON_ERROR);
            $rule['do']=(new DateTimeImmutable(substr($event['vyskyt'],0,10)))->modify('-1 day')->format('Y-m-d');
            uk_sql($db,'UPDATE uk_udalost SET opakovani=?,zruseno=?,verze=verze+1 WHERE id=?',[json_encode($rule,JSON_THROW_ON_ERROR),$event['vyskyt']===$base['zacatek']?1:0,$id]);
            if(!$cancel){
                $result=uk_udalost_vlozit($db,$user,$new,'split:'.$id.':'.$base['verze']);
                // Rozdeleni serie nesmi zrusit vlastni predstih dosavadnich ucastniku.
                $keep=array_values(array_unique(array_merge([$user],$new['prijemci'])));
                $marks=implode(',',array_fill(0,count($keep),'?'));
                uk_sql($db,'INSERT INTO uk_udalost_preference(udalost,uzivatel,predstih_minut) SELECT ?,uzivatel,predstih_minut FROM uk_udalost_preference WHERE udalost=? AND uzivatel IN ('.$marks.')',array_merge([$result,$id],$keep));
            }
        }elseif($cancel){uk_sql($db,'UPDATE uk_udalost SET zruseno=1,verze=verze+1 WHERE id=?',[$id]);}
        else{
            uk_sql($db,'UPDATE uk_udalost SET nazev=?,popis=?,zacatek=?,konec=?,soukrome=?,opakovani=?,celodenni=?,predstih_minut=?,verze=verze+1 WHERE id=?',[$new['nazev'],$new['popis'],$new['zacatek'],$new['konec'],$new['soukrome'],$new['opakovani'],$new['celodenni'],$new['predstih_minut'],$id]);
            // Predchozi snimek a vyjimky zustavaji v auditu; nove zadani serie zacina bez starych vyjimek.
            uk_sql($db,'DELETE FROM uk_udalost_vyjimka WHERE udalost=?',[$id]);
            uk_sql($db,'DELETE FROM uk_udalost_ucastnik WHERE udalost=?',[$id]);
            foreach($new['prijemci'] as $target)uk_sql($db,'INSERT INTO uk_udalost_ucastnik(udalost,uzivatel) VALUES(?,?)',[$id,$target]);
        }
        $history=['rozsah'=>$scope,'vyskyt'=>$event['vyskyt'],'pred'=>$before,'po'=>$new,'nova_udalost'=>$result];
        uk_sql($db,'INSERT INTO uk_udalost_historie(udalost,akter,akce,obsah) VALUES(?,?,?,?)',[$id,$user,$cancel?'zruseno':'upraveno',json_encode($history,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $affected=$scope==='jeden'?$event['prijemci']:$before['prijemci'];
        if($scope!=='jeden')foreach($before['vyjimky'] as $key=>$exception){
            if($scope==='vse'||$key>=$event['vyskyt'])$affected=array_merge($affected,$exception['data']['prijemci']??[]);
        }
        $targets=array_unique(array_merge($affected,$new['prijemci']??[]));
        // Nazev soukrome vyjimky se nesmi rozeslat ucastnikum jine casti serie.
        $noticeTitle=$scope==='jeden'?$event['nazev']:$base['nazev'];
        uk_notifikace($db,0,$targets,'udalost-zmena:'.$id.':'.$base['verze'],$cancel?'Událost zrušena':'Událost změněna',$noticeTitle);
        $db->commit();return $result;
    }catch(Throwable $e){$db->rollback();throw $e;}
}
