<?php
/* Regresni scenare skutecneho vypoctu opakovani, casovych prechodu a priority osobnich pripominek. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../uk_lib/uk_udalost_opakovani.php';
$s=file_get_contents(__DIR__.'/../uk_lib/uk_udalost_pripominky.php');$s=preg_replace('~require_once[^;]+;~','',$s);eval(preg_replace('~^<\?php~','',$s));
$tz=new DateTimeZone('Europe/Prague');$n=0;
function check(bool $ok,string $message): void{global $n;$n++;if(!$ok)throw new RuntimeException('SELHALO '.$message);echo 'OK '.$message."\n";}
function period(array $event,string $from,string $to,array $exceptions=[]): array{global $tz;return uk_udalost_vyskyty($event,new DateTimeImmutable($from,$tz),new DateTimeImmutable($to,$tz),$exceptions);}
$e=['id'=>1,'nazev'=>'Porada','popis'=>'','soukrome'=>0,'zacatek'=>'2026-01-31 10:00:00','konec'=>'2026-01-31 11:00:00','prijemci'=>[2,3],'opakovani'=>json_encode(['typ'=>'mesicne','interval'=>1,'do'=>null,'dny'=>[]])];
$rows=period($e,'2026-02-01','2026-04-01');check(array_column($rows,'zacatek')===['2026-03-31 10:00:00'],'Mesic bez 31. dne se preskoci, nikoli presune');
$e['zacatek']='2024-02-29 10:00:00';$e['konec']='2024-02-29 11:00:00';$e['opakovani']=json_encode(['typ'=>'rocne','interval'=>1,'do'=>null,'dny'=>[]]);
check(period($e,'2027-01-01','2028-01-01')===[],'Neprestupny rok nevytvori 29. unor');check(count(period($e,'2028-01-01','2029-01-01'))===1,'Prestupny rok zachova 29. unor');
$e['zacatek']='2026-03-27 10:00:00';$e['konec']='2026-03-27 11:00:00';$e['opakovani']=json_encode(['typ'=>'denne','interval'=>1,'do'=>null,'dny'=>[]]);
$rows=period($e,'2026-03-28','2026-03-31');check(array_column($rows,'zacatek')===['2026-03-28 10:00:00','2026-03-29 10:00:00','2026-03-30 10:00:00'],'Letni cas zachova mistni hodinu');
$e['zacatek']='2026-03-27 02:30:00';$e['konec']='2026-03-27 03:30:00';
check(count(period($e,'2026-03-28','2026-03-31'))===2,'Neexistujici jarni cas se neznormalizuje');
$e['zacatek']='2026-10-23 10:00:00';$e['konec']='2026-10-23 11:00:00';
check(array_column(period($e,'2026-10-24','2026-10-27'),'zacatek')===['2026-10-24 10:00:00','2026-10-25 10:00:00','2026-10-26 10:00:00'],'Zimni cas zachova mistni hodinu bez duplicity');
$e['zacatek']='2026-11-02 10:00:00';$e['konec']='2026-11-02 11:00:00';$e['opakovani']=json_encode(['typ'=>'tydne','interval'=>2,'do'=>'2026-11-18','dny'=>[1,3]]);
check(array_column(period($e,'2026-11-01','2026-12-01'),'zacatek')===['2026-11-02 10:00:00','2026-11-04 10:00:00','2026-11-16 10:00:00','2026-11-18 10:00:00'],'Tydenni interval, vybrane dny a vcetne koncoveho dne');
$e['opakovani']=json_encode(['typ'=>'denne','interval'=>1,'do'=>null,'dny'=>[]]);
$ex=['2026-11-03 10:00:00'=>['zruseno'=>1,'data'=>[]],'2026-11-04 10:00:00'=>['zruseno'=>0,'data'=>['zacatek'=>'2026-12-01 10:00:00','konec'=>'2026-12-01 11:00:00']]];
check(period($e,'2026-11-03','2026-11-05',$ex)===[],'Zruseny a presunuty vyskyt zmizi z puvodniho obdobi');
$rows=period($e,'2026-12-01','2026-12-02',$ex);check(count($rows)===2&&in_array('2026-11-04 10:00:00',array_column($rows,'vyskyt'),true),'Presun do jineho mesice zachova puvodni identitu');
$e['opakovani']=null;$e['zacatek']='2026-11-02 00:00:00';$e['konec']='2026-11-03 00:00:00';
check(period($e,'2026-11-03','2026-11-04')===[],'Celodenni konec o pulnoci nezasahne dalsi den');
$e['vyskyt']=$e['zacatek'];$hash=uk_udalost_otisk($e);$e['prijemci']=[3,2];check(uk_udalost_otisk($e)===$hash,'Poradi ucastniku nezneplatni potvrzeni');$e['nazev']='Nova porada';check(uk_udalost_otisk($e)!==$hash,'Zmena obsahu vyzaduje nove potvrzeni');
$e['predstih_minut']=15;
check(uk_udalost_predstih_pro($e,['pripominky'=>0,'pripominka_hodin'=>24],null)===null,'Organizator neobejde vypnute osobni pripominky');
check(uk_udalost_predstih_pro($e,null,null)===15,'Volba udalosti se pouzije bez osobni vyjimky');
check(uk_udalost_predstih_pro($e,['pripominky'=>1,'pripominka_hodin'=>2],['predstih_minut'=>null])===120,'Vlastni bezne nastaveni ma prednost pred organizatorem');
check(uk_udalost_predstih_pro($e,null,['predstih_minut'=>-1])===null,'Vlastni vypnuti udalosti');
check(uk_udalost_predstih_pro($e,null,['predstih_minut'=>0])===0,'Upozorneni v okamziku zacatku neni vypnuti');
$dst=['zacatek'=>'2026-10-25 03:20:00'];$now=new DateTimeImmutable('2026-10-25T02:50:00+02:00');
check(!uk_udalost_cas_pripominky($dst,30,$now),'Predstih pres podzimni zmenu casu meri skutecne minuty');
try{uk_udalost_pravidlo(['opakovani'=>'tydne','dny'=>[8]],'2026-11-01');check(false,'Neplatny den');}catch(DomainException){check(true,'Neplatny den opakovani se odmitne');}
echo 'Celkem '.$n." kontrol bez DB.\n";
