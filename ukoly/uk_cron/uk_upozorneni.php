<?php
/* Puvodni CLI upozorneni: po migraci obsluhuje kalendar, pracovni notifikace maji vlastni planovac Co-Tymu. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/system.php';
require_once __DIR__.'/../../common/db/db_connect.php';
require_once __DIR__.'/../../common/notifikace/info_odesilac.php';
require_once __DIR__.'/../uk_lib/uk_pripraveno.php';
require_once __DIR__.'/../uk_lib/uk_eskalace.php';
require_once __DIR__.'/../uk_lib/uk_udalost.php';
require_once __DIR__.'/../uk_lib/uk_udalost_pripominky.php';
$db=db_connect();
require_once __DIR__.'/../uk_lib/uk_tym_schema.php';$tym=uk_tym_schema($db);
// Lokalni spusteni je pouze prehled; nic nezapisuje ani neodesila.
$dry=in_array('--dry-run',$argv,true);
if(!$dry&&($PROSTREDI??'')!=='SERVER')throw new RuntimeException('Lokálně použijte --dry-run.');
if(!uk_pripraveno($db)){echo "Úkoly čekají na SQL.\n";exit;}
if($dry){echo json_encode(['nabidky'=>uk_sql($db,"SELECT COUNT(*) n FROM uk_nabidka WHERE reakce='ceka'")->get_result()->fetch_assoc()['n'],'fronta'=>uk_sql($db,'SELECT COUNT(*) n FROM uk_upozorneni WHERE odeslano IS NULL')->get_result()->fetch_assoc()['n']],JSON_UNESCAPED_UNICODE)."\n";exit;}
if(!(int)uk_sql($db,"SELECT GET_LOCK('uk_upozorneni',0) n")->get_result()->fetch_assoc()['n'])exit;
try{
    if(!$tym){
    $limit=(int)uk_sql($db,'SELECT limit_hodin FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc()['limit_hodin'];
    $rows=uk_sql($db,"SELECT z.* FROM uk_zadani z WHERE z.stav IN ('nabidnuto','namitka') AND z.nabidnuto<=DATE_SUB(NOW(),INTERVAL ? HOUR)",[$limit])->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($rows as $t)uk_notifikace($db,(int)$t['id'],uk_vyssi_level($db,(int)$t['zadavatel']),'neprevzato:'.$t['id'].':'.$t['nabidnuto'],'Dlouho nepřevzaté zadání',$t['nazev']);
    $read=uk_sql($db,"SELECT z.*,n.prijemce,n.precteno FROM uk_nabidka n JOIN uk_zadani z ON z.id=n.zadani WHERE n.reakce='ceka' AND n.precteno<=DATE_SUB(NOW(),INTERVAL 24 HOUR)")->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($read as $t)uk_notifikace($db,(int)$t['id'],uk_vyssi_level($db,(int)$t['prijemce']),'bezreakce:'.$t['id'].':'.$t['prijemce'].':'.$t['precteno'],'Přečtené zadání bez reakce',$t['nazev']);
    $due=uk_sql($db,"SELECT z.*,COALESCE(p.pripominka_hodin,24) hodin FROM uk_zadani z LEFT JOIN uk_preference p ON p.uzivatel=z.odpovedny WHERE z.stav<>'uzavreno' AND z.termin IS NOT NULL AND COALESCE(p.pripominky,1)=1 AND z.termin<=DATE_ADD(NOW(),INTERVAL COALESCE(p.pripominka_hodin,24) HOUR)")->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($due as $t)uk_notifikace($db,(int)$t['id'],[(int)$t['odpovedny']],'termin:'.$t['id'].':'.$t['termin'].':'.$t['odpovedny'],'Blíží se termín úkolu',$t['nazev'].' — '.$t['termin']);
    }
    if(uk_kalendar_schema($db))uk_udalost_pripominky($db,new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')));
    else{
        $events=uk_sql($db,"SELECT e.*,u.uzivatel FROM uk_udalost e JOIN (SELECT udalost,uzivatel FROM uk_udalost_ucastnik UNION SELECT id,autor FROM uk_udalost) u ON u.udalost=e.id LEFT JOIN uk_preference p ON p.uzivatel=u.uzivatel WHERE COALESCE(p.pripominky,1)=1 AND e.konec>=NOW() AND e.zacatek<=DATE_ADD(NOW(),INTERVAL COALESCE(p.pripominka_hodin,24) HOUR)")->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach($events as $event)uk_notifikace($db,0,[(int)$event['uzivatel']],'udalost-termin:'.$event['id'].':'.$event['zacatek'].':'.$event['uzivatel'],'Blíží se událost',$event['nazev'].' — '.$event['zacatek'],(int)$event['id']);
    }
    $jobs=uk_sql($db,'SELECT * FROM uk_upozorneni WHERE odeslano IS NULL AND termin<=NOW()'.($tym?' AND druh IS NULL':'').' ORDER BY id LIMIT 100')->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($jobs as $job){
        try{
            if(!uk_ma_pravo($db,(int)$job['uzivatel'],500)){uk_sql($db,"UPDATE uk_upozorneni SET odeslano=NOW(),chyba='Přístup již neplatí' WHERE id=?",[(int)$job['id']]);continue;}
            if($job['zadani']){$task=uk_ukol_nacist($db,(int)$job['zadani']);if(!$task||!uk_muze_videt($db,(int)$job['uzivatel'],$task)){uk_sql($db,"UPDATE uk_upozorneni SET odeslano=NOW(),chyba='Oprávnění již neplatí' WHERE id=?",[(int)$job['id']]);continue;}}
            if($job['udalost']){$event=uk_udalost_job($db,$job,new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')));if(!$event){uk_sql($db,"UPDATE uk_upozorneni SET odeslano=NOW(),chyba='Událost nebo připomínka již neplatí' WHERE id=?",[(int)$job['id']]);continue;}}
            $url=cb_root_url('index.php?m=ukoly&page='.($job['zadani']?'detail&id='.(int)$job['zadani']:'kalendar'));
            if($job['udalost']&&!empty($event['zacatek']))$url.='&mesic='.substr($event['zacatek'],0,7).'&den='.substr($event['zacatek'],0,10).'#uk-day-'.substr($event['zacatek'],0,10);
            cb_info_odeslat([(int)$job['uzivatel']],'ukoly',$job['nadpis'],$job['obsah'],['ukol'=>$job['zadani']],null,$url,'','uk:'.$job['id'],false);
            uk_sql($db,'UPDATE uk_upozorneni SET odeslano=NOW(),pokusy=pokusy+1,chyba=NULL WHERE id=?',[(int)$job['id']]);
        }catch(Throwable $e){uk_sql($db,"UPDATE uk_upozorneni SET pokusy=pokusy+1,chyba='Doručení selhalo, bude opakováno',termin=DATE_ADD(NOW(),INTERVAL 5 MINUTE) WHERE id=?",[(int)$job['id']]);}
    }
}finally{uk_sql($db,"SELECT RELEASE_LOCK('uk_upozorneni')");}
