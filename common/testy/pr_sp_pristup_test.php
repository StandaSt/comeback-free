<?php
// Ověřuje menu, přímou URL, automatický MAIN rolí 5/7 a stejný rozsah editoru s právem 224 bez DB.
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require_once __DIR__.'/../lib/prava.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_pristup.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_filtry.php';
require_once __DIR__.'/../../provoz/lib/menu_data.php';
require_once __DIR__.'/../../provoz/lib/provoz_pages.php';
$checks=0;
/** Chybějící nové právo nikdy nesmí způsobit výjimku ve společném menu. */
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);$checks++;};
$_SESSION=['login_ok'=>true,'prava_stav'=>array_fill_keys([200,201,202,209,210,220,221,222,223,224,225,230,240,250],1),'prava'=>[200=>1,224=>1]];
// Test neodvozuje nesouvisející práva menu z číselných řad; doplní je podle skutečné konfigurace modulů.
foreach ([CB_AI_ANALYTIK_PRAVO,CB_PROVOZ_NASTAVENI_PRAVO,CB_KT_ZOBRAZIT] as $right) $_SESSION['prava_stav'][$right]=1;
$check(pr_sp_ma_pravo()&&pr_sp_muze_editovat()&&pr_sp_zapis_prava($_SESSION),'224 otevře přehled i editor bez dalších práv.');
$_GET=['page'=>'spotreba_surovin'];
$check(cb_provoz_current_page()['key']==='spotreba_surovin','Přímá URL vyžaduje 224 a směřuje do nové stránky.');
$check(in_array('spotreba_surovin',array_column(cb_provoz_menu_data()['items'],'page'),true),'224 zobrazí položku menu.');
$_SESSION['prava'][223]=1;
$check(pr_sp_muze_editovat()&&pr_sp_zapis_prava($_SESSION),'Jiné právo nemění přístup editoru s 224.');
$_SESSION['prava_stav'][223]=0;
$check(pr_sp_muze_editovat()&&pr_sp_zapis_prava($_SESSION),'Vypnutí jiného práva nemění editor.');
$_SESSION['prava_stav'][223]=1;unset($_SESSION['prava'][224]);
$check(!pr_sp_ma_pravo()&&!pr_sp_muze_editovat(),'Samotné 223 neposkytne přístup k přehledu ani editoru.');
unset($_SESSION['prava_stav'][224]);
$check(cb_provoz_current_page()['key']==='prehled','Stará relace bezpečně odmítne přímou URL nové stránky.');
$check(!in_array('spotreba_surovin',array_column(cb_provoz_menu_data()['items'],'page'),true),'Stará relace nerozbije menu.');
// Automatický přístup vedoucích nesmí zpřístupnit editor ani při vypnuté kontrole 224.
foreach ([5,7] as $role) {
    $_SESSION['cb_user']['roles']=[['id_role'=>$role,'name'=>'Vedoucí']];
    $check(pr_sp_ma_pravo()&&!pr_sp_muze_editovat()&&!pr_sp_zapis_prava($_SESSION),'Role '.$role.' bez 224 čte, ale nemění receptury.');
    $check(cb_provoz_current_page()['key']==='spotreba_surovin','Role '.$role.' projde přímou URL bez 224.');
    $check(in_array('spotreba_surovin',array_column(cb_provoz_menu_data()['items'],'page'),true),'Role '.$role.' má položku menu bez 224.');
    $check(pr_sp_pouze_main([$role],false),'Role '.$role.' má automatický rozsah z MAIN.');
}
$check(!pr_sp_pouze_main([3,5],true),'Přidělené manažerské právo zachová povolený výběr poboček i u souběžné role.');
$_SESSION['prava_stav'][224]=0;
$check(!pr_sp_muze_editovat(),'Vypnuté 224 není povolení editoru.');
$_SESSION['prava_stav'][224]=1; $_SESSION['prava'][224]=1;
$check(pr_sp_muze_editovat(),'Vedoucí s přiděleným 224 může editovat.');
$fresh=$_SESSION;unset($fresh['prava'][224]);
$check(!pr_sp_zapis_prava($fresh),'Odvolání 224 v aktuálních datech odmítne zápis i se starší session.');
$rows=[
    ['id_pob'=>1,'nazev'=>'MAIN','id_firma'=>1,'main'=>1,'assigned'=>1],
    ['id_pob'=>2,'nazev'=>'Další pracoviště','id_firma'=>1,'main'=>0,'assigned'=>1],
    ['id_pob'=>3,'nazev'=>'Cizí pracoviště','id_firma'=>1,'main'=>0,'assigned'=>0],
    ['id_pob'=>4,'nazev'=>'Cizí firma','id_firma'=>2,'main'=>1,'assigned'=>1],
];
foreach ([5,7] as $role) {
    $check(array_keys(pr_sp_vyber_pobocek($rows,[$role=>'Vedoucí'],1,[1],false))===[1],'Role '.$role.' bez 224 vidí jen vlastní MAIN.');
}
$check(array_keys(pr_sp_vyber_pobocek($rows,[3=>'Manager'],1,[1],true))===[1,2],'Manager s 224 vidí jen přidělené pobočky vlastní firmy.');
$check(array_keys(pr_sp_vyber_pobocek($rows,[4=>'Franšízant'],1,[1],true))===[1,2,3],'Franšízant s 224 vidí svou firmu.');
$check(array_keys(pr_sp_vyber_pobocek($rows,[2=>'Top'],1,[1,2],true))===[1,2,3,4],'Vyšší role s 224 používá povolený firemní strom.');
$check(pr_sp_vyber_pobocek($rows,[3=>'Manager'],1,[1],false)===[],'Manager bez 224 nevidí nic.');
$check(pr_sp_vyber_pobocek($rows,[9=>'Pracovník'],1,[1],false)===[],'Samotné jiné právo nedá přístup pracovníkovi.');
$check(pr_sp_vyber_pobocek(array_slice($rows,1,2),[5=>'Vedoucí'],1,[1],false)===[],'Chybějící MAIN se nenahradí jinou přidělenou pobočkou.');
$today=new DateTimeImmutable('2026-12-01');
$check(pr_sp_filtry([], [1=>['name'=>'MAIN']],$today)['mode']==='predikce','Vstup do modulu otevře společnou predikci.');
$check(pr_sp_filtry(['sp_rezim'=>'historie'],[1=>['name'=>'MAIN']],$today)['mode']==='historie','Explicitní výběr otevře historii.');
// Tvary skutečných rozsahů vyčtené ze serveru: jedna MAIN, dvě MAIN a manažer se šesti pracovišti.
$serverRows=[];
foreach (range(1,6) as $id) { $serverRows[]=['id_pob'=>$id,'nazev'=>'Pobočka '.$id,'id_firma'=>1,'main'=>$id===2,'assigned'=>$id<=5]; }
$check(array_keys(pr_sp_vyber_pobocek($serverRows,[5=>'Vedoucí'],1,[1],false))===[2],'Serverový příklad jedné MAIN neotevře ostatní pracoviště.');
foreach ($serverRows as &$row) { $row['main']=in_array($row['id_pob'],[1,5],true); } unset($row);
$check(array_keys(pr_sp_vyber_pobocek($serverRows,[7=>'Vedoucí směny'],1,[1],false))===[1,5],'Serverový příklad dvou MAIN zachová obě v přepínači.');
foreach ($serverRows as &$row) { $row['assigned']=1; } unset($row);
$check(array_keys(pr_sp_vyber_pobocek($serverRows,[3=>'Manager'],1,[1],true))===[1,2,3,4,5,6],'Serverový manažerský rozsah otevře šest přidělených poboček s 224.');
$_SESSION['prava'][200]=null;unset($_SESSION['prava'][200]);
$check(!pr_sp_ma_pravo()&&!pr_sp_muze_editovat(),'Vstupní právo Provozu zůstává povinné.');
pr_sp_over_pobocku([2=>['name'=>'Vlastní']],2);$check(true,'Vlastní pobočka projde.');
try {pr_sp_over_pobocku([2=>['name'=>'Vlastní']],3);throw new LogicException('Cizí pobočka prošla.');}catch(InvalidArgumentException $e){$check(true,'Podvržená cizí pobočka je odmítnuta.');}
echo 'OK '.$checks." kontrol přístupu bez DB.\n";
