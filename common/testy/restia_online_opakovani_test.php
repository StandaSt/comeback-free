<?php
declare(strict_types=1);
namespace RestiaRetryTest;
/* Izolovane overuje skutecne funkce importu a notifikace: jeden retry HTTP502 po2s, konecne selhani a lidsky push bez DB, site nebo cekani. */
use RuntimeException;
if (PHP_SAPI!=='cli') exit;
const CB_RESTIA_ONLINE_LIMIT=100;

/** Nacte vybrane skutecne funkce bez bootstrapu; namespace oddeli fiktivni transport i sleep od produkce. */
function nacti(string $file,array $names): void
{
    $tokens=token_get_all(file_get_contents($file));
    $loaded=[];
    for($i=0;$i<count($tokens);$i++){
        if(!is_array($tokens[$i])||$tokens[$i][0]!==T_FUNCTION)continue;
        $start=$i;$j=$i+1;while(is_array($tokens[$j])&&$tokens[$j][0]===T_WHITESPACE)$j++;
        if(!is_array($tokens[$j])||!in_array($tokens[$j][1],$names,true))continue;
        $loaded[]=$tokens[$j][1];$code='';$depth=0;$opened=false;
        for($i=$start;$i<count($tokens);$i++){
            $t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;
            if($t==='{'){$depth++;$opened=true;}
            if($t==='}'&&--$depth===0&&$opened)break;
        }
        eval('namespace RestiaRetryTest; use Throwable; use RuntimeException; use LogicException; '.$code);
    }
    if(array_diff($names,$loaded)!==[])throw new RuntimeException('Chybi testovana funkce.');
}
/** Fiktivni spojeni nedovoli skutecnou DB operaci, pouze zaznamena transakcni a notifikacni kroky. */
class mysqli
{
    public function begin_transaction():void {$GLOBALS['events'][]='transaction';}
    public function commit():void {$GLOBALS['events'][]='commit';}
    public function rollback():void {$GLOBALS['events'][]='rollback';}
    public function prepare(string $sql):Statement {return new Statement($sql);}
}
/** Zachyti text admin_info pripravovany skutecnym odesilacem, bez ukladani do databaze. */
class Statement
{
    public int $insert_id=100;
    private array $params=[];
    public function __construct(private string $sql){}
    public function bind_param(string $types,&...$params):void {$this->params=&$params;}
    public function execute():void {if(str_contains($this->sql,'INSERT INTO admin_info ('))$GLOBALS['info']=$this->params;}
    public function close():void {}
}
/** Kazda kontrola pojmenuje konkretni pozadovanou vlastnost. */
function over(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;}
/** Nova situace nema zadne prenesene pokusy ani notifikace. */
function resetuj(array $responses):void
{
    foreach(['calls','waits','errors','notifications','events','push','info'] as $key)$GLOBALS[$key]=[];
    $GLOBALS['responses']=$responses;
}
/** Fiktivni HTTP transport uchova argumenty a odmitne necekany dalsi pokus. */
function cb_restia_get($endpoint,$query,$activePosId,$note):array
{
    $GLOBALS['calls'][]=[$endpoint,$query,$activePosId,$note];$GLOBALS['events'][]='get';
    if($GLOBALS['responses']===[])throw new RuntimeException('Necekany HTTP pokus.');
    return array_shift($GLOBALS['responses']);
}
/** Cekani jen meri pozadovane dve sekundy a poradi, test nepozastavuje proces. */
function sleep(int $seconds):int {$GLOBALS['waits'][]=$seconds;$GLOBALS['events'][]='sleep';return 0;}
/** Technicke zaznamy zustanou v pameti pro kontrolu obou pokusu. */
function cb_restia_online_error_log($branch,$line):void {$GLOBALS['errors'][]=[$branch,$line];}
function cb_restia_online_day_range_utc($date):array {return ['from_z'=>$date.'T07:00:00Z','to_z'=>'2026-12-02T07:00:00Z','from_db'=>$date.' 08:00:00','to_db'=>'2026-12-02 08:00:00'];}
function cb_restia_online_created_from_for_day($db,$branch,$date,$range):array {return $range;}
function cb_restia_online_day_lock_acquire($db,$branch,$date,$timeout):string {$GLOBALS['events'][]='lock';return 'branch-lock';}
function cb_restia_online_day_lock_release($db,$lock):void {$GLOBALS['events'][]='unlock';}
function cb_restia_online_obj_import_begin(...$args):int {$GLOBALS['events'][]='begin';return 1;}
function cb_restia_online_obj_import_finish(...$args):void {$GLOBALS['events'][]='finish';}
function cb_restia_online_existing_order_map(...$args):array {return [];}
function cb_restia_online_try_flush_api(...$args):void {$GLOBALS['events'][]='flush';}
function cb_restia_online_format_date_cs($date):string {return (new \DateTimeImmutable($date))->format('j. n. Y');}
/** Zapis chyby se nahradi zachycenim argumentu; zadna notifikace se skutecne neodesle. */
function db_zapis_log_chyby(...$args):bool {$GLOBALS['notifications'][]=$args;return true;}
function cb_push_system_enabled($key):bool {return true;}
function cb_push_load_devices($user):array {return [];}
function db():mysqli {return new mysqli();}
function cb_notifikace_detail(...$args):string {return '/test-detail';}
function cb_push_admin_dorucit($user,$type,$payload,...$args):bool {$GLOBALS['push'][]=$payload;return true;}

$checks=0;
nacti(__DIR__.'/../../provoz/lib/restia_online.php',['cb_restia_online_get_orders','cb_restia_online_import_day','cb_restia_online_extract_orders']);
nacti(__DIR__.'/../notifikace/notifikace_2fa.php',['cb_push_send_error_admin']);
nacti(__DIR__.'/../notifikace/notifikace_typy.php',['cb_notifikace_obalka']);
$bad=['ok'=>0,'http_status'=>502,'body'=>'<html>Proxy Error</html>','ms'=>174];
$good=['ok'=>1,'http_status'=>200,'body'=>'{"data":[]}', 'total_count'=>0];
$branch=['id_pob'=>3,'nazev'=>'Zličín','active_pos_id'=>'test-pos'];
$conn=new mysqli();
resetuj([$bad,$good]);
$result=cb_restia_online_import_day($conn,[],$branch,'2026-12-01');
over($result['ok']===1,'502 a200 dokonci import');
over(count($GLOBALS['calls'])===2 && $GLOBALS['waits']===[2],'Prave jeden opakovany pokus po2s');
over(array_slice($GLOBALS['calls'][0],0,3)===array_slice($GLOBALS['calls'][1],0,3),'Stejny endpoint, pobocka, stranka, limit i interval');
over($GLOBALS['notifications']===[],'Uspech druheho pokusu neposle notifikaci');
over(str_contains($GLOBALS['errors'][0][1],'Proxy Error') && str_contains($GLOBALS['errors'][1][1],'HTTP=200'),'Log zachova prvni chybu i obnoveni');
over(!str_contains($GLOBALS['errors'][1][1],'{"data"'),'Uspech neloguje obsah objednavek');
over(array_search('sleep',$GLOBALS['events'],true)<array_search('transaction',$GLOBALS['events'],true),'Pauza nezdrzuje otevrenou transakci');
over(end($GLOBALS['events'])==='unlock' && count(array_keys($GLOBALS['events'],'begin',true))===1,'Retry nezaklada druhy import a uvolni puvodni zamek');

resetuj([$bad,$bad]);
try {cb_restia_online_import_day($conn,[],$branch,'2026-12-01');throw new RuntimeException('Import mel selhat.');}
catch(RuntimeException $e){over(str_contains($e->getMessage(),'HTTP=502'),'Druhe selhani zustane chybou importu');}
over(count($GLOBALS['calls'])===2 && $GLOBALS['waits']===[2],'Ani pri dvou502 neni treti pokus');
over(count($GLOBALS['notifications'])===1,'Dve selhani vytvori jen jednu konecnou notifikaci');
$notice=$GLOBALS['notifications'][0];
over(str_contains($notice[6],'pobocka=Zličín') && str_contains($notice[6],'Proxy Error'),'Technicky detail v log_chyby obsahuje pobocku a odpoved');
over($notice[14]==='Restia – Zličín' && $notice[15]==='RESTIA_IMPORT_ERROR_ADMIN','Notifikace oznaci pobocku a svuj typ');
over($notice[16]==='Nepodařilo se načíst objednávky pobočky Zličín za 1. 12. 2026.','Lidska zprava obsahuje pobocku a datum bezHTTP aHTML');
over(end($GLOBALS['events'])==='unlock' && !in_array('transaction',$GLOBALS['events'],true),'Selhani uvolni zamek a nezpracuje chybnou odpoved');
cb_push_send_error_admin($notice[16],$notice[7],$notice[8],1,$notice[14],$notice[15],295);
$payload=$GLOBALS['push'][0];
over($payload['body']===$notice[16] && str_contains($payload['title'],'Zličín'),'Skutecny odesilac ma lidsky text v push i pobocku v titulku');
over(cb_notifikace_obalka($payload)['body']===$notice[16],'Spolecna dorucovaci obalka zachova lidsky souhrn Restia');
over(str_contains($GLOBALS['info'][2],$notice[16]) && !str_contains($GLOBALS['info'][2],'Místo v kódu'),'Ani modal Restia neukazuje soubor a radek');
over(!str_contains(json_encode($payload),'502') && !str_contains($GLOBALS['info'][2],'Proxy Error'),'HTTP a proxy detail neuniknou do notifikace');

foreach([200,401,403,500,503,504] as $status){
    resetuj([$status===200?$good:['ok'=>0,'http_status'=>$status,'body'=>'chyba']]);
    try {cb_restia_online_import_day($conn,[],$branch,'2026-12-01');} catch(RuntimeException $e){}
    over(count($GLOBALS['calls'])===1 && $GLOBALS['waits']===[],'Jiny stav nez502 se neopakuje:'.$status);
}
resetuj([$bad,['ok'=>0,'http_status'=>503,'body'=>'nedostupne']]);
try {cb_restia_online_import_day($conn,[],$branch,'2026-12-01');}catch(RuntimeException $e){}
over(count($GLOBALS['notifications'])===1 && count($GLOBALS['calls'])===2,'I jiny neuspech druheho pokusu vede k jedinemu upozorneni');

resetuj([$bad,$good]);
$query=['page'=>7,'limit'=>100,'createdFrom'=>'2026-12-01T10:00:00Z','createdTo'=>'2026-12-02T07:00:00Z','activePosId'=>'test-pos'];
cb_restia_online_get_orders($query,'test-pos',3,'2026-12-01');
over($GLOBALS['calls'][0][1]['page']===7 && $GLOBALS['calls'][1][1]===$query,'Opakovani pozdejsi stranky zachova stranku i vsechny parametry');
// Ostatni technicke chyby zachovaji dosavadni detail a prazdne telo push.
resetuj([]);
cb_push_send_error_admin('technicky detail','soubor.php',7,1,'Chyba IS','SYSTEM_ERROR_ADMIN',296);
over($GLOBALS['push'][0]['body']==='' && str_contains($GLOBALS['info'][2],'soubor.php:7'),'Ostatni typy notifikaci zustavaji beze zmeny');
echo 'OK: '.$checks." kontrol\n";
