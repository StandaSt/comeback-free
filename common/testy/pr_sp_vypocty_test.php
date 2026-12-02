<?php
// Ověřuje spotřebu včetně připravených storen bez tržby, menu, predikci a stárnutí zásob bez DB zápisu.
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require_once __DIR__.'/pr_sp_fixture.php';
require_once __DIR__.'/../../provoz/db/pr_sp_konfigurace.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_pristup.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_spotreba.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_historie.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_predikce.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_predikce_main.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_objednavka.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_receptury.php';
$checks=0;
/** Každá kontrola má čitelný význam; očekávání nejsou kopií SQL výpočtu. */
$check=static function(bool $ok,string $label) use (&$checks):void { if (!$ok) throw new RuntimeException($label); $checks++; };
$throws=static function(callable $fn,string $label) use ($check):void { try {$fn();} catch (Throwable $e) {$check(true,$label);return;} $check(false,$label); };
$config=pr_sp_fixture(); $resources=pr_sp_index($config['suroviny'],'id_surovina');
$date='2026-11-16';
$config['mapovani']=[
 ['typ_zdroje'=>'pos_code','zdroj_kod'=>'Y112','id_vyrobek'=>2,'kategorie_kod'=>'menu_komponenta','zpusob'=>'vyrobek','koeficient'=>1,'platnost_od'=>'2020-01-01','platnost_do'=>null],
 ['typ_zdroje'=>'pos_code','zdroj_kod'=>'M100','id_vyrobek'=>null,'kategorie_kod'=>'menu','zpusob'=>'hlavicka_menu','koeficient'=>1,'platnost_od'=>'2020-01-01','platnost_do'=>null],
 ['typ_zdroje'=>'kategorie_id','zdroj_kod'=>'half40','id_vyrobek'=>3,'kategorie_kod'=>'pizza_40','zpusob'=>'vyrobek','koeficient'=>0.5,'platnost_od'=>'2020-01-01','platnost_do'=>null],
];
$data=['days'=>[$date=>['trzba'=>649,'objednavky'=>1,'polozky'=>649,'sleva'=>0,'poplatky'=>0]],'reports'=>[],
 'items'=>array_map(static fn($r)=>['datum'=>$date,'res_item'=>$r[0],'kategorie_id'=>$r[1],'mnozstvi'=>$r[2],'castka'=>$r[3],'nazev'=>'Test','je_extra'=>0],
 [['M100','',1,349],['Y112','',1,0],['H100','half40',2,300]])];
$out=pr_sp_spotreba($data,$config);
$check($out['days'][$date]['resources'][2]===1.0 && $out['days'][$date]['resources'][3]===1.0,'Hlavička menu nevytvoří druhou pizzu a dvě půlky tvoří jedno těsto.');
$check($out['days'][$date]['resources'][4]===310.0,'Sýr menu a celé pizzy se započítá právě jednou.');
$check($out['days'][$date]['unknown']===0,'Kompletní menu a ceny jsou konzistentní.');
$data['items'][1]['je_extra']=1;
$check(pr_sp_spotreba($data,$config)['days'][$date]['menu_components']===1.0,'Nulová pizza z menu označená jako extra se nepočítá dvakrát.');
$data['items'][1]['mnozstvi']=2;
$check(pr_sp_spotreba($data,$config)['days'][$date]['unknown']>0,'Nesoulad komponent menu označí den za neúplný.');
$config['mapovani'][]=$config['mapovani'][0];
$throws(static fn()=>pr_sp_klasifikace($data['items'][1],$config['mapovani']),'Kolize mapování není náhodně rozhodnuta.');
$config=pr_sp_fixture();
foreach ([[19,629,428,40,22,161424],[28,720,463,59,17,180408],[19,783,570,71,30,207979],[24,695,502,66,36,184604]] as $w) {
    $grams=$w[0]*56+$w[1]*130+$w[2]*180+($w[3]+$w[4])*25;
    $check($grams===$w[5],'Dohodnuté týdenní gramáže sýra mají správné kontrolní součty.');
}
$check(pr_sp_recept($config,6,$date)[4]===0.0 && pr_sp_recept($config,7,$date)[1]===1.0,'Sladké rollsy mají malé těsto a nulový sýr.');
$changed=$config; foreach ($changed['receptury'] as &$r) {if ($r['id_vyrobek']===2) $r['platnost_do']='2026-12-01';} unset($r);
$changed['receptury'][]=['id_vyrobek'=>2,'id_surovina'=>4,'mnozstvi'=>150,'platnost_od'=>'2026-12-02','platnost_do'=>null];
$check(pr_sp_recept($changed,2,'2026-12-01')[4]===130.0 && pr_sp_recept($changed,2,'2026-12-02')[4]===150.0,'Budoucí změna sýra nepřepisuje minulý den.');
$event=pr_sp_termin($config,'2026-12-01');
$check($event['delivery']==='2026-12-03' && $event['until']==='2026-12-07','Pražská úterní objednávka zraje do soboty a plán končí před další zralou dodávkou.');
$bolevec=$config;$bolevec['zavozy']=array_values(array_filter($bolevec['zavozy'],static fn($r)=>$r['den_objednani']!==2));
$check(pr_sp_termin($bolevec,'2026-12-06')['until']==='2026-12-14','Bolevec neděle zahrne přechod do dalšího pondělí.');
$check(pr_sp_termin($config,'2026-12-31')['delivery']==='2027-01-02','Závoz přechází do dalšího roku.');
$throws(static fn()=>pr_sp_termin($config,'2026-12-02'),'Neobjednávací den je odmítnut.');
$lots=pr_sp_zasoby(['sp_zasoby'=>[['resource'=>2,'qty'=>10,'date'=>'2026-11-29','expiry'=>'2026-12-04']]],$resources,'2026-12-01',$event);
$check(pr_sp_vydej($lots,2,7,'2026-12-01',2)===0.0 && $lots[0]['qty']===3.0,'Zralá zásoba se čerpá a zbytek zůstává.');
$check(pr_sp_vydej($lots,2,5,'2026-12-05',2)===5.0,'Prošlé těsto nepokryje budoucí den.');
$lots=[['resource'=>2,'qty'=>10,'arrival'=>'2026-12-03','expiry'=>'2026-12-08']];
$check(pr_sp_vydej($lots,2,5,'2026-12-04',2)===5.0,'D+1 se při preferenci D+2 nepoužije.');
$check(pr_sp_vydej($lots,2,5,'2026-12-04',1)===0.0,'Výslovné povolení D+1 umožní mladší těsto.');
$throws(static fn()=>pr_sp_zasoby(['sp_zasoby'=>[['resource'=>4,'qty'=>7,'date'=>'2026-12-01']]],$resources,'2026-12-01',$event),'Sýr bez použitelnosti není odhadnut jako čerstvý.');
$throws(static fn()=>pr_sp_zasoby(['sp_zasoby'=>[['resource'=>1,'qty'=>1.5,'date'=>'2026-12-01']]],$resources,'2026-12-01',$event),'Polovina kusu těsta není platná skladová zásoba.');
$forecast=['days'=>['2026-12-03'=>['resources'=>[2=>8,4=>7000]],'2026-12-05'=>['resources'=>[2=>9,4=>100]]]];
$plan=pr_sp_objednavka($forecast,$resources,[],$event,0,false,7);
$check($plan['resources'][2]['uncovered']===8.0 && $plan['resources'][2]['packs']===2,'Deficit v den závozu je oddělený, devět středních potřebuje dvě trey.');
$check($plan['resources'][4]['uncovered']===7000.0 && $plan['resources'][4]['packs']===1,'Ani sýr pro večerní závoz nemá pokrýt dřívější den.');
$history=['days'=>[],'reports'=>[],'unknown'=>[]];
for ($i=1;$i<=56;$i++) {$d=(new DateTimeImmutable('2026-12-01'))->modify('-'.$i.' days')->format('Y-m-d');$history['days'][$d]=['products'=>[2=>10],'trzba'=>1000,'unknown'=>0];$history['reports'][$d]=['pocet'=>1,'trzba'=>1000];}
$prediction=pr_sp_predikce($history,$config,'2026-12-01','2026-12-08');
$check(count($prediction['days'])===7 && abs($prediction['days']['2026-12-01']['resources'][2]-10)<0.00001,'Stejná denní poptávka dává shodný týdenní odhad.');
$scaled=pr_sp_predikce($history,$config,'2026-12-01','2026-12-08',14000);
$check(abs($scaled['days']['2026-12-01']['resources'][2]-20)<0.00001,'Dvojnásobný scénář tržby zachová mix a zdvojnásobí potřebu.');
// Starší report může obsahovat později stornovanou objednávku; nesmí přepsat současné počty ani tržbu vzorku.
$differentReport=$history;
foreach ($differentReport['reports'] as &$report) { $report['trzba']=1500; } unset($report);
$current=pr_sp_predikce($differentReport,$config,'2026-12-01','2026-12-08');
$check($current['ready'] && $current['days']['2026-12-01']['samples']===8,'Rozdíl tržby uloženého reportu nevyřadí jinak úplný den.');
$check(abs($current['base_revenue']-7000)<0.000001 && abs($current['days']['2026-12-01']['resources'][2]-10)<0.000001,'Tržba a těsto pocházejí z aktuálních objednávek, nikoli ze staršího reportu.');
// MAIN bere jen odpovídající závozový cyklus, střední těsto objednává až na dny od dozrání.
$mainHistory=$differentReport;
$mainHistory['days']['2026-11-26']['trzba']=1600;
$mainHistory['days']['2026-11-27']['trzba']=2200;
$main=pr_sp_predikce_main($mainHistory,$config,$resources,'2026-12-01',$event);
$check($main['ready'] && $main['from']==='2026-11-26' && $main['to']==='2026-11-27'
    && $main['revenue']===3800.0 && count($main['rows'])===4,'MAIN vybere srovnatelný závozový cyklus a tržbu aktuálních objednávek.');
$check(array_column($main['rows'][1]['days'],1)===[false,false,false,false,true,true],
    'Nové střední těsto v MAIN pokrývá jen dny od dozrání do příští zralé dodávky.');
$check(abs($main['rows'][1]['days'][4][0]-11*3800/2400)<0.00001
    && (float)$main['rows'][3]['mnozstvi_v_baleni']===7000.0,'Základ je škálovaný na minulou tržbu, balení sýra vychází z konfigurace.');
unset($mainHistory['reports']['2026-11-26']);
$blocked=pr_sp_predikce_main($mainHistory,$config,$resources,'2026-12-01',$event);
$check(!$blocked['ready'] && $blocked['revenue']===3800.0 && !isset($blocked['rows'][0]['days']),
    'Srovnávací tržbu lze zobrazit i při chybějícím reportu, bez návrhu balení.');
unset($mainHistory['days']['2026-11-26']);
$check(pr_sp_predikce_main($mainHistory,$config,$resources,'2026-12-01',$event)['revenue']===null,
    'Chybějící den se nevydává za nulu v tržbě cyklu.');
$bolevecMain=pr_sp_predikce_main($differentReport,$bolevec,$resources,'2026-12-06',pr_sp_termin($bolevec,'2026-12-06'));
$check($bolevecMain['from']==='2026-12-01' && $bolevecMain['to']==='2026-12-04',
    'Bolevecké srovnání nedělní objednávky končí v pátek, i když těsto zraje do dalšího pondělí.');
$check(pr_sp_main_nejzazsi_konec_testa($bolevec['zavozy'],'2026-12-06')==='2026-12-10',
    'Nedělní zásoba v Bolevci mohla přijet nejpozději v sobotu a vydrží nanejvýš do čtvrtka.');
$check(array_column($main['rows'][1]['days'],2)===[true,true,true,true,true,true],
    'V den úterního závozu může nejčerstvější skladové těsto vydržet až do neděle.');
$incomplete=$differentReport;
$incomplete['days']['2026-11-24']['unknown']=1;$incomplete['days']['2026-11-24']['products'][2]=1000;
$filtered=pr_sp_predikce($incomplete,$config,'2026-12-01','2026-12-08');
$check($filtered['days']['2026-12-01']['samples']===7 && abs($filtered['days']['2026-12-01']['resources'][2]-10)<0.000001,'Nesoulad položek či menu stále vyřazuje den i při povoleném rozdílu reportu.');
$duplicates=$differentReport;foreach ($duplicates['reports'] as &$report) { $report['pocet']=2; } unset($report);
$check(!pr_sp_predikce($duplicates,$config,'2026-12-01','2026-12-08')['ready'],'Dva potvrzující reporty zůstávají nejednoznačným podkladem.');
$empty=pr_sp_predikce(['days'=>[],'reports'=>[],'unknown'=>[]],$config,'2026-12-01','2026-12-08');
$check(count($empty['warnings'])>=2,'Chybějící historie není prezentovaná jako spolehlivá nulová poptávka.');
$check($empty['ready']===false && $empty['days']===[] && $empty['base_revenue']===null,'Bez dat se nevrací nulový odhad ani plánované dny.');
$throws(static fn()=>pr_sp_objednavka($empty,$resources,[],$event,10,false,7),'Z nedostupné predikce nelze vytvořit objednávku.');
$check(!pr_sp_predikce(['days'=>[],'reports'=>[],'unknown'=>[]],$config,'2026-12-01','2026-12-08',10000)['ready'],'Ručně zadaná tržba neobejde chybějící historii.');
$partial=$history;
foreach (array_keys($partial['days']) as $d) { if ((new DateTimeImmutable($d))->format('N')==='3' && $d<'2026-11-17') { unset($partial['days'][$d]); } }
$check(!pr_sp_predikce($partial,$config,'2026-12-01','2026-12-08')['ready'],'Dva středeční vzorky zablokují celý horizont, i když ostatní dny mají dost dat.');
$stale=$history; foreach (array_keys($stale['days']) as $d) { if ($d>'2026-11-26') { unset($stale['days'][$d]); } }
$check(!pr_sp_predikce($stale,$config,'2026-12-01','2026-12-08')['ready'],'Zastaralé podklady zablokují objednávku i při dostatečných počtech vzorků.');
$zero=$history;foreach ($zero['days'] as $d=>&$day) { $day['products']=[];$day['trzba']=0;$zero['reports'][$d]['trzba']=0; } unset($day);
$check(pr_sp_predikce($zero,$config,'2026-12-01','2026-12-08')['ready'],'Potvrzené skutečné nulové dny zůstávají platnými podklady.');
$history['reports']=[];
$check(!pr_sp_predikce($history,$config,'2026-12-01','2026-12-02')['ready'],'Dny bez potvrzeného reportu zablokují návrh.');
// Reálný formát M400: kód pizzy 18 cm je stejný při běžném prodeji i jako nulová komponenta menu.
$menuConfig=$config;$menuConfig['mapovani']=[
 ['typ_zdroje'=>'pos_code','zdroj_kod'=>'M400','id_vyrobek'=>null,'kategorie_kod'=>'menu','zpusob'=>'hlavicka_menu','koeficient'=>1,'platnost_od'=>'2020-01-01','platnost_do'=>null],
 ['typ_zdroje'=>'pos_code','zdroj_kod'=>'132','id_vyrobek'=>1,'kategorie_kod'=>'pizza_18','zpusob'=>'vyrobek','koeficient'=>1,'platnost_od'=>'2020-01-01','platnost_do'=>null],
 ['typ_zdroje'=>'pos_code','zdroj_kod'=>'bread','id_vyrobek'=>8,'kategorie_kod'=>'chleb','zpusob'=>'vyrobek','koeficient'=>1,'platnost_od'=>'2020-01-01','platnost_do'=>null],
];
$menuData=['days'=>[$date=>['trzba'=>198,'polozky'=>198]],'reports'=>[],'items'=>[]];
foreach ([['M400',0,99],['132',1,0],['132',0,99],['bread',1,0]] as $r) { $menuData['items'][]=['datum'=>$date,'res_item'=>$r[0],'kategorie_id'=>'','mnozstvi'=>1,'castka'=>$r[2],'nazev'=>'Test','je_extra'=>$r[1]]; }
$menuResult=pr_sp_spotreba($menuData,$menuConfig)['days'][$date];
$check($menuResult['unknown']===0 && $menuResult['menu_components']===1.0,'M400 obsahuje právě jednu extra pizzu; běžná pizza a chléb nenavyšují počet menu komponent.');
$check($menuResult['resources'][1]===3.0 && $menuResult['resources'][4]===137.0,'Menu 18 cm, běžná pizza a chléb spotřebují tři miminka a 137 g sýra.');
// Připravené storno má množství a kontrolní cenu, ale nulový příspěvek do tržby i kategorií.
$canceledMenu=$menuData;
$canceledMenu['days'][$date]['kontrolni_polozky']=297;
foreach ([['M400',0,99],['132',1,0]] as $r) {
    $canceledMenu['items'][]=['datum'=>$date,'res_item'=>$r[0],'kategorie_id'=>'','mnozstvi'=>1,
        'castka'=>0,'kontrolni_castka'=>$r[2],'nazev'=>'Připravené storno','je_extra'=>$r[1]];
}
$canceledResult=pr_sp_spotreba($canceledMenu,$menuConfig)['days'][$date];
$check($canceledResult['resources'][1]===4.0 && $canceledResult['resources'][4]===193.0,'Připravené stornované menu spotřebuje jedno malé těsto a 56 g sýra navíc.');
$check($canceledResult['trzba']===198 && $canceledResult['item_sum']===198.0 && array_sum($canceledResult['categories'])===198.0,'Storno nemění tržbu ani procentuální rozpad kategorií.');
$check($canceledResult['unknown']===0,'Kompletní připravené storno nevyvolá falešný nesoulad peněz ani menu.');
$canceledMenu['days'][$date]['kontrolni_polozky']=396;
$check(pr_sp_spotreba($canceledMenu,$menuConfig)['days'][$date]['unknown']>0,'Chybějící placené položky storna se odhalí i při nulové tržbě storna.');
$productionHistory=['days'=>[],'reports'=>[],'unknown'=>[]];
for ($i=1;$i<=56;$i++) {
    $d=(new DateTimeImmutable('2026-12-01'))->modify('-'.$i.' days')->format('Y-m-d');
    $productionHistory['days'][$d]=$canceledResult;$productionHistory['reports'][$d]=['pocet'=>1,'trzba'=>297];
}
$productionForecast=pr_sp_predikce($productionHistory,$menuConfig,'2026-12-01','2026-12-08');
$check($productionForecast['ready'] && abs($productionForecast['days']['2026-12-01']['resources'][1]-4)<0.000001,'Predikce zachová těsta připravených storen.');
$check(abs($productionForecast['base_revenue']-1386)<0.000001,'Základ scénáře tržby zahrnuje pouze nezrušený prodej.');
$change=pr_sp_zmena_receptury(['product'=>2,'dough'=>3,'cheese'=>150,'effective'=>'2026-12-02'],$config,'2026-12-01');
$check($change['amounts'][2]===0.0 && $change['amounts'][3]===1.0 && $change['amounts'][4]===150.0,'Editor velikosti těsta uzavře původní druh a nastaví nový.');
$throws(static fn()=>pr_sp_zmena_receptury(['product'=>2,'dough'=>3,'cheese'=>150,'effective'=>'2026-12-01'],$config,'2026-12-01'),'Editor neumožní přepsat dnešek ani minulost.');
$throws(static fn()=>pr_sp_cislo('NaN',0,10,'Test'),'Nečíselný vstup není tichá nula.');
$throws(static fn()=>pr_sp_datum('2026-02-30'),'Neexistující datum je odmítnuto.');
$futureCheese=pr_sp_zasoby(['sp_zasoby'=>[['resource'=>4,'qty'=>7,'date'=>'2026-12-03','expiry'=>'2026-12-10']]],$resources,'2026-12-01',$event);
$check(pr_sp_vydej($futureCheese,4,1000,'2026-12-03',0)===1000.0,'Potvrzená budoucí dodávka sýra během dne nepokryje celý tentýž provozní den.');
$check(pr_sp_vydej($futureCheese,4,1000,'2026-12-04',0)===0.0,'Potvrzený sýr je dostupný následující den.');
$lots=[['resource'=>1,'qty'=>4,'arrival'=>'2026-11-28','expiry'=>'2026-12-03'],['resource'=>1,'qty'=>6,'arrival'=>'2026-11-29','expiry'=>'2026-12-04']];
$check(pr_sp_vydej($lots,1,5,'2026-12-01',2)===0.0 && (float)$lots[0]['qty']===0.0 && (float)$lots[1]['qty']===5.0,'Výdej upřednostní šarži s nejbližším koncem použitelnosti.');
$weekHistory=['days'=>['2026-11-02'=>['resources'=>[1=>10],'products'=>[1=>10],'categories'=>[],'trzba'=>100,'objednavky'=>1,'sleva'=>0,'poplatky'=>0],
 '2026-11-09'=>['resources'=>[1=>20],'products'=>[1=>20],'categories'=>[],'trzba'=>200,'objednavky'=>2,'sleva'=>0,'poplatky'=>0]]];
$weekday=pr_sp_historie($weekHistory,'den_tydne');
$check($weekday[1]['days']===2 && $weekday[1]['resources'][1]===30,'Srovnání pondělků poskytuje součet i správný počet dnů pro průměr.');
$versionRows=[['id_receptura'=>1,'id_vyrobek'=>2,'id_surovina'=>4,'mnozstvi'=>130,'platnost_od'=>'2020-01-01','platnost_do'=>'2026-12-19'],
 ['id_receptura'=>2,'id_vyrobek'=>2,'id_surovina'=>4,'mnozstvi'=>160,'platnost_od'=>'2026-12-20','platnost_do'=>null]];
$operations=pr_sp_plan_verzi($versionRows,['product'=>2,'date'=>'2026-12-10','amounts'=>[4=>150]]);
$check($operations[0]['type']==='close' && $operations[0]['end']==='2026-12-09','Vložení verze uzavře minulý interval přesně den před účinností.');
$check($operations[1]['type']==='insert' && $operations[1]['end']==='2026-12-19','Vložená verze zachová naplánovanou další změnu.');
$operations=pr_sp_plan_verzi($versionRows,['product'=>2,'date'=>'2026-12-20','amounts'=>[4=>170]]);
$check(count($operations)===1 && $operations[0]['type']==='update' && $operations[0]['id']===2,'Úprava dosud budoucí verze nezmění původní historii.');
$check(pr_sp_otisk($versionRows)!==pr_sp_otisk(array_reverse($versionRows)),'Otisk rozliší změněný snímek verzí.');
$overlap=$versionRows;$overlap[0]['platnost_do']=null;
$throws(static fn()=>pr_sp_plan_verzi($overlap,['product'=>2,'date'=>'2026-12-10','amounts'=>[4=>150]]),'Překrývající se výchozí verze odmítne celý plán změny.');
echo 'OK '.$checks." kontrol výpočtů bez DB.\n";
