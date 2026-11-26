<?php
// Prepocet MT reportu zadanych v IS; webove spusteni patri pouze roli 1, vychozi vypocet jen cte a oddeluje prubeh od vysledku.
declare(strict_types=1);
require_once __DIR__.'/make_time.php';
require_once __DIR__.'/nastaveni_prava.php';

/** Tlacitko i API pouzivaji stejnou kontrolu aktualnich roli, nikoli ID uzivatele nebo pouhy nazev role. */
function cb_mt_prepocet_ma_pravo(): bool
{
    if(!cb_provoz_nastaveni_ma_pravo()){return false;}
    $roles=$_SESSION['cb_user']['roles']??[];
    if(!is_array($roles)){return false;}
    foreach($roles as $role){if(is_array($role)&&(int)($role['id_role']??0)===1){return true;}}
    return false;
}

/** Stejny prepocet pro tlacitko v IS a prikazovou radku; pri chybe se nepotvrdi zadny zmeneny report. */
function cb_mt_prepocet(mysqli $db,bool $apply=false,?callable $detail=null,?callable $progress=null): array
{
    $db->begin_transaction($apply?0:MYSQLI_TRANS_START_READ_ONLY);
    $stmt=null;
    try{
        // Zamykame jen pri skutecnem zapisu; existujici snapshoty reportu se nevytvareji ani nerusi.
        $reports=$db->query("SELECT r.id_reportu,r.id_pob,r.datum_reportu,ri.id_reportu restia_id,ri.make_time_prumer_sec
            FROM reporty_is r LEFT JOIN reporty_is_restia ri ON ri.id_reportu=r.id_reportu
            WHERE r.platny=1 AND r.zdroj=2 AND r.id_pob<>7 ORDER BY r.datum_reportu,r.id_pob".($apply?' FOR UPDATE':''))->fetch_all(MYSQLI_ASSOC);
        if($progress!==null){$progress(['hotovo'=>0,'celkem'=>count($reports),'zmeneno'=>0]);}
        // Objednavky nacteme jednou pro skutecny rozsah vsech ulozenych reportu, bez omezeni na rok 2026.
        $days=[];
        if($reports!==[]){
            $from=$reports[0]['datum_reportu'];
            $to=(new DateTimeImmutable($reports[count($reports)-1]['datum_reportu']))->modify('+1 day')->format('Y-m-d');
            $days=cb_mt_dny($db,0,$from,$to);
        }
        $changed=0;$sum=0;$count=0;$processed=0;
        if($apply){$stmt=$db->prepare('UPDATE reporty_is_restia SET make_time_prumer_sec=? WHERE id_reportu=?');}
        foreach($reports as $r){
            if($r['restia_id']===null){throw new RuntimeException('Report '.$r['id_reportu'].' nemá část Restia. Přepočet nebyl potvrzen.');}
            $day=$days[$r['datum_reportu'].':'.$r['id_pob']]??['sum'=>0,'count'=>0,'average'=>null];
            $old=$r['make_time_prumer_sec']===null?null:(int)$r['make_time_prumer_sec'];
            if($old!==$day['average']){
                $changed++;
                if($apply){$id=(int)$r['id_reportu'];$stmt->bind_param('ii',$day['average'],$id);$stmt->execute();}
            }
            $sum+=$day['sum'];$count+=$day['count'];
            if($detail!==null){$detail(['report'=>(int)$r['id_reportu'],'den'=>$r['datum_reportu'],'pobocka'=>(int)$r['id_pob'],'puvodni_sec'=>$old,'novy_sec'=>$day['average'],'objednavek'=>$day['count']]);}
            // Prubeh po 50 reportech neznamena potvrzeni transakce; vysledek se vraci az po commit.
            $processed++;
            if($progress!==null&&($processed%50===0||$processed===count($reports))){$progress(['hotovo'=>$processed,'celkem'=>count($reports),'zmeneno'=>$changed]);}
        }
        if($apply){$db->commit();}else{$db->rollback();}
        return ['rezim'=>$apply?'zapsano':'pouze_cteni','reportu'=>count($reports),'zmena_prumeru'=>$changed,'zahrnute_objednavky'=>$count,'soucet_sec'=>$sum];
    }catch(Throwable $e){$db->rollback();throw $e;}
    finally{if($stmt!==null){$stmt->close();}}
}
