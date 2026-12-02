<?php
// Čtecí integrace SQL konfigurace a spotřeby včetně připravených storen nad lokální kopií objednávek.
// Nezakládá tabulky, nespouští INSERT/UPDATE/DDL a nepoužívá aplikační DB logger.
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require_once __DIR__.'/../../provoz/db/pr_sp_konfigurace.php';
require_once __DIR__.'/../../provoz/db/pr_sp_objednavky.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_spotreba.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_historie.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_predikce.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_objednavka.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_pristup.php';
require_once __DIR__.'/../../provoz/lib/pr_sp_receptury.php';
require_once __DIR__.'/../config/secrets.php';
$cfg=$SECRETS['db']['local'];
$db=new mysqli('127.0.0.1',$cfg['user'],$cfg['pass'],$cfg['name'],3308);
$db->set_charset('utf8mb4');$db->query('START TRANSACTION READ ONLY');
$tables=[
 'pr_sp_suroviny'=>['id_surovina','kod','nazev','jednotka','hmotnost_kusu_g','nazev_baleni','mnozstvi_v_baleni','aktivni'],
 'pr_sp_vyrobky'=>['id_vyrobek','kod','nazev','kategorie_kod','jednotka','poradi','aktivni'],
 'pr_sp_receptury'=>['id_receptura','id_pob','id_vyrobek','id_surovina','mnozstvi','platnost_od','platnost_do','zmenil','zmeneno'],
 'pr_sp_mapovani'=>['id_mapovani','id_pob','typ_zdroje','zdroj_kod','id_vyrobek','kategorie_kod','zpusob','koeficient','platnost_od','platnost_do'],
 'pr_sp_zavozy'=>['id_zavoz','id_pob','den_objednani','posun_zavozu_dni','cas_zavozu_od','cas_zavozu_do','pouzitelne_od_dne','preferovane_od_dne','max_stari_dni','platnost_od','platnost_do'],
];
$memory=array_fill_keys(array_keys($tables),[]);
/** Odvozená tabulka nahrazuje dosud nenainstalovanou konfiguraci pouze uvnitř SELECT. */
$derived=static function(string $table)use(&$memory,$tables,$db):string {
    $selects=[];
    foreach ($memory[$table] as $row) {
        $parts=[];
        foreach ($tables[$table] as $column) {
            $v=$row[$column]??null;
            $parts[]=($v===null?'NULL':"'".$db->real_escape_string((string)$v)."'").' AS `'.$column.'`';
        }
        $selects[]='SELECT '.implode(',',$parts);
    }
    if ($selects===[]) { $selects[]='SELECT '.implode(',',array_map(static fn($c)=>'NULL AS `'.$c.'`',$tables[$table])).' WHERE 0=1'; }
    return '('.implode(' UNION ALL ',$selects).')';
};
$sql=file_get_contents(__DIR__.'/../../../sklad/pr_sp_spotreba_surovin_20261201.sql');
$sql=preg_replace('/^--[^\r\n]*/m','',$sql);
$inserts=[];
foreach (explode(';',$sql) as $statement) {
    if (preg_match('/^\s*INSERT INTO (pr_sp_\w+)\(([^)]+)\)\s*(SELECT[\s\S]+)$/',$statement,$m)) { $inserts[]=$m; }
}
$counts=[];
for ($pass=0;$pass<2;$pass++) {
    $added=0;
    foreach ($inserts as $m) {
        $query=preg_replace_callback('/\bpr_sp_(suroviny|vyrobky|receptury|mapovani|zavozy)\b/',static fn($x)=>$derived($x[0]),$m[3]);
        // U paměťových UNION tabulek bez indexů omezíme drahý historický sken modifikátorů na ověřované týdny.
        if (str_contains($m[3],'FROM obj_polozky i')) { $query=str_replace("WHERE i.je_extra=1", "WHERE o.id_pob=1 AND o.report>='2026-11-02' AND o.report<'2026-11-23' AND i.je_extra=1",$query); }
        if (!preg_match('/^SELECT\b/',$query)) { throw new RuntimeException('Čtecí test odmítl jiný příkaz.'); }
        $rows=$db->query($query)->fetch_all(MYSQLI_NUM);
        $columns=explode(',',$m[2]);
        foreach ($rows as $values) {
            $row=array_combine($columns,$values);
            $row[$tables[$m[1]][0]]=count($memory[$m[1]])+1;
            $row+=['aktivni'=>1,'platnost_do'=>null,'zmenil'=>null,'zmeneno'=>'2026-12-01 00:00:00',
                'pouzitelne_od_dne'=>1,'preferovane_od_dne'=>2,'max_stari_dni'=>5];
            $memory[$m[1]][]=$row;$added++;
        }
    }
    $counts[]=$added;
}
if ($counts[1]!==0) { throw new RuntimeException('Výchozí naplnění není opakovatelné.'); }
$config=['branch'=>1];
foreach ($memory as $table=>$rows) {
    $name=substr($table,6);
    $config[$name]=array_values(array_filter($rows,static fn($r)=>!isset($r['id_pob']) || (int)$r['id_pob']===1));
}
// Unikátní klíče se ověřují i bez CREATE TABLE; kolize neschová žádný INSERT IGNORE.
$unique=[];
foreach ($memory['pr_sp_mapovani'] as $r) {
    $key=implode('|',[$r['id_pob'],$r['typ_zdroje'],$r['zdroj_kod'],$r['platnost_od']]);
    if (isset($unique[$key])) { throw new RuntimeException('Duplicitní mapování v SQL.'); } $unique[$key]=true;
}
$data=pr_sp_spotreba(pr_sp_objednavky($db,1,'2026-11-02','2026-11-23'),$config);
$weeks=pr_sp_historie($data,'tyden');
// Kontrolní týdny nyní zahrnují i vyrobená storna; počty ověřeny proti serverovým denním podkladům.
$expected=[[103,634,430,162434],[124,721,467,181258],[147,785,572,208599]];
foreach (array_values($weeks) as $i=>$week) {
    foreach ($expected[$i] as $id=>$qty) {
        if (abs(($week['resources'][$id+1]??0)-$qty)>0.001) { throw new RuntimeException('Neshoda kontrolního týdne '.($i+1).' surovina '.($id+1).': '.json_encode($week['resources'])); }
    }
}
if (count($weeks)!==3 || $data['unknown']!==[]) { throw new RuntimeException('Neúplná klasifikace tří ověřených týdnů: '.json_encode($data['unknown'],JSON_UNESCAPED_UNICODE)); }
// Reálný roční dotaz se měří jednou; žádné výkonnostní testy nad produkcí.
$start=microtime(true);$year=pr_sp_spotreba(pr_sp_objednavky($db,1,'2026-01-01','2027-01-01'),$config);$elapsed=microtime(true)-$start;
$db->rollback();
if (in_array('--render-history',$argv,true) || in_array('--render-prediction',$argv,true)) {
    require_once __DIR__.'/../lib/format.php';
    if (!function_exists('h')) { function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');} }
    if (!function_exists('cb_root_url')) { function cb_root_url(string $v):string{return '/'.$v;} }
    if (!function_exists('cb_module_asset_url')) { function cb_module_asset_url(string $v,string $module):string{return '/'.$module.'/'.$v;} }
    if (!function_exists('cb_pravo_ma')) { function cb_pravo_ma(int $id):bool{return isset($_SESSION['prava'][$id]);} }
    $spConfig=$config;$spResources=pr_sp_index($config['suroviny'],'id_surovina');$spProducts=pr_sp_index($config['vyrobky'],'id_vyrobek');
    $spFilters=['branch'=>1,'mode'=>'historie','period'=>'mesic','anchor'=>'2026-11-16','from'=>'2026-11-02','to'=>'2026-11-23'];$spData=$data;
    echo '<!doctype html><html lang="cs"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ověření Spotřeby surovin</title><link rel="stylesheet" href="/provoz/style/pr_sp_spotreba.css"><body><main class="pr-sp" data-pr-sp><h1>Spotřeba surovin · Malešice</h1>';
    if (in_array('--render-history',$argv,true)) { require __DIR__.'/../../provoz/includes/pr_sp_historie.php'; }
    else {
        $spToday='2026-12-01';$spOrder='2026-12-01';$spTarget=null;$spReserve=10;$spBox=7;$spYoung=false;
        $spEvent=pr_sp_termin($config,$spOrder);$spForecast=pr_sp_predikce($data,$config,$spToday,$spEvent['until']);
        $spPlan=$spForecast['ready']?pr_sp_objednavka($spForecast,$spResources,[],$spEvent,$spReserve,$spYoung,$spBox):null;
        require __DIR__.'/../../provoz/includes/pr_sp_predikce.php';
    }
    $_SESSION=['prava_stav'=>[200=>1,224=>1],'prava'=>[200=>1,224=>1]];
    require __DIR__.'/../../provoz/includes/pr_sp_receptury.php';
    echo '</main><script src="/provoz/js/pr_sp_spotreba.js"></script></body></html>';
} else { echo 'OK: '.count($inserts).' SELECT částí SQL, druhé spuštění 0 nových řádků; tři týdny Malešic shodné; roční čtení '.round($elapsed,3).' s, '.count($year['days']).' známých dnů, bez DB zápisů.'.PHP_EOL; }
