<?php
declare(strict_types=1);
/* Účel: Čte osm tabulek nové evidence; všechny filtry, součty i detaily sdílejí firemní a modulový rozsah. */
require_once __DIR__.'/../../helpdesk/hl_lib/hl_prava.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../../common/lib/cinnost_napojeni.php';
require_once __DIR__.'/../admin_lib/admin_historie_pristup.php';
require_once __DIR__.'/../../co_link/co_lib/co_pristup_sql.php';

/** Všechny dotazy používají stejné podmínky firmy a viditelnosti; parametry se vážou. */
function cb_admin_cinnost_dotaz(mysqli $db, string $sql, array $values): array
{
    $stmt=$db->prepare($sql);
    try {
        if ($values!==[]) $stmt->bind_param(str_repeat('s',count($values)),...$values);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}

/** Právo historie samo nerozšiřuje přístup k soukromému tiketu ani k jiné firmě. */
function cb_admin_cinnost_zdroj(mysqli $db,string $selected=''): array
{
    $scope=cb_historie_rozsah($db);$user=$scope['user'];
    $firms=implode(',',array_map('intval',$scope['firmy']))?:'0';
    $branches=implode(',',array_map('intval',array_keys($scope['branches'])))?:'0';
    $unions=[];$params=[];$modules=[];
    foreach(cb_cinnost_agendy() as $module=>$id){
        if (!cb_modul_ma_pristup($module)) continue;
        $modules[$module]=$id;
        if ($selected!==''&&$selected!==$module) continue;
        $where=['c.id_firma IN ('.$firms.')'];$join='';$subject='NULL';
        if($module==='helpdesk'){
            $hd=cb_helpdesk_visible_scope($user);$company=cb_helpdesk_current_company_id();
            $join=' LEFT JOIN helpdesk h ON c.id_cil_typ=8 AND h.id_helpdesk=c.cil_id';$subject='h.predmet';
            $where[]='c.id_firma=? AND (c.cil_id IS NULL OR (c.id_cil_typ=8 AND h.id_helpdesk IS NOT NULL AND COALESCE(h.id_firma,1)=? AND '.cb_helpdesk_allowed_area_condition('h').' AND '.$hd['sql'].'))';
            array_push($params,$company,$company,...$hd['params']);
        }elseif($module==='hr'){
            $where[]='(c.id_person IS NULL OR EXISTS(SELECT 1 FROM hr_person hp WHERE hp.id_person=c.id_person AND '.$scope['hr'].'))';
        }elseif(in_array($module,['provoz','smeny'],true)){
            $where[]='(c.id_pob IS NULL OR c.id_pob IN ('.$branches.') OR c.id_user='.(int)$user.')';
            if($module==='smeny')$where[]='(c.id_person IS NULL OR EXISTS(SELECT 1 FROM hr_person hp WHERE hp.id_person=c.id_person AND '.$scope['hr'].') OR c.id_user='.(int)$user.')';
        }elseif($module==='email'){
            require_once __DIR__.'/../../email/core.php';
            $accounts=array_map('intval',array_column(em_ucty($db),'id'));
            $where[]='((c.cil_id IS NULL AND c.id_user='.(int)$user.') OR (c.id_cil_typ=15 AND c.cil_id IN ('.(implode(',',$accounts)?:'0').')))';
        }elseif($module==='co_link'){
            $access=co_pristup_sql($user,'k');
            $where[]='((c.id_cil_typ IN(3,4,5) AND EXISTS(SELECT 1 FROM co_konverzace k WHERE k.id=c.cil_id AND '.$access.'))
                OR (c.id_cil_typ=6 AND EXISTS(SELECT 1 FROM co_zprava z JOIN co_konverzace k ON k.id=z.konverzace WHERE z.id=c.cil_id AND '.$access.'))
                OR (c.id_cil_typ=11 AND EXISTS(SELECT 1 FROM co_priloha f JOIN co_zprava z ON z.id=f.zprava JOIN co_konverzace k ON k.id=z.konverzace WHERE f.id=c.cil_id AND '.$access.'))
                OR ((c.id_cil_typ IS NULL OR c.id_cil_typ=13) AND c.id_user='.(int)$user.'))';
        }
        $unions[]="SELECT c.*,'".$module."' modul,".$id.' id_modul,'.$subject.' predmet FROM '.cb_cinnost_tabulka($module).' c'.$join.' WHERE '.implode(' AND ',$where);
    }
    if($selected!==''&&!isset($modules[$selected]))throw new CbUserVisibleException('K vybrané agendě nemáte přístup.');
    if(!$unions)throw new CbUserVisibleException('Nemáte přístup k žádné agendě historie.');
    return ['from'=>'('.implode(' UNION ALL ',$unions).') c','where'=>'1=1','params'=>$params,'modules'=>$modules];
}

/** Filtry data přepočítají z českého dne do UTC ještě před porovnáním indexovaného času. */
function cb_admin_cinnost_podminky(array $source, array $f): array
{
    $where=[$source['where']]; $params=$source['params'];
    foreach (['od'=>'>=','do'=>'<'] as $key=>$operator) {
        if ($f[$key]==='') continue;
        $date=new DateTimeImmutable($f[$key],new DateTimeZone('Europe/Prague'));
        if ($key==='do') $date=$date->modify('+1 day');
        $where[]='c.cas_udalosti'.$operator.'?';
        $params[]=$date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    foreach (['autor'=>'id_user','akce'=>'id_akce','tiket'=>'cil_id','stav'=>'id_stav'] as $key=>$column) {
        if ($f[$key]>0) { $where[]='c.'.$column.'=?'; $params[]=$f[$key]; }
    }
    return ['sql'=>implode(' AND ',$where),'params'=>$params];
}

/** Počet i seznam vyhodnotí filtry před stránkováním; detail je součástí téhož autorizovaného řádku. */
function cb_admin_cinnost_nacist(mysqli $db, array &$f): array
{
    $source=cb_admin_cinnost_zdroj($db,$f['modul']); $w=cb_admin_cinnost_podminky($source,$f);
    $total=(int)cb_admin_cinnost_dotaz($db,'SELECT COUNT(*) n FROM '.$source['from'].' WHERE '.$w['sql'],$w['params'])[0]['n'];
    $pages=max(1,(int)ceil($total/$f['pocet'])); $f['strana']=min($f['strana'],$pages);
    $offset=($f['strana']-1)*$f['pocet']; $order=$f['smer']==='asc'?'ASC':'DESC';
    $rows=cb_admin_cinnost_dotaz($db,'SELECT c.*,a.nazev akce_nazev,a.sablona,s.nazev stranka_nazev,
        p.nazev pole_nazev,p.pravidla_json pole_pravidla,p.hodnoty_povoleny,st.nazev stav_nazev,m.modul modul_nazev,ct.nazev cil_typ_nazev,
        '.cb_osoba_jmeno_sql('hp.id_person',true).' autor_nazev
        FROM '.$source['from'].' JOIN cis_cinnost_akce a ON a.id_akce=c.id_akce
        JOIN cis_cinnost_stav st ON st.id_stav=c.id_stav
        JOIN cis_moduly m ON m.id_modul=c.id_modul
        LEFT JOIN cis_cinnost_cil_typ ct ON ct.id_cil_typ=c.id_cil_typ
        LEFT JOIN cis_cinnost_stranka s ON s.id_stranka=c.id_stranka
        LEFT JOIN cis_cinnost_pole p ON p.id_pole=c.id_pole
        LEFT JOIN hr_person hp ON hp.id_user=c.id_user
        WHERE '.$w['sql'].' ORDER BY c.cas_udalosti '.$order.',c.id_cinnost '.$order.',c.id_modul '.$order.' LIMIT '.$f['pocet'].' OFFSET '.$offset,$w['params']);
    $authors=cb_admin_cinnost_dotaz($db,'SELECT DISTINCT c.id_user,'.cb_osoba_jmeno_sql('hp.id_person',true).' nazev
        FROM '.$source['from'].' LEFT JOIN hr_person hp ON hp.id_user=c.id_user WHERE '.$source['where'].' ORDER BY nazev,c.id_user',$source['params']);
    $actions=cb_admin_cinnost_dotaz($db,'SELECT DISTINCT a.id_akce,a.nazev FROM '.$source['from'].' JOIN cis_cinnost_akce a ON a.id_akce=c.id_akce
        WHERE '.$source['where'].' ORDER BY a.nazev,a.id_akce',$source['params']);
    $moduleNames=$db->query('SELECT id_modul,modul FROM cis_moduly ORDER BY poradi,id_modul')->fetch_all(MYSQLI_ASSOC);
    $modules=[];foreach($moduleNames as $m)foreach($source['modules'] as $code=>$id)if($id===(int)$m['id_modul'])$modules[]=['kod'=>$code,'nazev'=>$m['modul']];
    return ['rows'=>$rows,'total'=>$total,'pages'=>$pages,'authors'=>$authors,'actions'=>$actions,'modules'=>$modules,'ready'=>cb_cinnost_napojeni_pripraveno(),
        'states'=>$db->query('SELECT id_stav,nazev FROM cis_cinnost_stav ORDER BY id_stav')->fetch_all(MYSQLI_ASSOC)];
}
