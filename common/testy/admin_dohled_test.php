<?php
declare(strict_types=1);
/* Ověřuje právo 108, filtry a ochranu tajemství; s --local také skutečné SELECT dotazy výhradně v místní READ ONLY transakci. */
require __DIR__.'/../../administrace/admin_lib/admin_dohled.php';
$rights=[100=>true,108=>true];
function cb_pravo_ma(int $id): bool { global $rights; return $rights[$id]??false; }
function cb_root_url(string $path): string { return '/comeback/'.$path; }
function h($value): string { return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8'); }
$count=0;
/** Selhání očekávání musí ukončit test s nenulovým návratovým kódem. */
function dh_check(bool $ok,string $why): void { global $count; if(!$ok)throw new RuntimeException($why);$count++; }
$_SESSION['prava_stav']=[108=>true];
dh_check(cb_dohled_povolen(),'Právo 108 povolí dohled.');
unset($_SESSION['prava_stav'][108]);
dh_check(!cb_dohled_povolen(),'Neevidované právo nesmí propustit data.');
$_SESSION['prava_stav'][108]=true; $rights[108]=false;
ob_start(); require __DIR__.'/../../administrace/admin_pages/admin_dohled_page.php'; $denied=ob_get_clean();
dh_check(http_response_code()===403 && str_contains($denied,'108'),'Přímé otevření bez 108 se odmítne ještě před DB.');
require __DIR__.'/../../administrace/admin_db/admin_dohled_db.php';
try { cb_dohled_dotaz(new mysqli(),'SELECT 1'); throw new RuntimeException('Chybí ochrana DB.'); }
catch(RuntimeException $e) { dh_check(str_contains($e->getMessage(),'108'),'Datová vrstva hlídá stejné právo.'); }
$rights[108]=true; $rights[100]=false;
dh_check(!cb_dohled_povolen(),'Stále platí přístup do Administrace.'); $rights[100]=true;
require __DIR__.'/../../administrace/admin_lib/admin_menu_data.php';
dh_check(in_array('dohled_problemu',array_column(cb_administrace_menu_data()['items'],'page'),true),'Menu s 108 obsahuje dohled.');
$rights[108]=false;
dh_check(!in_array('dohled_problemu',array_column(cb_administrace_menu_data()['items'],'page'),true),'Menu bez 108 dohled neobsahuje.'); $rights[108]=true;
$f=cb_dohled_filtry(['dh_q'=>['x'],'dh_typ'=>'SQL','dh_stav'=>'DROP','dh_strana'=>'-1']);
dh_check($f['q']==='' && $f['typ']==='' && $f['stav']==='' && $f['strana']===1,'Parametry přijímají jen povolené hodnoty.');
foreach([['dh_od'=>'2026-02-30'],['dh_od'=>'2026-11-18','dh_do'=>'2026-11-17']] as $bad){
    try{cb_dohled_filtry($bad);throw new RuntimeException('Chybné datum prošlo.');}
    catch(InvalidArgumentException $e){dh_check(true,'Datum odmítnuto.');}
}
$secret='password=abc123 token=xyz cookie=secret https://example.cz/?token=foo '.str_repeat('a',64);
$safe=cb_dohled_text($secret);
foreach(['abc123','xyz','secret','example.cz',str_repeat('a',64)] as $value)dh_check(!str_contains($safe,$value),'Tajemství nesmí být ve výstupu: '.$value);
dh_check(str_contains(cb_dohled_text('Příjemce: user@example.cz; účel: obnova'),'user@example.cz'),'Skutečný příjemce se zachová.');
$uri=cb_dohled_url(cb_dohled_filtry(['dh_q'=>'a&b@example.cz']),['strana'=>2]);
dh_check(str_contains($uri,'dh_strana=2')&&str_contains($uri,'a%26b%40example.cz'),'Odkazy zachovají a zakódují hledání.');
dh_check(cb_dohled_filtry(['dh_osoba'=>1,'dh_q'=>'Jiny kontakt'])['osoba']===0,'Nové hledání zruší předchozí výběr osoby.');

// Vykreslená kategorie ukáže oba pokusy. Úspěch nového odběru nesmí skrýt předchozí HTTP 410.
$dhFilters=cb_dohled_filtry(['dh_typ'=>'notifikace','dh_druh'=>'nova_zprava']);
$pushBase=['cas'=>'2026-11-19 12:14:11','zdroj'=>'co_link','druh'=>'nova_zprava','aplikace'=>'co_link',
    'prijemce'=>7,'typ_prijemce'=>1,'jmeno'=>'Příjemce','zarizeni'=>8,'evidence'=>'spolecna','doruceni'=>10,
    'oznameni'=>4,'stav_doruceni'=>'prijato','vyprsi'=>'2026-11-19 13:14:11','dalsi_pokus'=>null,'id_zdroje'=>556];
$failed=$pushBase+['id'=>41,'stav'=>'selhalo','odber'=>158,'poradi'=>1,'http'=>410,'duvod'=>'Neplatný odběr'];
$accepted=$pushBase+['id'=>42,'stav'=>'prijato','odber'=>164,'poradi'=>2,'http'=>201,'duvod'=>'Přijato poskytovatelem.'];
$dhData=['rows'=>[$accepted,$failed],'page'=>1,'pages'=>1,'offset'=>0,'total'=>2,'more'=>false,'people'=>[],
    'selected'=>null,'missing'=>[],'technical'=>[],'pokusy'=>[10=>[]]];
ob_start();
require __DIR__.'/../../administrace/admin_includes/admin_dohled_prehled.php';
$pushHtml=ob_get_clean();
dh_check(str_contains($pushHtml,'name="dh_druh"') && str_contains($pushHtml,'value="nova_zprava"'),'Kategorie zachová filtr druhu.');
dh_check(str_contains($pushHtml,'data-dh-toggle="dh-push-spolecna-41"') && str_contains($pushHtml,'data-dh-toggle="dh-push-spolecna-42"'),
    'Dva pokusy mají dva samostatné řádky a ovladače detailu.');
dh_check(str_contains($pushHtml,'HTTP 410') && str_contains($pushHtml,'HTTP 201') && str_contains($pushHtml,'Odběr 164'),
    'Vykreslený přehled zachová selhání i úspěch s verzí odběru.');

if(in_array('--local',$argv,true)) {
    require __DIR__.'/../config/secrets.php';
    $c=$SECRETS['db']['local'];
    $db=new mysqli('127.0.0.1',$c['user'],$c['pass'],$c['name'],3308); $db->set_charset('utf8mb4');
    $db->query('START TRANSACTION READ ONLY');
    try {
        require_once __DIR__.'/../../administrace/admin_db/admin_dohled_notifikace_db.php';
        $pushFilter=cb_dohled_filtry(['dh_typ'=>'notifikace','dh_od'=>'2026-11-01','dh_do'=>'2026-11-19']);
        $legacyPush=cb_dohled_notifikace_nacist($db,$pushFilter);
        dh_check($legacyPush['total']>=count($legacyPush['rows']),'Skutečný čtecí dotaz funguje se starší evidencí.');
        $failedPush=cb_dohled_notifikace_nacist($db,array_replace($pushFilter,['stav'=>'chyba']));
        foreach ($failedPush['rows'] as $row) {
            dh_check(in_array($row['stav'],['selhalo','neodeslano','starsi_selhani','nezjisteno','selhalo_smtp'],true),
                'Filtr chyby vybírá konkrétní neúspěšné pokusy.');
        }
        $f=cb_dohled_filtry(['dh_od'=>'2026-11-01','dh_do'=>'2026-11-17']);
        $all=cb_dohled_nacist($db,$f);
        dh_check(count($all['rows'])===50 && $all['more'],'Skutečný dotaz stránkuje po 50.');
        dh_check($all['missing']===[],'Ověřené místní schéma obsahuje očekávané zdroje.');
        $next=cb_dohled_nacist($db,array_replace($f,['strana'=>2]));
        dh_check(!array_intersect(array_column($all['rows'],'id'),array_column($next['rows'],'id')),'Stránky se nesmí překrývat.');
        foreach(array_keys(cb_dohled_kategorie()) as $category){
            $data=cb_dohled_nacist($db,array_replace($f,['typ'=>$category]));
            foreach($data['rows'] as $row)dh_check($category===''||($category==='chyby'?$row['has_error']:in_array($category,$row['categories'],true)),'Kategorie musí odpovídat akci nebo některému kroku v jejím detailu.');
        }
        foreach(['ok','chyba','ceka','info'] as $state){
            $data=cb_dohled_nacist($db,array_replace($f,['stav'=>$state]));
            foreach($data['rows'] as $row)dh_check($row['stav']===$state,'Filtr výsledku odpovídá.');
        }
        $data=cb_dohled_nacist($db,array_replace($f,['q'=>'Roth']));
        dh_check(count($data['people'])>0,'Hledání podle jména vrací skutečné osoby.');
        $person=$data['people'][0];
        $emails=cb_dohled_osoby($db,$person['email'],cb_dohled_tabulky($db));
        dh_check(in_array($person['id_user'],array_column($emails,'id_user')),'Hledání podle e-mailu vrátí účet.');
        $only=cb_dohled_nacist($db,array_replace($f,['osoba'=>(int)$person['id_user']]));
        foreach($only['rows'] as $row)dh_check((int)$row['autor']===(int)$person['id_user']||(int)$row['osoba']===(int)$person['id_user'],'Výběr osoby nesmí zobrazit jiné účty.');
        $none=cb_dohled_nacist($db,array_replace($f,['q'=>"' OR 1=1 -- nobody@example.invalid"]));
        dh_check($none['rows']===[] && $none['people']===[],'Hledání je skutečně parametrizované.');
        foreach(['2026-03-29 00:30:00','2026-03-29 01:30:00','2026-10-25 00:30:00','2026-10-25 01:30:00'] as $utc){
            $sql=str_replace('c.cas_udalosti',"'$utc'",cb_dohled_utc_sql('2026-01-01','2026-12-31'));
            $converted=$db->query('SELECT '.$sql.' cas')->fetch_assoc()['cas'];
            $expected=(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Prague'))->format('Y-m-d H:i:s');
            dh_check($converted===$expected,'Převod UTC odpovídá i během změny letního času.');
        }
        $dhFilters=$f; $dhData=$all;
        ob_start();require __DIR__.'/../../administrace/admin_includes/admin_dohled_prehled.php';$html=ob_get_clean();
        dh_check(!str_contains($html,'method="post"') && str_contains($html,'method="get"'),'Pohled obsahuje pouze čtecí formulář.');
    } finally {$db->rollback();$db->close();}
}
echo 'OK: '.$count.' kontrol dohledu'.(in_array('--local',$argv,true)?' včetně místních READ ONLY dotazů':'').'.'.PHP_EOL;
