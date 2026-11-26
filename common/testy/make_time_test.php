<?php
// Pouze ctenim overuje MT nad 4 minuty, vyrazeni nevyrobenych storen a shodu dennich vypoctu s mesicnimi vahami.
declare(strict_types=1);
require_once __DIR__.'/../../provoz/lib/make_time.php';require __DIR__.'/../config/secrets.php';
$cfg=$SECRETS['db']['local'];mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);$db=new mysqli('127.0.0.1',$cfg['user'],$cfg['pass'],$cfg['name'],3308);$db->set_charset('utf8mb4');$db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
try{
    $stmt=$db->prepare('SELECT '.cb_mt_sql_cas().' sec FROM (SELECT ? cas_pripravy,? cas_pripr_v) c CROSS JOIN (SELECT ? nazev) s');$n=0;
    $prepared='2026-11-16 12:10:00';
    $cases=[[null,'delivered',null,null],[-1,'delivered',null,null],[0,'delivered',null,null],[4,'delivered',$prepared,null],[5,'delivered',null,300],[10,'delivered',$prepared,600],[5,'predobjednavka',null,300],[5,null,null,300]];
    // Kazdy storno stav se overuje s dokoncenim i bez nej; hranice 4 minut plati i pro vyrobena storna.
    foreach(['canceled','rejected','expired','not_accepted','cancel_accepted'] as $state){$cases[]=[5,$state,null,null];$cases[]=[5,$state,$prepared,300];$cases[]=[4,$state,$prepared,null];}
    foreach($cases as [$minutes,$state,$ready,$expected]){$stmt->bind_param('iss',$minutes,$ready,$state);$stmt->execute();$v=$stmt->get_result()->fetch_assoc()['sec'];if(($v===null?null:(int)$v)!==$expected)throw new RuntimeException('Chybny MT pripad '.($n+1));$n++;}$stmt->close();
    // Nezavisly SELECT musi dat stejny pocet a prumer jako hromadny historicky vypocet.
    $days=cb_mt_dny($db,1,'2026-11-01','2026-11-16');
    $rows=$db->query("SELECT c.report,ROUND(AVG(c.cas_pripravy)*60) avg_sec,COUNT(*) n FROM objednavky_restia o JOIN obj_casy c ON c.id_obj=o.id_obj LEFT JOIN cis_obj_stav s ON s.id_stav=o.id_stav WHERE o.id_pob=1 AND c.report>='2026-11-01' AND c.report<'2026-11-16' AND c.cas_pripravy>4 AND NOT (COALESCE(s.nazev,'') IN ('canceled','rejected','expired','not_accepted','cancel_accepted') AND c.cas_pripr_v IS NULL) GROUP BY c.report")->fetch_all(MYSQLI_ASSOC);
    foreach($rows as $r){$v=$days[$r['report'].':1'];if($v['average']!==(int)$r['avg_sec']||$v['count']!==(int)$r['n'])throw new RuntimeException('Neshoda denniho vypoctu');$n++;}
    // Rozdily reportu i Kontrola trzeb ctou tento SQL pocet pro vahy ulozenych dennich MT.
    $weights=$db->query("SELECT r.datum_reportu,".cb_mt_sql_pocet()." pocet FROM reporty_is r WHERE r.platny=1 AND r.id_pob=1 AND r.datum_reportu>='2026-11-01' AND r.datum_reportu<'2026-11-16'")->fetch_all(MYSQLI_ASSOC);
    foreach($weights as $r){if((int)$r['pocet']!==($days[$r['datum_reportu'].':1']['count']??0))throw new RuntimeException('Neshoda vah mesicniho MT');$n++;}
    echo 'OK: '.$n.' kontrol cooking MT, pouze čtení.'.PHP_EOL;
}finally{$db->rollback();}
