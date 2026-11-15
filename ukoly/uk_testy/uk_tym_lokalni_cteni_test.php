<?php
/* Co-Tym: kontrola skutecnych lokalnich SELECT dotazu a sablon; zapisove SQL je technicky zakazane. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
require_once __DIR__.'/../uk_lib/uk_tym_zobrazeni.php';
require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_nastenka_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_osoby_nacist.php';

/** Kazdy dotaz testu musi byt cteci, i kdyby do sablony pozdeji omylem pribyl zapis. */
final class UkTymCteciDb extends mysqli
{
    public int $cteni=0;
    /** Nepovoli zapisy, exporty ani zamykani zaznamu. */
    private function overit(string $sql): void
    {
        if(!preg_match('/^\s*(SELECT|SHOW|EXPLAIN)\b/i',$sql)||preg_match('/\b(INTO|FOR\s+UPDATE|LOCK\s+IN)\b/i',$sql))throw new RuntimeException('Test odmítl nečtecí SQL.');
        $this->cteni++;
    }
    /** Zachova skutecny parser a vykonavani SELECT na mistnim serveru. */
    public function prepare(string $query): mysqli_stmt|false {$this->overit($query);return parent::prepare($query);}
    /** Cteni prav ze spolecne knihovny prochazi stejnou ochranou. */
    public function query(string $query,int $result_mode=MYSQLI_STORE_RESULT): mysqli_result|bool {$this->overit($query);return parent::query($query,$result_mode);}
}

/** Vykresli produkcni sablonu bez HTTP, JS, odesilani formularu a zmen session prohlizece. */
function uk_tym_test_sablona(mysqli $db,array $actor,string $view): string
{
    ob_start();
    try{require __DIR__.'/../uk_pages/'.$view.'.php';return (string)ob_get_clean();}
    catch(Throwable $e){ob_end_clean();throw $e;}
}

if(($GLOBALS['PROSTREDI']??'')!=='LOCAL')throw new RuntimeException('Test je povolen pouze lokálně.');
$config=$SECRETS['db']['local'];
// Adresa a port jsou pevne lokalni; serverovou konfiguraci test nikdy nepouzije.
$db=new UkTymCteciDb('127.0.0.1',$config['user'],$config['pass'],$config['name'],3308);
$db->set_charset('utf8mb4');
if(!uk_tym_schema($db))throw new RuntimeException('Nejdříve je nutná ruční lokální migrace Co-Týmu.');
$id=isset($argv[1])?filter_var($argv[1],FILTER_VALIDATE_INT):1;
if(!$id||$id<1)throw new RuntimeException('Zadejte platné ID interního účtu.');
$actor=uk_tym_osoba($db,1,$id);if(!$actor)throw new RuntimeException('Zvolený účet nemá přístup do Co-Týmu.');
$checks=0;$failures=[];
foreach(['interni'=>$actor,'externi'=>array_replace($actor,['typ'=>2])] as $type=>$a){
    try{uk_tym_adresar($db,$a);$checks++;}catch(Throwable $e){$failures[]=$type.' adresar: '.$e->getMessage();}
}
foreach(['moje','zadal','projekty','archiv'] as $filter){
    try{uk_tym_nastenka($db,$actor,$filter,1,'test');$checks++;}catch(Throwable $e){$failures[]=$filter.': '.$e->getMessage();}
}
foreach(['uk_tym_nastenka','uk_tym_nove','uk_tym_lide','uk_tym_prihlaseni'] as $view){
    try{
        $_GET=[];$_SESSION=[];$a=$actor;
        // Jen pametovy kontext vykresleni; prava uctu v DB ani v prohlizeci se nemeni.
        $a['prava']['zaklada_ukoly']=true;$a['prava']['zve_lidi']=true;
        if(uk_tym_test_sablona($db,$a,$view)==='')throw new RuntimeException('Prázdný výstup.');$checks++;
    }catch(Throwable $e){$failures[]=$view.': '.$e->getMessage();}
}
try{uk_tym_osoby_nacist($db,[['typ'=>1,'id'=>$id],['typ'=>2,'id'=>2147483647]]);$checks++;}catch(Throwable $e){$failures[]='davka identit: '.$e->getMessage();}
echo 'Lokální čtení: '.$checks.' kontrol OK; '.count($failures).' chyb; '.$db->cteni." čtecích SQL. Žádné zápisy.\n";
foreach($failures as $failure)echo 'CHYBA '.$failure."\n";
exit($failures?1:0);
