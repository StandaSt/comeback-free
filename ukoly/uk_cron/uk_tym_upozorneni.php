<?php
/* Co-Tým: samostatný CLI plánovač s kontrolou přístupu a omezeným opakováním doručení. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
require_once __DIR__.'/../uk_lib/uk_tym_upozorneni.php';
require_once __DIR__.'/../uk_lib/uk_tym_doruceni.php';
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_osoby_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_kontexty_nacist.php';
$db=db_connect();if(!uk_tym_schema($db)){echo "Co-Tým čeká na SQL.\n";exit;}
if(in_array('--dry-run',$argv,true)){
    $counts=uk_sql($db,"SELECT COUNT(*) celkem,SUM(stav<>'uzavreno') otevrene FROM uk_zadani")->get_result()->fetch_assoc();
    $counts['fronta']=(int)uk_sql($db,'SELECT COUNT(*) n FROM uk_upozorneni WHERE druh IS NOT NULL AND odeslano IS NULL')->get_result()->fetch_assoc()['n'];echo json_encode($counts,JSON_UNESCAPED_UNICODE)."\n";exit;
}
if(($PROSTREDI??'')!=='SERVER')throw new RuntimeException('Lokálně je povolen pouze --dry-run.');
if(!(int)uk_sql($db,"SELECT GET_LOCK('uk_tym_upozorneni',0) n")->get_result()->fetch_assoc()['n'])exit;
try{
    uk_tym_upozorneni_naplanovat($db);
    $settings=uk_sql($db,'SELECT stagnace_hodin,predstih_hodin,opakovani_hodin FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc();
    // Nová zadání a odevzdání mají přednost před opakovanými upomínkami.
    $jobs=uk_sql($db,"SELECT * FROM uk_upozorneni WHERE druh IS NOT NULL AND odeslano IS NULL AND termin<=NOW() ORDER BY (druh IN ('stagnace','predterminem','poterminu','kontrola')),termin,id LIMIT 100")->get_result()->fetch_all(MYSQLI_ASSOC);
    $refs=[];foreach($jobs as $j)$refs[$j['uzivatel_typ'].':'.$j['uzivatel']]=['typ'=>(int)$j['uzivatel_typ'],'id'=>(int)$j['uzivatel']];
    $people=uk_tym_osoby_nacist($db,array_values($refs));$contexts=uk_tym_kontexty_nacist($db,array_column($jobs,'zadani'));$devices=[];
    // Vlastní aktuální odběr je oddělený od připojení aplikace i registrace IS.
    if($refs){$marks=implode(',',array_fill(0,count($refs),'(?,?)'));$params=[];foreach($refs as $r)array_push($params,$r['typ'],$r['id']);foreach(uk_sql($db,'SELECT z.*,o.id odber_id,o.endpoint,o.klic_public,o.klic_auth FROM uk_zarizeni z JOIN zarizeni_push_odber o ON o.id=(SELECT MAX(p.id) FROM zarizeni_push_odber p WHERE p.aplikace=\'co_tym\' AND p.id_zarizeni=z.id AND p.stav=\'aktivni\') WHERE (z.uzivatel_typ,z.uzivatel) IN ('.$marks.') AND z.zruseno IS NULL',$params)->get_result()->fetch_all(MYSQLI_ASSOC) as $device)$devices[$device['uzivatel_typ'].':'.$device['uzivatel']][]=$device;}
    foreach($jobs as $job){
        try{
            $key=$job['uzivatel_typ'].':'.$job['uzivatel'];$a=$people[$key]??null;
            if(!$a)throw new DomainException('Přístup již neplatí.');
            $raw=$contexts[(int)$job['zadani']]??null;if(!$raw)throw new DomainException('Zadání není dostupné.');
            $c=uk_tym_kontext_overit($a,$raw['zadani'],$raw['ukoly'],$raw['prideleni'],$raw['ucastnici']);
            uk_tym_oznameni_overit($c, $a, $job, $settings, time());
            uk_tym_dorucit($db,$a,$job,$devices[$key]??[]);
            uk_sql($db,'UPDATE uk_upozorneni SET odeslano=NOW(),pokusy=pokusy+1,chyba=NULL WHERE id=?',[(int)$job['id']]);
        }catch(DomainException $e){uk_sql($db,'UPDATE uk_upozorneni SET odeslano=NOW(),chyba=? WHERE id=?',[$e->getMessage(),(int)$job['id']]);}
        catch(Throwable $e){
            // Trvale nedoručitelné zprávy po osmi pokusech uvolní místo dalším událostem.
            if ((int)$job['pokusy'] >= 7) {
                uk_sql($db,"UPDATE uk_upozorneni SET pokusy=pokusy+1,odeslano=NOW(),chyba='Doručení selhalo po osmi pokusech' WHERE id=?",[(int)$job['id']]);
            } else {
                uk_sql($db,"UPDATE uk_upozorneni SET pokusy=pokusy+1,chyba='Doručení čeká na opakování',termin=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE id=?",[(int)$job['id']]);
            }
        }
    }
    uk_sql($db,'DELETE FROM uk_prihlaseni_pokus WHERE vytvoreno<DATE_SUB(NOW(),INTERVAL 1 DAY) LIMIT 1000');
}finally{uk_sql($db,"SELECT RELEASE_LOCK('uk_tym_upozorneni')");}
