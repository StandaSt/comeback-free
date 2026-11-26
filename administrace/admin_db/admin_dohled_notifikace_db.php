<?php
declare(strict_types=1);
/* Čtecí výpis pokusů o Web Push, obnov odběru a neodeslaných požadavků. */

/** Stránkujeme jednotlivé pokusy v DB. Historii zapsanou novou službou ukazujeme pouze jednou. */
function cb_dohled_notifikace_nacist(mysqli $db, array $f): array
{
    $tables = cb_dohled_tabulky($db);
    $needed = ['cb_notifikace','cb_notifikace_doruceni','cb_notifikace_pokus','push_audit','zarizeni_historie'];
    $missing = array_values(array_diff($needed, $tables));
    $unified = !array_intersect(array_slice($needed,0,3), $missing);
    $sources = [];
    if ($unified) {
        $sources[] = "SELECT p.id,p.kdy cas,n.zdroj,n.druh,d.aplikace,d.prijemce,d.typ_prijemce,d.zarizeni,p.odber,
            p.poradi,p.stav,p.http,p.duvod,d.id doruceni,n.id oznameni,d.stav stav_doruceni,
            d.dalsi_pokus,n.id_zdroje,n.vyprsi,'spolecna' evidence
            FROM cb_notifikace_pokus p JOIN cb_notifikace_doruceni d ON d.id=p.doruceni
            JOIN cb_notifikace n ON n.id=d.notifikace";
    }
    if (in_array('push_audit',$tables,true)) {
        // Starší IS zapisoval stejný pokus do push_audit i historie zařízení. push_audit navíc zachovává jeho druh.
        $sources[] = "SELECT p.id,p.vytvoreno,'is',CONVERT(p.typ USING utf8mb4) COLLATE utf8mb4_unicode_ci,'is',
            p.id_user,1,p.id_zarizeni,NULL,NULL,IF(p.stav='ok','prijato','starsi_selhani'),p.http_status,
            CONVERT(COALESCE(p.chyba,'') USING utf8mb4) COLLATE utf8mb4_unicode_ci,NULL,NULL,'',NULL,NULL,NULL,'push_audit' FROM push_audit p";
    }
    if (in_array('zarizeni_historie',$tables,true)) {
        $legacyIs = in_array('push_audit',$tables,true) ? "AND h.aplikace<>'is'" : '';
        $historyMatch = $unified ? 'AND NOT EXISTS (SELECT 1 FROM cb_notifikace_pokus p WHERE p.historie=h.id)' : '';
        $sources[] = "SELECT h.id,h.kdy,CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,'push',
            CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,h.id_user,h.user_typ,h.id_zarizeni,h.id_vazba,
            NULL,IF(h.udalost='push_prijat','prijato','starsi_selhani'),
            CASE WHEN h.duvod REGEXP '^HTTP [0-9]{3};' THEN CAST(SUBSTRING(h.duvod,6,3) AS UNSIGNED) ELSE NULL END,
            CONVERT(h.duvod USING utf8mb4) COLLATE utf8mb4_unicode_ci,NULL,NULL,'',NULL,NULL,NULL,'historie'
            FROM zarizeni_historie h WHERE h.udalost IN ('push_prijat','push_selhal') $legacyIs $historyMatch";
        // Dosavadní obnovu zobrazíme jako krok, ne jako další síťový pokus.
        $sources[] = "SELECT h.id,h.kdy,CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,'obnova_odberu',
            CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,h.id_user,h.user_typ,h.id_zarizeni,h.id_vazba,
            NULL,'obnoven',NULL,CONVERT(h.duvod USING utf8mb4) COLLATE utf8mb4_unicode_ci,NULL,NULL,'',NULL,NULL,NULL,'historie'
            FROM zarizeni_historie h WHERE h.udalost='push_odber_vytvoren' AND h.puvodni_stav='aktivni'";
        // Klientský průběh je samostatná obnova. Serverová měření lze dohledat pod stejným ID série.
        $sources[] = "SELECT h.id,h.kdy,CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,'obnova_odberu',
            CONVERT(h.aplikace USING utf8mb4) COLLATE utf8mb4_unicode_ci,h.id_user,h.user_typ,h.id_zarizeni,NULL,
            CAST(h.puvodni_stav AS UNSIGNED),IF(h.novy_stav='obnoven','obnoven','selhala_obnova'),NULL,
            CONVERT(h.duvod USING utf8mb4) COLLATE utf8mb4_unicode_ci,NULL,NULL,'',NULL,NULL,NULL,'historie'
            FROM zarizeni_historie h WHERE h.udalost='push_obnova_prubeh'";
        // E-mailová náhrada Co-Týmu je samostatný pokus přes SMTP. Ostatní pošta má vlastní kategorii.
        $sources[] = "SELECT h.id,h.kdy,'co_tym','emailova_nahrada','co_tym',h.id_user,h.user_typ,NULL,NULL,NULL,
            IF(h.udalost='email_smtp_prijat','prijato_smtp','selhalo_smtp'),NULL,
            CONVERT(h.duvod USING utf8mb4) COLLATE utf8mb4_unicode_ci,NULL,NULL,'',NULL,h.id_vazba,NULL,'smtp'
            FROM zarizeni_historie h WHERE h.aplikace='co_tym'
            AND h.udalost IN ('email_smtp_prijat','email_selhal') AND h.duvod LIKE '%; účel: Co-Tým — upozornění%'";
    }
    $people = cb_dohled_osoby($db,$f['q'],$tables);
    if (count($people)>100) throw new InvalidArgumentException('Upřesněte hledané jméno nebo e-mail.');
    $perPage = $f['pocet'];
    $result = ['rows'=>[],'total'=>0,'pages'=>1,'page'=>1,'offset'=>0,'more'=>false,
        'people'=>$people,'missing'=>$missing,'selected'=>null,'technical'=>[],'pokusy'=>[]];
    if (!$sources) return $result;
    $end = (new DateTimeImmutable($f['do'],new DateTimeZone('Europe/Prague')))->modify('+1 day')->format('Y-m-d');
    $where = ['cas>=?','cas<?'];
    $args = [$f['od'].' 00:00:00',$end.' 00:00:00'];
    if ($f['osoba']>0) {
        $where[] = 'typ_prijemce=1 AND prijemce=?';
        $args[] = $f['osoba'];
    } elseif ($f['q']!=='') {
        $ids = implode(',', array_map('intval',array_column($people,'id_user'))) ?: '0';
        $external = in_array('uk_externista',$tables,true)
            ? ' OR (typ_prijemce=2 AND EXISTS (SELECT 1 FROM uk_externista ext WHERE ext.id=prijemce AND ext.email=?))' : '';
        $where[] = "((typ_prijemce=1 AND prijemce IN ($ids)) OR (typ_prijemce=2 AND CAST(prijemce AS CHAR)=?)$external)";
        $args[] = $f['q'];
        if ($external!=='') $args[] = $f['q'];
    }
    if ($f['modul']!=='') {
        $where[] = '(zdroj=? OR aplikace=?)';
        array_push($args,$f['modul'],$f['modul']);
    }
    if (($f['druh'] ?? '')!=='') {
        $where[] = 'druh=?';
        $args[] = $f['druh'];
    }
    $condition = match ($f['stav']) {
        'ok' => "stav IN ('prijato','prijato_smtp')",
        'chyba' => "stav IN ('selhalo','neodeslano','starsi_selhani','nezjisteno','selhalo_smtp','selhala_obnova')",
        'ceka' => "stav_doruceni IN ('ceka','ceka_na_odber')",
        'info' => "stav IN ('preskoceno','vyprselo','obnoven')",
        default => '1=1',
    };
    $where[] = $condition;
    $cte = 'WITH pokusy(id,cas,zdroj,druh,aplikace,prijemce,typ_prijemce,zarizeni,odber,poradi,stav,http,duvod,
        doruceni,oznameni,stav_doruceni,dalsi_pokus,id_zdroje,vyprsi,evidence) AS ('.implode(' UNION ALL ',$sources).') ';
    $sql = ' FROM pokusy n WHERE '.implode(' AND ',$where);
    $total = (int)(cb_dohled_dotaz($db,$cte.'SELECT COUNT(*) n'.$sql,$args)[0]['n'] ?? 0);
    $pages = max(1,(int)ceil($total/$perPage));
    $page = min($pages,$f['strana']);
    $offset = ($page-1)*$perPage;
    $rows = cb_dohled_dotaz($db,$cte.'SELECT n.*'.$sql." ORDER BY cas DESC,id DESC,evidence LIMIT $perPage OFFSET $offset",$args);
    $ids = [];
    $externalIds = [];
    $deliveries = [];
    foreach ($rows as $row) {
        if ((int)$row['typ_prijemce']===1) $ids[] = (int)$row['prijemce'];
        if ((int)$row['typ_prijemce']===2) $externalIds[] = (int)$row['prijemce'];
        if ($row['doruceni']) $deliveries[] = (int)$row['doruceni'];
    }
    $names = [];
    if ($ids) foreach (cb_dohled_dotaz($db,'SELECT u.id_user,'.cb_osoba_jmeno_sql('u.id_user').' jmeno FROM user u WHERE u.id_user IN ('.implode(',',array_unique($ids)).')') as $name) {
        $names[(int)$name['id_user']] = $name['jmeno'];
    }
    $externalNames = [];
    if ($externalIds && in_array('uk_externista',$tables,true)) {
        $query = 'SELECT id,jmeno FROM uk_externista WHERE id IN ('.implode(',',array_unique($externalIds)).')';
        $externalNames = array_column(cb_dohled_dotaz($db,$query),'jmeno','id');
    }
    foreach ($rows as &$row) {
        $row['jmeno'] = ((int)$row['typ_prijemce']===1 ? $names : $externalNames)[(int)$row['prijemce']] ?? '';
        $row['duvod'] = cb_dohled_text((string)$row['duvod']);
    }
    unset($row);
    $attempts = [];
    if ($deliveries) foreach (cb_dohled_dotaz($db,'SELECT doruceni,poradi,kdy,stav,http,odber,duvod FROM cb_notifikace_pokus WHERE doruceni IN ('
        .implode(',',array_unique($deliveries)).') ORDER BY doruceni,poradi') as $attempt) {
        $attempts[(int)$attempt['doruceni']][] = $attempt;
    }
    return array_replace($result, ['rows'=>$rows,'total'=>$total,'pages'=>$pages,'page'=>$page,
        'offset'=>$offset,'more'=>$total>$offset+$perPage,'pokusy'=>$attempts]);
}
