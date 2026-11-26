<?php
// Spousti MT pouze prihlasene roli 1 a prubezne posila pocty; uspech odesle az po potvrzeni cele transakce.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/config/secrets.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/ochrana_crf.php';
require_once __DIR__.'/../lib/nastaveni_prava.php';
require_once __DIR__.'/../lib/make_time_prepocet.php';
header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');

// Kazdy radek je samostatna zprava, aby klient nemusel cekat na konec celeho HTTP pozadavku.
$send=static function(array $data):void{
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    flush();
};
try{
    if(!empty($_SESSION['login_ok'])&&!cb_session_validate_after_login()){cb_session_forget_auth();}
    if(empty($_SESSION['login_ok'])){throw new RuntimeException('Přihlaste se znovu.',401);}
    if(!cb_mt_prepocet_ma_pravo()){throw new RuntimeException('Přepočet make time smí spouštět pouze role 1.',403);}
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){throw new RuntimeException('Přepočet se spouští tlačítkem.',405);}
    if(!cb_crf_platny()){throw new RuntimeException('Obnovte stránku a spusťte přepočet znovu.',403);}
    // Po overeni pozadavku uz session nepotrebujeme; prubeh neblokuje ostatni pozadavky IS.
    session_write_close();
    ini_set('zlib.output_compression','0');
    while(ob_get_level()>0){if(!ob_end_flush()){break;}}
    $send(['type'=>'start']);
    $result=cb_mt_prepocet(db(),true,null,static function(array $progress)use($send):void{$send(['type'=>'progress']+$progress);});
    $send(['type'=>'done']+$result);
}catch(Throwable $e){
    if(!headers_sent()){http_response_code(in_array($e->getCode(),[401,403,405],true)?$e->getCode():500);}
    $message=$e instanceof mysqli_sql_exception?'Přepočet selhal. Změny nebyly potvrzené.':$e->getMessage();
    $send(['type'=>'error','message'=>$message]);
}
