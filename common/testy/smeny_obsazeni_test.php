<?php
declare(strict_types=1);
/* Ověřuje přístup k obsazení podle vlastního uloženého plánu, přednost zveřejněného IS týdne, filtry a menu. Volba --db provede pouze SELECT nad CTE s fiktivními daty v lokální DB. */
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../../smeny/sm_lib/sm_verejne.php';
require_once __DIR__.'/../../smeny/sm_lib/sm_verejne_filtry.php';
require_once __DIR__.'/../../smeny/sm_lib/sm_verejne_prehled.php';
require_once __DIR__.'/../../smeny/sm_lib/sm_pages.php';
$broad=false;
$checks=0;
/** Izolovane pravo vedeni nema vazbu na skutecnou prihlasenou session. */
function cb_smeny_planovani_vidi(): bool { return $GLOBALS['broad']; }
function cb_smeny_planovani_edituje(): bool { return false; }
/** Testovaci transport vykona skutecny dotaz funkce nad CTE, bez zapisu nebo pristupu k produkci. */
function cb_smeny_planovani_sql(mysqli $db,string $sql,string $types='',array $params=[]): mysqli_stmt
{
    $stmt=$db->prepare($GLOBALS['fixture'].$sql);
    $stmt->bind_param($types,...$params);
    $stmt->execute();
    return $stmt;
}
/** Chyba oznaci konkretni hranici pristupu. */
function over(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
/** Minimalni radek verejneho zdroje pro overeni celeho rendereru a filtru. */
function sm_radek(int $id,int $person,int $branch,string $day,int $slot=1): array
{
    return ['id_smeny_smena'=>$id,'id_person'=>$person,'id_pob'=>$branch,'datum'=>$day,
        'id_slot'=>$slot,'slot'=>'Pozice '.$slot,'pobocka'=>'Pobočka '.$branch,'pracovnik'=>'Osoba '.$person,
        'zacatek'=>$day.' 10:00:00','konec'=>$day.' 18:00:00','cas_od'=>'10:00','cas_do'=>'18:00'];
}
$own=[sm_radek(1,10,1,'2026-11-30'),sm_radek(2,10,2,'2026-12-01',2)];
$rows=array_merge($own,[sm_radek(3,20,1,'2026-11-30',2),sm_radek(4,30,1,'2026-11-30',6),
    sm_radek(5,40,1,'2026-12-01'),sm_radek(6,50,3,'2026-11-30'),sm_radek(7,60,2,'2026-12-01'),
    sm_radek(8,70,2,'2026-11-30')]);
$view=cb_smeny_verejne_prehled($rows,$own,[],[],10,false);
over(array_column($view['days']['2026-11-30'],'id_person')===[10,20,30],'Cely den na prvni pobocce vcetne jinych slotu');
over(!isset($view['days']['2026-12-01']),'Jiny den na prvni pobocce se nezobrazi');
$view=cb_smeny_verejne_prehled($rows,$own,[],['sm_f'=>['pobocka'=>2]],10,false);
over(array_column($view['days']['2026-12-01'],'id_person')===[60,10],'Druha pobocka jen ve vlastni den');
over(!isset($view['days']['2026-11-30']),'Vlastni den jine pobocky neopravnuje pondeli na druhe');
foreach ([['sm_f'=>['pobocka'=>3,'den'=>2,'jmeno'=>'Osoba 40'],'id_person'=>40],
    ['sm_f'=>['pobocka'=>[3],'den'=>[2],'jmeno'=>['Osoba 50']], 'sm_zob_pob'=>3],
    ['sm_zob_pob'=>3,'interni'=>0,'person'=>50]] as $query) {
    $view=cb_smeny_verejne_prehled($rows,$own,[],$query,10,false);
    $ids=array_merge(...array_values($view['days']?:[[]]));
    over(array_intersect([40,50,70],array_column($ids,'id_person'))===[],'URL a podstrcena pole nerozsiri pristup');
}
$view=cb_smeny_verejne_prehled($rows,$own,[3=>['nazev'=>'Pobočka 3']],['sm_f'=>['pobocka'=>3]],10,false);
over(array_column($view['days']['2026-11-30'],'id_person')===[50],'Vedeni zachova sirsi pobocku bez vlastni smeny');
$view=cb_smeny_verejne_prehled($rows,$own,[],['sm_f'=>['moje'=>1]],10,false);
over(count($view['days'])===2 && count($view['days']['2026-11-30'])===1,'Pouze me smeny neobsahuje kolegy ani duplicity');
$view=cb_smeny_verejne_prehled($rows,[],[],[],10,false);
over($view['days']===[],'Bez vlastni smeny neni zadne obsazeni');
$pages=array_column(cb_smeny_pages(),'page');
over(in_array('naplanovane_smeny',$pages,true),'Prehled v menu i bez403');
over(!in_array('planovani_smen',$pages,true),'Prehled neprida pravo do planovace');

if (in_array('--db',$argv,true)) {
    require __DIR__.'/../config/secrets.php';
    $cfg=$SECRETS['db']['local'];
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli('127.0.0.1',$cfg['user'],$cfg['pass'],$cfg['name'],3308);
    $db->set_charset('utf8mb4');
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    // CTE zastini vsechny tabulky dotazu. Starsi verze, pracovni kopie i nocni smeny jsou pouze SELECT hodnoty.
    $fixture="WITH smeny_rozpis AS (
        SELECT 1 id_smeny_rozpis,'2026-11-30' tyden_od,1 id_pob,2 zverejnena_verze
        UNION ALL SELECT 2,'2026-11-30',2,2 UNION ALL SELECT 3,'2026-11-30',3,2
        UNION ALL SELECT 4,'2026-11-30',4,NULL UNION ALL SELECT 5,'2026-11-30',5,1
    ), smeny_smena AS (
        SELECT 101 id_smeny_smena,1 id_smeny_rozpis,2 verze,10 id_person,1 id_slot,'2026-11-30 10:00:00' zacatek,'2026-11-30 14:00:00' konec
        UNION ALL SELECT 102,1,2,20,2,'2026-11-30 08:00:00','2026-11-30 12:00:00'
        UNION ALL SELECT 103,1,2,30,6,'2026-11-30 20:00:00','2026-11-30 23:00:00'
        UNION ALL SELECT 104,1,2,40,2,'2026-12-01 10:00:00','2026-12-01 14:00:00'
        UNION ALL SELECT 105,3,2,50,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
        UNION ALL SELECT 106,2,2,10,2,'2026-12-01 10:00:00','2026-12-01 14:00:00'
        UNION ALL SELECT 107,2,2,60,1,'2026-12-01 20:00:00','2026-12-01 23:00:00'
        UNION ALL SELECT 108,1,1,70,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
        UNION ALL SELECT 109,1,3,80,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
        UNION ALL SELECT 110,1,3,11,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
        UNION ALL SELECT 111,1,1,12,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
        UNION ALL SELECT 112,1,2,90,2,'2026-12-01 02:00:00','2026-12-01 04:00:00'
        UNION ALL SELECT 113,4,1,211,1,'2026-11-30 10:00:00','2026-11-30 14:00:00'
    ), smeny_plan AS (
        SELECT '2026-11-30' start_day,'2026-11-30' datum,4 id_pob,1210 id_user,1 id_slot,'10:00:00' cas_od,'17:00:00' cas_do,1 zdroj
        UNION ALL SELECT '2026-11-30','2026-11-30',4,1220,2,'18:00:00','02:00:00',1
        UNION ALL SELECT '2026-11-30','2026-12-01',4,1230,1,'10:00:00','17:00:00',1
        UNION ALL SELECT '2026-11-30','2026-11-30',1,11,1,'10:00:00','17:00:00',1
        UNION ALL SELECT '2026-11-30','2026-11-30',5,1240,1,'10:00:00','17:00:00',1
    ), hr_person AS (SELECT DISTINCT id_person,id_person id_user FROM smeny_smena
        UNION ALL SELECT 210,1210 UNION ALL SELECT 220,1220 UNION ALL SELECT 230,1230 UNION ALL SELECT 240,1240),
    pobocka AS (SELECT 1 id_pob,'Pobočka 1' nazev UNION ALL SELECT 2,'Pobočka 2' UNION ALL SELECT 3,'Pobočka 3'
        UNION ALL SELECT 4,'Pobočka 4' UNION ALL SELECT 5,'Pobočka 5'),
    cis_slot AS (SELECT 1 id_slot,'Pizzař' slot UNION ALL SELECT 2,'Kurýr' UNION ALL SELECT 6,'Zdobič'),
    hr_osobni_udaje AS (SELECT id_person,id_person id_osobni_udaje,1 platny,'Jméno' jmeno,CONCAT('Osoba ',id_person) prijmeni,'' druhe_jmeno,'' titul_za FROM hr_person) ";
    try {
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',10,[]);
        $ids=array_map('intval',array_column($actual,'id_smeny_smena')); sort($ids);
        over($ids===[101,102,103,106,107,112],'SQL: vsechny pozice a nesoubezne smeny, vice pobocek, zadne cizi dny/verze');
        foreach ([20,30,90] as $person) {
            $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',$person,[]);
            $ids=array_map('intval',array_column($actual,'id_smeny_smena')); sort($ids);
            over($ids===[101,102,103,112],'SQL: kuryr, zdobic i nocni smena povoli stejny provozni den');
        }
        foreach ([11,12,999] as $person) over(cb_smeny_verejne_obsazeni($db,'2026-11-30',$person,[])===[],'SQL: jen pracovni, odebrana nebo chybejici smena nic nepovoli');
        over(cb_smeny_verejne_obsazeni($db,'2026-12-07',10,[])===[],'SQL: jiny tyden bez vlastni smeny');
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',10,[3=>['nazev'=>'Pobočka 3']]);
        over(!in_array(50,array_map('intval',array_column($actual,'id_person')),true),'SQL: bez403 nelze podstrcit sirsi pobocky');
        $broad=true;
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',10,[3=>['nazev'=>'Pobočka 3']]);
        over(in_array(50,array_map('intval',array_column($actual,'id_person')),true),'SQL: vedeni vidi sirsi pobocku i vlastni smeny mimo ni');
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',999,[1=>['nazev'=>'Pobočka 1']]);
        over(in_array(40,array_map('intval',array_column($actual,'id_person')),true),'SQL: vedeni vidi take dny bez vlastni smeny');
        // Stejný dotaz musí obsloužit starý uložený plán bez API a bez zvláštní pobočky či data.
        $broad=false;
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',210,[]);
        over(array_map('intval',array_column($actual,'id_person'))===[210,220],'SQL: vlastní stará směna povolí kolegy jen v témže dni');
        over((new DateTimeImmutable($actual[1]['konec']))->format('Y-m-d H:i:s')==='2026-12-01 02:00:00','SQL: stará noční směna zachová datum konce');
        $own=cb_smeny_verejne_smeny($db,'2026-11-30',210,[],false);
        over(count($own)===1 && (int)$own[0]['zdroj']===1 && $own[0]['id_smeny_smena']===null,'SQL: Mé směny čtou starý plán pod HR osobou, nikoli odlišným ID účtu');
        over(cb_smeny_verejne_osobni_pobocky($db,210,'2026-11-30','2026-12-07',false)===[4=>'Pobočka 4'],'SQL: starý plán doplní vlastní pobočku filtru');
        over(cb_smeny_verejne_smeny($db,'2026-11-30',11,[],false)===[],'SQL: zveřejněný týden IS potlačí staré směny celé pobočky');
        over(cb_smeny_verejne_smeny($db,'2026-11-30',240,[],false)===[],'SQL: i prázdná zveřejněná verze IS potlačí starý plán');
        over(cb_smeny_verejne_smeny($db,'2026-11-30',211,[],false)===[],'SQL: pracovní interní kopie se nezveřejní místo uloženého plánu');
        over(cb_smeny_verejne_obsazeni($db,'2026-11-30',999,[])===[],'SQL: uložený plán nezpřístupní obsazení člověku bez vlastní směny');
        $broad=true;
        $actual=cb_smeny_verejne_obsazeni($db,'2026-11-30',999,[4=>['nazev'=>'Pobočka 4'],5=>['nazev'=>'Pobočka 5']]);
        over(array_map('intval',array_column($actual,'id_person'))===[210,220,230],'SQL: vedení čte celý starý týden, ale ne plán nahrazený prázdnou publikací');
    } finally { $db->rollback(); $db->close(); }
}
echo 'OK: '.$checks." kontrol\n";
