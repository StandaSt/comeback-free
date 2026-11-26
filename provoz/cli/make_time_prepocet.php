<?php
// Prikazova radka pro sdileny prepocet vsech platnych reportu zadanych v IS mimo Vyrobu; stejny vypocet pouziva tlacitko, zapis vyzaduje --apply.
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$args=array_slice($argv,1);
if(in_array('--help',$args,true)){echo "php make_time_prepocet.php [--server|--local] [--dry-run|--apply]\nBez --apply pouze čte. Všechny platné reporty zadané v IS (zdroj=2) mimo Výrobu, bez omezení roku.\n";exit;}
if(array_diff($args,['--server','--local','--dry-run','--apply']) ||
    (in_array('--server',$args,true)&&in_array('--local',$args,true)) ||
    (in_array('--dry-run',$args,true)&&in_array('--apply',$args,true))){fwrite(STDERR,"Neplatné parametry. Použijte --help.\n");exit(2);}
require __DIR__.'/../../common/config/secrets.php';
require_once __DIR__.'/../lib/make_time_prepocet.php';
$environment=in_array('--local',$args,true)?'local':'server';
$apply=in_array('--apply',$args,true);
try{
    // Samostatne pripojeni nespousti zadne zapisove handlery ani provozni logovani aplikace.
    $cfg=$SECRETS['db'][$environment];
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli($cfg['host'],$cfg['user'],$cfg['pass'],$cfg['name'],(int)$cfg['port']);
    $db->set_charset('utf8mb4');
    $detail=$apply?null:static function(array $row):void{echo json_encode($row,JSON_UNESCAPED_UNICODE).PHP_EOL;};
    echo json_encode(cb_mt_prepocet($db,$apply,$detail),JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
