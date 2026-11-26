<?php
// Overuje vazeny MT, filtr paru, razeni pobocek, kontext poznamek, presnost a pravo 222 bez databaze.
declare(strict_types=1);
require_once __DIR__.'/../lib/prava.php';
require_once __DIR__.'/../../provoz/lib/rozdily_reportu_data.php';
$rrChecks=0;
// Kontroly se neopiraji o stejny SQL dotaz jako prehled a chrani pred ztracenymi neshodami v souctech.
$rrCheck=static function (bool $ok,string $label) use (&$rrChecks): void {
    if (!$ok) { throw new RuntimeException($label); }
    $rrChecks++;
};
$items=cb_rr_polozky();
$person=['id_user'=>1,'slot'=>2,'jmeno'=>'Test','prijmeni'=>'Osoba','smena_od'=>'10:00:00','smena_do'=>'18:00:00','odpracovano'=>'8.00'];
$record=['report'=>['id_pob'=>1,'datum_reportu'=>'2026-01-01','cash_id'=>1,'restia_id'=>1,'terminal'=>'10.00'],'people'=>[$person]];
$other=$record; $other['report']['terminal']='10';
$out=cb_rr_souhrny(['a'=>$record],['a'=>$other],$items,[2=>'Kurýr']);
$rrCheck($out['rows']['terminal']['count']===0,'Rozdil formatu cisla neni neshoda.');
$other['report']['terminal']='0';
$second=$record; $second['report']['terminal']='0';
$out=cb_rr_souhrny(['a'=>$record,'b'=>$second],['a'=>$other,'b'=>$record],$items,[]);
$rrCheck($out['rows']['terminal']['count']===2 && $out['rows']['terminal']['is_sum']===$out['rows']['terminal']['google_sum'],'Protichudne rozdily zustanou viditelne.');
$out=cb_rr_souhrny(['a'=>$record],[],$items,[]);
$rrCheck($out['rows']['terminal']['count']===1 && $out['rows']['smeny']['count']===1 && $out['stats']['missing_google']===1,'Chybejici report i smena zustanou viditelne.');
$other=$record; $other['people'][0]['id_user']=2;
$out=cb_rr_souhrny(['a'=>$record],['a'=>$other],$items,[]);
$rrCheck($out['rows']['odpracovano']['count']===2 && $out['rows']['odpracovano']['is_sum']===$out['rows']['odpracovano']['google_sum'],'Zamena osob se nesmi schovat v souctu hodin.');
$other=$record; $other['people'][0]['id_user']=null;
$rrCheck(count(cb_rr_smeny($record['people'],$other['people']))===2,'Jmeno neni dukaz identity osoby s ID.');
$p2=$person; $p2['smena_od']='19:00:00'; $p2['smena_do']='20:00:00';
$pairs=cb_rr_smeny([$person,$p2],[$p2]);
$rrCheck(count($pairs)===2 && $pairs[0][0]['smena_od']==='19:00:00' && $pairs[1][1]===null,'Shodny interval ma prednost pred poradim.');
$other=$person; $other['smena_do']='18:15:00'; $other['odpracovano']='8.25';
$pairs=cb_rr_smeny([$person],[$other]);
$rrCheck(count($pairs)===1 && $pairs[0][1]['odpracovano']==='8.25','Zmena casu jedne smeny neni ztrata identity.');
$other=$person; $other['slot']=1;
$rrCheck(count(cb_rr_smeny([$person],[$other]))===2,'Rozdilne sloty se neparují.');
$rrCheck(!cb_rr_shoda(['value'=>null,'status'=>'Neurčeno'],['value'=>0,'status'=>''],$items['terminal']),'NULL neni nula.');
$rrCheck(!cb_rr_shoda(['value'=>0,'status'=>'Chybí report'],['value'=>0,'status'=>''],$items['terminal']),'Chybejici report neni nulovy report.');
$rrCheck(!cb_rr_shoda(['value'=>'0.100001','status'=>''],['value'=>'0.100002','status'=>''],$items['col_pomer']),'Procenta se porovnavaji v ulozene presnosti.');
$rrCheck(!$items['wolt_obj']['google'] && !$items['pauza_od']['google'] && !$items['sazba']['google'],'Sloupce chybejici v Google nejsou nuly.');
$out=cb_rr_souhrny(['a'=>$record],['a'=>$record],$items,[]);
$rrCheck($out['rows']['wolt_obj']['count']===0,'Neporovnatelne hodnoty nejsou neshody.');
$other=$record; $other['report']['cash_id']=null;
$out=cb_rr_souhrny(['a'=>$record],['a'=>$other],$items,[]);
$rrCheck($out['rows']['terminal']['details'][0]['google']['status']==='Chybí pokladna','Chybejici cast reportu je rozlisena.');
// Stejny den musi radit 2 pred 10; radici klic nesmi zaviset na textove reprezentaci ID.
$branch2=$record; $branch2['report']['id_pob']=2; $branch2['report']['poznamka']='67';
$branch10=$record; $branch10['report']['id_pob']=10;
$out=cb_rr_souhrny(['a'=>$branch10,'b'=>$branch2],[],$items,[]);
$rrCheck(array_column($out['rows']['terminal']['details'],'branch')===[2,10],'Pobocky stejneho dne se radi ciselne podle ID.');
$rrCheck($out['rows']['terminal']['details'][0]['notes']['is']==='67','Ciselna poznamka zustava puvodnim textem v kontextu rozdilu.');
$newer=$record; $newer['report']['datum_reportu']='2026-01-02';
$out=cb_rr_souhrny(['a'=>$record,'b'=>$newer],[],$items,[]);
$rrCheck($out['rows']['terminal']['details'][0]['date']==='2026-01-02','Nejnovejsi den zustava prvni.');
$empty=$record; $empty['report']['poznamka']=''; $null=$record; $null['report']['poznamka']=null;
$out=cb_rr_souhrny(['a'=>$empty],['a'=>$null],$items,[]);
$rrCheck($out['rows']['poznamka']['count']===1,'Soucasna logika rozlisuje prazdny text a NULL bez nevyzadane zmeny vyznamu.');
$filters=cb_rr_filtry(['rr_month'=>12,'rr_branch'=>2]);
// MT musi pouzit skutecne vahy; aritmeticky prumer dennich prumeru by dal jiny vysledek.
$mtA=$record;$mtA['report']+=['make_time_prumer_sec'=>60,'make_time_objednavky_ks'=>1];
$mtB=$record;$mtB['report']+=['make_time_prumer_sec'=>600,'make_time_objednavky_ks'=>9];
$mtG1=$record;$mtG1['report']+=['make_time_prumer_sec'=>300,'objednavky_nezrusene_ks'=>1];
$mtG2=$record;$mtG2['report']+=['make_time_prumer_sec'=>900,'objednavky_nezrusene_ks'=>3];
$mtOut=cb_rr_souhrny(['a'=>$mtA,'b'=>$mtB],['a'=>$mtG1,'b'=>$mtG2],$items,[])['rows']['make_time_prumer_sec'];
$rrCheck($mtOut['is_weight_sum']/$mtOut['is_weight_count']===546.0,'MT IS vazi ulozene prumery poctem objednavek nad 4 minuty.');
$rrCheck($mtOut['google_weight_sum']/$mtOut['google_weight_count']===750.0,'Google zachova puvodni historicke vahy.');
$mtB['report']['make_time_prumer_sec']=null;
$mtOut=cb_rr_souhrny(['a'=>$mtA,'b'=>$mtB],[],$items,[])['rows']['make_time_prumer_sec'];
$rrCheck($mtOut['is_weight_count']===1,'Nevyplnene MT se nesmi dostat do vahovaneho jmenovatele.');
$rrCheck($filters['pairs']===true,'Pouze pary je ve vychozim stavu zapnute.');
$rrCheck(cb_rr_filtry(['rr_pairs'=>'0'])['pairs']===false,'Vypnuti checkboxu zachova vsechny reporty.');
$out=cb_rr_souhrny(['a'=>$record,'b'=>$second],['a'=>$record],$items,[],true);
$rrCheck($out['rows']['report']['is_sum']===1.0 && $out['rows']['report']['google_sum']===1.0 && $out['rows']['terminal']['count']===0 && $out['stats']['missing_google']===1,'Pouze pary vynecha cely osamoceny report ze souctu i detailu.');
$out=cb_rr_souhrny(['a'=>$record],[],$items,[],true);
$rrCheck($out['stats']['included']===0 && $out['rows']['smeny']['details']===[],'Bez paru zustane prazdny prehled.');
$other=$record; $other['people']=[];
$out=cb_rr_souhrny(['a'=>$record],['a'=>$other],$items,[],true);
$rrCheck($out['rows']['smeny']['count']===1,'Pouze pary nesmi skryt chybejici smenu ve sparovanem reportu.');
$rrCheck($filters['from']==='2026-12-01' && $filters['to']==='2027-01-01' && $filters['branch']===2,'Prosinec zahrnuje pouze rok 2026.');
foreach ([['rr_month'=>13],['rr_branch'=>-1],['rr_month'=>[]],['rr_only'=>[]],['rr_pairs'=>2],['rr_pairs'=>[]]] as $bad) {
    $rejected=false;
    try { cb_rr_filtry($bad); } catch (InvalidArgumentException $e) { $rejected=true; }
    $rrCheck($rejected,'Neplatny filtr musi byt odmitnut.');
}
$_SESSION=['prava_stav'=>[200=>1,222=>1],'prava'=>[200=>true,222=>true]];
$rrCheck(cb_rr_ma_pravo(),'Pravo 222 povoli samostatny prehled bez prava 202.');
unset($_SESSION['prava'][222]); $rrCheck(!cb_rr_ma_pravo(),'Pravo 222 je povinne.');
unset($_SESSION['prava_stav'][222]); $rrCheck(!cb_rr_ma_pravo(),'Starsí relace bez prava bezpecne odmitne pristup.');
// Stejne opravneni chrani smerovani i viditelnost nove polozky menu, bez vazby na Archiv.
require_once __DIR__.'/../../provoz/lib/provoz_pages.php';
require_once __DIR__.'/../../provoz/lib/menu_data.php';
$_SESSION['prava_stav']=array_fill_keys(range(200,222),1);
$_SESSION['prava']=[200=>true,222=>true];
$_GET=['page'=>'rozdily_reportu'];
$rrCheck(cb_provoz_current_page()['key']==='rozdily_reportu','Smerovani prijme samostatne pravo 222.');
$rrCheck(in_array('rozdily_reportu',array_column(cb_provoz_menu_data()['items'],'page'),true),'Menu zobrazi novou polozku s pravem 222.');
unset($_SESSION['prava'][222]);
$rrCheck(cb_provoz_current_page()['key']==='prehled','Smerovani bez prava nepusti na prehled.');
$rrCheck(!in_array('rozdily_reportu',array_column(cb_provoz_menu_data()['items'],'page'),true),'Menu bez prava polozku skryje.');
unset($_SESSION['prava_stav'][222]);
$rrCheck(!in_array('rozdily_reportu',array_column(cb_provoz_menu_data()['items'],'page'),true),'Stary ciselnik nezablokuje menu.');
echo 'OK: '.$rrChecks.' kontrol rozdilu reportu.'.PHP_EOL;
