<?php
declare(strict_types=1);
/* Čte podklady pro seskupené uživatelské akce pod právem 108; technické kroky patří do detailu, nikdy nečte tajemství účtů. */
require_once __DIR__.'/../admin_lib/admin_dohled.php';
require_once __DIR__.'/../admin_lib/admin_dohled_skupiny.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/admin_prihlaseni_dohled_db.php';

/** Všechny hodnoty vyhledávání jsou vázané, názvy tabulek pocházejí pouze z pevného seznamu. */
function cb_dohled_dotaz(mysqli $db, string $sql, array $params=[]): array
{
    if (!cb_dohled_povolen()) throw new RuntimeException('Nemáte právo zobrazit dohled událostí (108).');
    $stmt=$db->prepare($sql);
    try {
        if ($params) $stmt->bind_param(str_repeat('s',count($params)),...$params);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}

/** Přehled přizná chybějící zdroj; chybějící tabulka se nesmí vydávat za nulový počet událostí. */
function cb_dohled_tabulky(mysqli $db): array
{
    return array_column(cb_dohled_dotaz($db,'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()'),'TABLE_NAME');
}

/** Pevné adaptéry sjednocují autora a dotčený účet; příjemce zprávy není autorem systémového odeslání. */
function cb_dohled_zdroje(array $tables, string $utcTime): array
{
    $defs=[];
    $defs['zarizeni_historie']="SELECT CONCAT('zarizeni:',h.id) id,h.kdy cas,
        CASE WHEN h.puvodce_typ=1 THEN h.id_puvodce ELSE NULL END autor,
        CASE WHEN h.user_typ=1 THEN h.id_user ELSE NULL END osoba,
        CASE WHEN h.udalost LIKE 'email_%' THEN 'email' WHEN h.udalost LIKE 'push_%' THEN 'notifikace'
            WHEN h.udalost LIKE 'prihlaseni_%' OR h.udalost LIKE 'pin_%' THEN 'prihlaseni' ELSE 'zarizeni' END typ,
        h.aplikace modul,h.udalost udalost,
        CASE WHEN h.udalost REGEXP 'selhal|odmitnut|zamitnut' THEN 'chyba'
            WHEN h.udalost IN ('email_smtp_prijat','push_prijat','prihlaseni_dokonceno','email_odkaz_overen') THEN 'ok' ELSE 'info' END stav,
        CASE WHEN h.duvod LIKE 'Příjemce: %' THEN SUBSTRING_INDEX(SUBSTRING(h.duvod,CHAR_LENGTH('Příjemce: ')+1),';',1) ELSE '' END prijemce,
        CONCAT(h.duvod,CASE WHEN h.user_typ=2 THEN CONCAT('; externí účet ',h.id_user) ELSE '' END,
            CASE WHEN h.id_zarizeni IS NOT NULL THEN CONCAT('; zařízení ',h.id_zarizeni) ELSE '' END,
            CASE WHEN h.id_vazba IS NOT NULL THEN CONCAT('; vazba ',h.id_vazba) ELSE '' END) detail
        FROM zarizeni_historie h";
    $defs['user_login']="SELECT CONCAT('login:',l.id_login),l.kdy,l.id_user,l.id_user,'prihlaseni','is',
        CASE WHEN l.akce=1 THEN 'Přihlášení' ELSE 'Odhlášení / změna stavu přihlášení' END,'info','',CONCAT('Přihlášení č. ',l.id_login,'; kód důvodu ',l.duvod) FROM user_login l";
    $defs['user_bad_login']="SELECT CONCAT('bad:',b.id_bad_login),b.kdy,NULL,(SELECT u.id_user FROM user u WHERE u.email=b.email LIMIT 1),
        'prihlaseni','is','Neúspěšný pokus o přihlášení','chyba',b.email,'Původce není ověřen; zadaný e-mail neurčuje autora pokusu.' FROM user_bad_login b";
    $defs['user_akce_new']="SELECT CONCAT('akce:',a.id_user_akce),a.cas,a.id_user,
        CASE WHEN a.objekt='user' THEN a.id_objektu ELSE NULL END,
        CASE WHEN a.id_user_akce_typ=21 THEN 'email' ELSE 'akce' END,COALESCE(m.modul,'is'),
        COALESCE(t.nazev,CONCAT('Akce ',a.id_user_akce_typ)),CASE WHEN a.vysledek=0 THEN 'chyba' ELSE 'info' END,'',
        CONCAT(COALESCE(a.objekt,''),CASE WHEN a.id_objektu IS NULL THEN '' ELSE CONCAT(' č. ',a.id_objektu) END,
            CASE WHEN COALESCE(a.pole,'')='' THEN '' ELSE CONCAT('; pole: ',a.pole) END,
            CASE WHEN COALESCE(a.err_msg,'')='' THEN '' ELSE CONCAT('; chyba: ',a.err_msg) END)
        FROM user_akce_new a LEFT JOIN cis_user_akce_new t ON t.id_user_akce_typ=a.id_user_akce_typ LEFT JOIN cis_moduly m ON m.id_modul=a.id_modul";
    $defs['log_chyby']="SELECT CONCAT('chyba:',e.id_log_chyby),e.kdy,e.id_user,e.id_user,'chyby',e.modul,
        CONCAT('Chyba ',e.kod,' · ',e.akce),'chyba','',e.zprava FROM log_chyby e";
    $defs['push_audit']="SELECT CONCAT('push:',p.id),p.vytvoreno,NULL,p.id_user,'notifikace','is',CONCAT('Push · ',p.typ),
        CASE WHEN p.stav='ok' THEN 'ok' ELSE 'chyba' END,'',
        CONCAT('Zařízení ',COALESCE(p.id_zarizeni,0),'; ',p.stav,'; HTTP ',COALESCE(p.http_status,0),'; ',COALESCE(p.chyba,'')) FROM push_audit p";
    $defs['push_login_2fa']="SELECT CONCAT('2fa:',p.id),p.vytvoreno,NULL,p.id_user,'prihlaseni','is','Zahájeno ověření přihlášení',
        CASE WHEN p.stav='ceka' AND p.vyprsi>NOW() THEN 'ceka' ELSE 'info' END,'',
        CONCAT('Pokus č. ',p.id,'; zařízení ',COALESCE(p.id_zarizeni,0),'; platnost do ',p.vyprsi) FROM push_login_2fa p
        UNION ALL SELECT CONCAT('2fa-rozhodnuti:',p.id),p.rozhodnuto,NULL,p.id_user,'prihlaseni','is',
        CASE WHEN p.stav='ok' THEN 'Schváleno ověření přihlášení' ELSE 'Ukončeno / zamítnuto ověření přihlášení' END,
        CASE WHEN p.stav='ok' THEN 'ok' ELSE 'chyba' END,'',CONCAT('Pokus č. ',p.id,'; stav ',p.stav)
        FROM push_login_2fa p WHERE p.rozhodnuto IS NOT NULL
        UNION ALL SELECT CONCAT('2fa-expirace:',p.id),p.vyprsi,NULL,p.id_user,'prihlaseni','is','Uplynula platnost ověření přihlášení','chyba','',
        CONCAT('Pokus č. ',p.id,'; nebylo zaznamenáno rozhodnutí.') FROM push_login_2fa p WHERE p.rozhodnuto IS NULL AND p.vyprsi<=NOW() AND p.stav IN ('ceka','exp')";
    $defs['user_email_zmena']="SELECT CONCAT('email-zadost:',z.id_user_email_zmena),z.vytvoreno,z.id_user_zadal,z.id_user,'profil','is',
        'Žádost o změnu přihlašovacího e-mailu','info',z.novy_email,CONCAT('Původní: ',z.stary_email,'; nová: ',z.novy_email) FROM user_email_zmena z
        UNION ALL SELECT CONCAT('email-potvrzeni:',z.id_user_email_zmena),z.potvrzeno,z.id_user,z.id_user,'profil','is',
        'Potvrzena změna přihlašovacího e-mailu','ok',z.novy_email,CONCAT('Původní: ',z.stary_email,'; nová: ',z.novy_email) FROM user_email_zmena z WHERE z.potvrzeno IS NOT NULL
        UNION ALL SELECT CONCAT('email-zruseni:',z.id_user_email_zmena),z.zruseno,NULL,z.id_user,'profil','is',
        'Zrušen požadavek na změnu e-mailu','info',z.novy_email,'Záznam neurčuje původce zrušení.' FROM user_email_zmena z WHERE z.zruseno IS NOT NULL";
    $defs['user_prvni_vstup_token']="SELECT CONCAT('odkaz:',t.id),t.vytvoreno,NULL,t.id_user,'prvni','is','Vydán odkaz pro první vstup / obnovu hesla','info','',
        CONCAT('Platnost do ',t.platnost_do,'; tato společná evidence nerozlišuje účel odkazu.') FROM user_prvni_vstup_token t
        UNION ALL SELECT CONCAT('odkaz-pouzit:',t.id),t.pouzito,NULL,t.id_user,'prvni','is','Odkaz označen jako použitý','ok','',
        'První vstup nebo obnova hesla; účel nelze určit pouze z této tabulky.' FROM user_prvni_vstup_token t WHERE t.pouzito IS NOT NULL";
    // Nová významová evidence ukládá časy v UTC; ostatní starší zdroje mají čas IS v Praze.
    foreach (['administrace','provoz','hr','smeny','ukoly','helpdesk','co_link','email'] as $module) {
        $table='cinnost_'.$module;
        if (!in_array($table,$tables,true) || !in_array('cis_cinnost_akce',$tables,true)) continue;
        $defs[$table]="SELECT CONCAT('$table:',c.id_cinnost),$utcTime,c.id_user,c.id_person,
            'akce','$module',a.nazev,CASE WHEN c.id_stav=5 THEN 'chyba' ELSE 'info' END,'',
            CONCAT(COALESCE(s.nazev,''),CASE WHEN c.cil_id IS NULL THEN '' ELSE CONCAT('; záznam ',c.cil_id) END)
            FROM $table c JOIN cis_cinnost_akce a ON a.id_akce=c.id_akce LEFT JOIN cis_cinnost_stranka s ON s.id_stranka=c.id_stranka";
    }
    return array_intersect_key($defs,array_flip($tables));
}

/** Hledá účty také podle historických kontaktů; e-mail příjemce se hledá navíc přímo v událostech. */
function cb_dohled_osoby(mysqli $db, string $q, array $tables): array
{
    if ($q==='') return [];
    $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $where=["u.email LIKE ? ESCAPE '!'", "CONCAT_WS(' ',o.jmeno,o.druhe_jmeno,o.prijmeni,o.titul_za) LIKE ? ESCAPE '!'",'CAST(u.id_user AS CHAR)=?'];
    $params=[$like,$like,$q];
    if(in_array('hr_email',$tables,true)) { $where[]="EXISTS(SELECT 1 FROM hr_email e WHERE e.id_person=u.id_user AND e.email LIKE ? ESCAPE '!')"; $params[]=$like; }
    if(in_array('user_email_zmena',$tables,true)) { $where[]="EXISTS(SELECT 1 FROM user_email_zmena z WHERE z.id_user=u.id_user AND (z.stary_email LIKE ? ESCAPE '!' OR z.novy_email LIKE ? ESCAPE '!'))"; array_push($params,$like,$like); }
    return cb_dohled_dotaz($db,'SELECT u.id_user,u.email,'.cb_osoba_jmeno_sql('u.id_user').' jmeno FROM user u LEFT JOIN '.cb_osoby_zdroj_sql().' o ON o.id_person=u.id_user WHERE '.implode(' OR ',$where).' ORDER BY jmeno,u.id_user LIMIT 101',$params);
}

/** Historické adresy umožní dohledat zprávu i tehdy, když odesílač nezaznamenal jednoznačné ID příjemce. */
function cb_dohled_adresy_sql(array $ids, array $tables): string
{
    $list=implode(',',array_map('intval',$ids))?:'0';
    $selects=["SELECT CONVERT(email USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM user WHERE id_user IN ($list)"];
    if(in_array('hr_email',$tables,true))$selects[]="SELECT CONVERT(email USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM hr_email WHERE id_person IN ($list)";
    if(in_array('user_email_zmena',$tables,true))foreach(['stary_email','novy_email'] as $column)$selects[]="SELECT CONVERT($column USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM user_email_zmena WHERE id_user IN ($list)";
    return "CONVERT(v.prijemce USING utf8mb4) COLLATE utf8mb4_unicode_ci IN (".implode(' UNION ',$selects).')';
}

/** Úplné skupiny sestaví před filtrováním a stránkováním; technický krok proto nemůže skončit na jiné stránce než jeho akce. */
function cb_dohled_nacist(mysqli $db, array $f): array
{
    if (!cb_dohled_povolen()) throw new RuntimeException('Nemáte právo zobrazit dohled událostí (108).');
    $tables=cb_dohled_tabulky($db); $defs=cb_dohled_zdroje($tables,cb_dohled_utc_sql($f['od'],$f['do']));
    $people=cb_dohled_osoby($db,$f['q'],$tables);
    if (count($people)>100) throw new InvalidArgumentException('Hledání odpovídá více než 100 účtům. Upřesněte jméno nebo e-mail.');
    $ids=array_map('intval',array_column($people,'id_user'));
    $unions=[]; $params=[];
    $end=(new DateTimeImmutable($f['do'],new DateTimeZone('Europe/Prague')))->modify('+1 day')->format('Y-m-d');
    $fromTime=$f['od'].' 00:00:00';$toTime=$end.' 00:00:00';
    $contextFrom=(new DateTimeImmutable($fromTime))->modify('-3 minutes')->format('Y-m-d H:i:s');
    $contextTo=(new DateTimeImmutable($toTime))->modify('+3 minutes')->format('Y-m-d H:i:s');
    foreach($defs as $table=>$sql) {
        // Sloupce sjednotí odvozená tabulka i u adaptérů s více časovými událostmi.
        $where=['v.cas>=?','v.cas<?']; $args=[$contextFrom,$contextTo];
        if($f['osoba']>0) {$where[]='(v.autor=? OR v.osoba=? OR '.cb_dohled_adresy_sql([$f['osoba']],$tables).')';array_push($args,$f['osoba'],$f['osoba']);}
        elseif($f['q']!=='') {
            $idSql=implode(',',$ids)?:'0';
            $where[]="(v.autor IN ($idSql) OR v.osoba IN ($idSql) OR ".cb_dohled_adresy_sql($ids,$tables)." OR v.prijemce LIKE ? ESCAPE '!')";
            $args[]='%'.strtr($f['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        }
        // MariaDB podporuje seznam názvů sloupců u CTE i pro samostatné adaptéry.
        // Starší logy mají různé kolace; sjednocení výstupu zachová přesné filtrování i funkční UNION.
        $columns=[];
        foreach(['id','cas','autor','osoba','typ','modul','udalost','stav','prijemce','detail'] as $column) {
            $columns[]=in_array($column,['cas','autor','osoba'],true)?'v.'.$column:
                'CONVERT(v.'.$column.' USING utf8mb4) COLLATE utf8mb4_unicode_ci '.$column;
        }
        $unions[]='SELECT '.implode(',',$columns).' FROM (WITH zdroj(id,cas,autor,osoba,typ,modul,udalost,stav,prijemce,detail) AS ('.$sql.') SELECT * FROM zdroj) v WHERE '.implode(' AND ',$where);
        array_push($params,...$args);
    }
    $rows=cb_dohled_dotaz($db,'SELECT d.* FROM ('.implode(' UNION ALL ',$unions).') d ORDER BY d.cas DESC,d.id DESC LIMIT 20001',$params);
    if(count($rows)>20000)throw new InvalidArgumentException('Pro úplné seskupení je v období příliš mnoho záznamů. Zkraťte období nebo vyberte konkrétního uživatele.');
    foreach($rows as &$row) {
        $row['code']=str_starts_with($row['id'],'akce:')&&$row['typ']==='email'?'reset_zadost':$row['udalost'];
        if(str_starts_with($row['id'],'zarizeni:')) $row['udalost']=cb_admin_zarizeni_popis((string)$row['udalost']);
        foreach(['udalost','prijemce','detail'] as $key) $row[$key]=cb_dohled_text((string)($row[$key]??''));
    }
    unset($row);
    $grouped=cb_dohled_seskupit($rows);
    // Kategorie a chyby hledají i uvnitř skupiny, ale v hlavním řádku vždy zůstává vyvolávající akce.
    $groups=array_values(array_filter($grouped['groups'],static function($group)use($f,$fromTime,$toTime){
        if($group['cas']<$fromTime||$group['cas']>=$toTime)return false;
        if($f['typ']!==''&&($f['typ']==='chyby'?!$group['has_error']:!in_array($f['typ'],$group['categories'],true)))return false;
        if($f['stav']!==''&&$group['stav']!==$f['stav'])return false;
        if($f['modul']!==''&&strcasecmp($group['modul'],$f['modul'])!==0)return false;
        return true;
    }));
    // Standardní stránkování počítá hlavní akce; jejich navazující kroky zůstanou vždy pohromadě.
    $total=count($groups);$perPage=$f['pocet']??50;$pages=max(1,(int)ceil($total/$perPage));
    $page=min($f['strana'],$pages);$offset=($page-1)*$perPage;
    $more=$total>$offset+$perPage;$rows=array_slice($groups,$offset,$perPage);
    // Jména potřebují jen hlavní řádky aktuální stránky, nikoli každý technický krok v celém období.
    $nameIds=[];foreach($rows as $row){$nameIds[]=(int)$row['autor'];$nameIds[]=(int)$row['osoba'];}
    $nameIds=array_values(array_unique(array_filter($nameIds)));
    $names=[];
    if($nameIds)foreach(cb_dohled_dotaz($db,'SELECT u.id_user,u.email,'.cb_osoba_jmeno_sql('u.id_user').' jmeno FROM user u WHERE u.id_user IN ('.implode(',',$nameIds).')') as $name)$names[(int)$name['id_user']]=$name;
    foreach($rows as &$row){$row['autor_jmeno']=$names[(int)$row['autor']]['jmeno']??'';$row['osoba_jmeno']=$names[(int)$row['osoba']]['jmeno']??'';$row['ucet_email']=$names[(int)$row['osoba']]['email']??'';}unset($row);
    $technical=array_values(array_filter($grouped['technical'],static fn($r)=>$r['cas']>=$fromTime&&$r['cas']<$toTime
        &&($f['typ']===''||($f['typ']==='chyby'?$r['stav']==='chyba':$r['typ']===$f['typ']))
        &&($f['stav']===''||$f['stav']===$r['stav'])&&($f['modul']===''||strcasecmp($f['modul'],$r['modul'])===0)));
    $missing=array_values(array_diff(['zarizeni_historie','user_login','user_bad_login','user_akce_new','log_chyby','push_audit','push_login_2fa','user_email_zmena','user_prvni_vstup_token'],$tables));
    $selected=$f['osoba']>0?cb_dohled_dotaz($db,'SELECT u.id_user,u.email,'.cb_osoba_jmeno_sql('u.id_user').' jmeno FROM user u WHERE u.id_user=?',[$f['osoba']]):[];
    return ['rows'=>$rows,'more'=>$more,'total'=>$total,'pages'=>$pages,'page'=>$page,'offset'=>$offset,'people'=>$people,'missing'=>$missing,'selected'=>$selected[0]??null,'technical'=>$technical];
}
