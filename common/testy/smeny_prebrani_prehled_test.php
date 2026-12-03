<?php
declare(strict_types=1);
/* Izolovaně porovná skutečné HTML Mé směny a Naplánované směny při vlastním a přebraném přihlášení, také nad starým uloženým plánem. Fiktivní DB dovoluje pouze SELECT; síť ani databázi nepoužívá. */
if (PHP_SAPI !== 'cli') exit;

/** Načte skutečné funkce bez bootstrapu aplikace a jeho vedlejších účinků. */
function sm_test_funkce(string $file, array $names): void
{
    $tokens=token_get_all(file_get_contents($file)); $loaded=[];
    for ($i=0;$i<count($tokens);$i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0]!==T_FUNCTION) continue;
        $j=$i+1; while (is_array($tokens[$j]) && $tokens[$j][0]===T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || !in_array($tokens[$j][1],$names,true)) continue;
        $loaded[]=$tokens[$j][1]; $code=''; $depth=0; $opened=false;
        for (;$i<count($tokens);$i++) {
            $t=$tokens[$i]; $code.=is_array($t)?$t[1]:$t;
            if ($t==='{') { $depth++; $opened=true; }
            if ($t==='}' && --$depth===0 && $opened) break;
        }
        eval($code);
    }
    if (array_diff($names,$loaded)) throw new RuntimeException('Chybí testovaná funkce.');
}
/** Každá kontrola pojmenuje konkrétní záruku. */
function sm_over(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['checks']++;
}
/** Spojení se nikdy neotevře; pokus o jiný příkaz než SELECT okamžitě selže. */
class SmTestDb extends mysqli
{
    public function __construct() {}
    public function prepare(string $query): mysqli_stmt|false
    {
        if (!str_starts_with(ltrim($query),'SELECT')) throw new RuntimeException('Zakázaný zápis v testu.');
        return new SmTestStmt($query);
    }
}
/** Výsledek drží pouze fiktivní řádky v paměti. */
class SmTestResult extends mysqli_result
{
    private int $index=0;
    public function __construct(private array $rows) {}
    public function fetch_assoc(): array|null|false { return $this->rows[$this->index++]??null; }
    public function fetch_all(int $mode=MYSQLI_NUM): array { return $this->rows; }
}
/** Připravený dotaz ověřuje parametry skutečných funkcí a vrací jednoznačně odlišená data uživatelů. */
class SmTestStmt extends mysqli_stmt
{
    private array $params=[];
    public function __construct(private string $sql) {}
    public function bind_param(string $types,mixed &...$vars): bool { $this->params=&$vars; return true; }
    public function execute(?array $params=null): bool { return true; }
    public function close(): true { return true; }
    public function get_result(): mysqli_result|false
    {
        $p=$this->params; $sql=$this->sql;
        if (str_contains($sql,'SELECT id_person FROM hr_person')) {
            $person=$GLOBALS['people'][(int)$p[0]]??0;
            return new SmTestResult($person>0?[['id_person'=>$person]]:[]);
        }
        if (str_contains($sql,'SELECT smeny_styl')) return new SmTestResult([['smeny_styl'=>$GLOBALS['styles'][(int)$p[0]]??1]]);
        if (str_contains($sql,'FROM smeny_oznameni')) {
            $person=(int)(count($p)===2?$p[1]:$p[0]);
            $rows=array_values(array_filter($GLOBALS['notices'],static fn($r)=>(int)$r['id_person']===$person
                && (count($p)!==2 || (int)$r['id_smeny_oznameni']===(int)$p[0])));
            return new SmTestResult($rows);
        }
        if (str_contains($sql,'SELECT DISTINCT v.id_pob')) {
            $rows=[];
            foreach ($GLOBALS['shifts'] as $r) if ($r['id_person']===(int)$p[0] && $r['start_day']>=$p[1] && $r['start_day']<=$p[2])
                $rows[$r['id_pob']]=['id_pob'=>$r['id_pob'],'nazev'=>$r['pobocka']];
            return new SmTestResult(array_values($rows));
        }
        if (str_contains($sql,'WHERE v.start_day=?')) {
            $rows=[]; $own=[];
            foreach ($GLOBALS['shifts'] as $r) if ($r['start_day']===$p[0] && $r['id_person']===(int)($p[1]??0)) $own[$r['id_pob']][$r['datum']]=true;
            foreach ($GLOBALS['shifts'] as $r) {
                if ($r['start_day']!==$p[0]) continue;
                $allowed=str_contains($sql,'EXISTS (')
                    ? isset($own[$r['id_pob']][$r['datum']]) || (str_contains($sql,'v.id_pob IN (4) OR') && $r['id_pob']===4)
                    : $r['id_person']===(int)$p[1];
                if ($allowed) $rows[]=$r;
            }
            return new SmTestResult($rows);
        }
        throw new RuntimeException('Neznámý testovací SELECT: '.$sql);
    }
}
/** Transport skutečných čtecích funkcí nikdy nepoužije živé spojení. */
function cb_smeny_planovani_sql(mysqli $db,string $sql,string $types='',array $params=[]): mysqli_stmt
{
    $stmt=$db->prepare($sql); $stmt->bind_param($types,...$params); $stmt->execute(); return $stmt;
}
/** Závislosti čtení mají stejná data pro skutečného i přebraného uživatele. */
function db(): mysqli { return $GLOBALS['testDb']; }
/** Oba způsoby přihlášení používají stejné kalendářní týdny. */
function cb_smeny_planovani_tydny(): array { return $GLOBALS['weeks']; }
/** Oprávnění vedení pochází z aktuálního testovaného profilu. */
function cb_smeny_planovani_vidi(): bool { return !empty($_SESSION['prava'][403]); }
/** Vedení má jednu další pobočku mimo vlastní směnu. */
function cb_smeny_sablony_pobocky(mysqli $db): array { return cb_smeny_planovani_vidi()?[4=>['nazev'=>'Pobočka 4']]:[]; }
/** Manažerská větev dovoluje ověřit širší rozsah bez MAIN. */
function cb_hr_funkce_osoby(mysqli $db,int $person): array { return ['zarazeni'=>'manazerske']; }
/** Nabídka obsahuje více profesí, nikoli jen pizzaře. */
function cb_smeny_sloty_ciselnik(mysqli $db): array { return [1=>'Pizzař',2=>'Kurýr',6=>'Zdobič']; }
/** Oba osobní přehledy musí používat společný DB zdroj včetně uloženého starého plánu. */
function cb_smeny_verejny_zdroj_sql(bool $internal=false): string
{
    if ($internal) throw new RuntimeException('Osobní přehled nesmí vynechat uložený starý plán.');
    return 'SELECT * FROM fiktivni_zverejnene_smeny';
}
/** SQL popisek nevyžaduje čtení skutečných osobních údajů. */
function cb_osoba_jmeno_sql(string $id,bool $surname=false): string { return "'Jméno'"; }
/** Fiktivní název se používá jen při rozpoznání SELECT v testu. */
function cb_osoby_zdroj_sql(): string { return 'hr_osobni_udaje'; }
/** Stav akceptace dovoluje porovnat také viditelné štítky řádků. */
function cb_smeny_souhlasy_doplnit(mysqli $db,array &$rows): void
{
    foreach ($rows as &$r) if (($r['zdroj']??2)===2) $r['souhlas']=['potvrzeno'=>true,'text'=>'Souhlas bez výhrad'];
}
/** Předchozí zápisové akce nesmějí ovlivnit porovnání stránky. */
function cb_smeny_sablony_flash_nacist(): ?array { return null; }
/** Modál vykreslí i existující ovládání potvrzení bez jeho spuštění. */
function cb_smeny_souhlasy_schema(mysqli $db): bool { return true; }
/** Testovací oznámení má denní směnu bez přechodu přes půlnoc. */
function cb_smeny_souhlasy_den(array $s): string { return substr($s['zacatek'],0,10); }
/** Vstup nesmí předat zobrazovanou osobu zápisovému potvrzení. */
function cb_smeny_verejne_potvrdit(mysqli $db,int $person): void { $GLOBALS['replyPerson']=$person; }
/** Stejné formátování a odkazy u obou identit dovolují porovnat celý výstup včetně modálu. */
function h(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
/** Odkazy obou zobrazení mají totožný lokální kořen. */
function cb_root_url(string $path): string { return '/'.$path; }
/** Fiktivní token nepochází ze skutečné session a nic neautorizuje. */
function cb_crf_token(): string { return 'fiktivni-crf'; }
/** Formátovací závislost nepřidává rozdíl mezi oběma identitami. */
function cb_format(string $type,mixed $v): string { return (string)$v; }

$checks=0; $testDb=new SmTestDb();
$base=__DIR__.'/../../smeny/';
sm_test_funkce(__DIR__.'/../lib/prebrani_prav.php',['cb_prebrani_prav_profil']);
sm_test_funkce($base.'sm_lib/sm_sablony_kontext.php',['cb_smeny_sablony_id_person']);
sm_test_funkce($base.'sm_lib/sm_planovani_pravo.php',['cb_smeny_planovani_rozsah_osoba']);
sm_test_funkce($base.'sm_lib/sm_styl.php',['cb_smeny_styl_hodnota','cb_smeny_styl_trida','cb_smeny_styl_nacist']);
sm_test_funkce($base.'sm_lib/sm_verejne.php',['cb_smeny_verejne_smeny','cb_smeny_verejne_obsazeni','cb_smeny_verejne_osobni_pobocky','cb_smeny_verejne_oznameni','cb_smeny_oznameni_text']);
sm_test_funkce($base.'sm_lib/sm_oznameni_detail.php',['cb_smeny_oznameni_detail','cb_smeny_oznameni_dny']);
require $base.'sm_lib/sm_verejne_filtry.php';
require $base.'sm_lib/sm_verejne_prehled.php';
$entry=file_get_contents($base.'smeny.php');
$styleStart=strpos($entry,'$smPublicProfile =');
$styleCode=substr($entry,$styleStart,strpos($entry,'// Čtecí přehledy',$styleStart)-$styleStart);
$publicStart=strpos($entry,"if (in_array(\$smPage, ['me_smeny','naplanovane_smeny'], true))");
$publicCode=substr($entry,$publicStart,strpos($entry,'// Historie má vlastní',$publicStart)-$publicStart);
$people=[1=>101,566=>766,600=>0]; $styles=[1=>1,566=>2,600=>1];
$weeks=[];
foreach (['2026-11-30','2026-12-07'] as $date) {
    $start=new DateTimeImmutable($date); $days=[];
    foreach (['Pondělí','Úterý','Středa','Čtvrtek','Pátek','Sobota','Neděle'] as $i=>$name) {
        $d=$start->modify('+'.$i.' days'); $days[]=['date'=>$d->format('Y-m-d'),'date_label'=>$d->format('j. n. Y'),'name'=>$name];
    }
    $weeks[]=['start_day'=>$date,'start'=>$start,'end'=>$start->modify('+6 days'),'days'=>$days];
}
/** Odlišné osoby, pobočky a dny odhalí přimíchání adminových dat i únik mimo vlastní den. */
function sm_test_smena(int $id,int $person,int $branch,string $day,string $week,int $slot=1): array
{
    return ['id_smeny_smena'=>$id,'id_person'=>$person,'id_pob'=>$branch,'datum'=>$day,'start_day'=>$week,
        'id_slot'=>$slot,'slot'=>[1=>'Pizzař',2=>'Kurýr',6=>'Zdobič'][$slot],'pobocka'=>'Pobočka '.$branch,
        'pracovnik'=>'Osoba '.$person,'zacatek'=>$day.' 10:00:00','konec'=>$day.' 18:00:00','cas_od'=>'10:00','cas_do'=>'18:00'];
}
$shifts=[sm_test_smena(1,766,3,'2026-12-01','2026-11-30'),sm_test_smena(2,20,3,'2026-12-01','2026-11-30',2),
    sm_test_smena(3,30,3,'2026-12-02','2026-11-30'),sm_test_smena(4,40,4,'2026-12-01','2026-11-30'),
    sm_test_smena(5,101,8,'2026-12-01','2026-11-30'),sm_test_smena(6,766,5,'2026-12-08','2026-12-07',6)];
$notices=[['id_smeny_oznameni'=>90,'id_person'=>766,'pobocka'=>'Pobočka 3','jmeno'=>'Zdrojový uživatel','verze'=>2,'typ'=>'tyden',
    'obsah'=>json_encode(['tyden_od'=>'2026-11-30','smeny'=>[['zacatek'=>'2026-12-01 10:00:00','konec'=>'2026-12-01 18:00:00','pozice'=>'Pizzař']]]),
    'vyhrady_dny'=>null,'nahrazeno'=>null,'potvrzeno'=>null]];
/** Vykoná skutečné bloky vstupu a skutečnou stránku i její vnořené šablony. */
function sm_test_render(bool $borrow,string $page,array $query=[],bool $management=false,int $source=566): array
{
    $_SESSION=['login_ok'=>true,'cb_user'=>['id_user'=>$borrow?1:$source],'prava'=>$management?[403=>1]:[]];
    if ($borrow) $_SESSION['cb_prebrani_prav']=['id_user_zdroj'=>$source];
    $_SERVER['REQUEST_METHOD']='GET'; $_GET=$query; $_POST=[];
    $smPage=$page; $GLOBALS['replyPerson']=null;
    eval($GLOBALS['styleCode']); eval($GLOBALS['publicCode']);
    ob_start(); require $GLOBALS['base'].'sm_pages/verejne_smeny.php'; $html=ob_get_clean();
    return ['html'=>$html,'person'=>$smPublicPerson,'style'=>$smStyl,'reply'=>$GLOBALS['replyPerson'],'session'=>$_SESSION];
}
foreach (['me_smeny','naplanovane_smeny'] as $page) {
    foreach ([[],['week'=>1],['sm_f'=>['pobocka'=>3,'den'=>2,'slot'=>2,'jmeno'=>'Osoba 20']],
        ['sm_f'=>['moje'=>1]],['sm_zob_pob'=>4,'id_person'=>101,'person'=>101],['oznameni'=>90],['oznameni'=>999]] as $query) {
        foreach ([false,true] as $management) {
            $own=sm_test_render(false,$page,$query,$management);
            $borrowed=sm_test_render(true,$page,$query,$management);
            sm_over($own['html']===$borrowed['html'],$page.': stejné celé HTML včetně filtrů a oznámení');
            sm_over($borrowed['person']===766 && $borrowed['style']===2,'Přebraná HR osoba a její vzhled, nikoli ID admina');
            sm_over($borrowed['session']['cb_user']['id_user']===1,'Skutečný přihlášený účet se nemění');
            if ($page==='me_smeny') sm_over($borrowed['reply']===101,'Potvrzování zůstává u skutečně přihlášené osoby');
        }
    }
}
$view=sm_test_render(true,'naplanovane_smeny');
sm_over(str_contains($view['html'],'Osoba 20') && !str_contains($view['html'],'Osoba 30') && !str_contains($view['html'],'Osoba 101'),'Kolegové pouze ve vlastním dni; žádné adminovy směny');
sm_over(!str_contains($view['html'],'Osoba 40'),'Běžný pracovník neuvidí další pobočku');
$view=sm_test_render(true,'naplanovane_smeny',['sm_f'=>['pobocka'=>4]],true);
sm_over(str_contains($view['html'],'Osoba 40'),'Vedení zachová širší přístup bez vlastní směny');
$view=sm_test_render(true,'me_smeny',['oznameni'=>90]);
sm_over(str_contains($view['html'],'Zdrojový uživatel') && str_contains($view['html'],'smeny_oznameni_modal'),'Zobrazí se vlastní detail oznámení přebrané osoby');
$view=sm_test_render(true,'naplanovane_smeny',[],false,600);
sm_over($view['person']===0 && !str_contains($view['html'],'Pobočka 8'),'Chybějící osoba nepoužije admina jako náhradu');
$_SESSION=['login_ok'=>true,'cb_user'=>['id_user'=>566],'cb_prebrani_prav'=>['id_user_zdroj'=>1]];
sm_over(cb_prebrani_prav_profil()===null,'Cizí účet nemůže převzít práva podstrčeným profilem');
$_SESSION=['login_ok'=>true,'cb_user'=>['id_user'=>1],'cb_prebrani_prav'=>['id_user_zdroj'=>566]];
$_SERVER['REQUEST_METHOD']='GET'; $_GET=['id_user_zdroj'=>1,'id_person'=>101];
$smPage='prehled'; eval($styleCode);
sm_over($smPublicProfile===null && $smStyl===1,'Ostatní stránky Směn zachovají dosavadní vlastní vzhled');

// Staré řádky nemají ID interní směny ani souhlas; oba renderery je musí zobrazit bez předstírání akceptace.
$shifts=[sm_test_smena(1,766,3,'2026-12-01','2026-11-30'),sm_test_smena(2,20,3,'2026-12-01','2026-11-30',2),
    sm_test_smena(3,30,3,'2026-12-02','2026-11-30')];
foreach ($shifts as &$shift) { $shift['zdroj']=1; $shift['id_smeny_smena']=null; }
unset($shift);
$notices=[];
foreach (['me_smeny','naplanovane_smeny'] as $page) {
    $own=sm_test_render(false,$page);
    $borrowed=sm_test_render(true,$page,['interni'=>1]);
    sm_over($own['html']===$borrowed['html'],$page.': starý plán i přebraná identita fungují také se starým parametrem interni=1');
    sm_over(str_contains($own['html'],'10:00–18:00') && str_contains($own['html'],'Neověřeno'),'Uložená směna se zobrazí bez smyšleného souhlasu');
    sm_over(!str_contains($own['html'],'Osoba 30'),'Stará vlastní směna nezpřístupní kolegy jiného dne');
    if ($page==='naplanovane_smeny') sm_over(str_contains($own['html'],'Osoba 20'),'Kolega ze starého plánu je vidět v oprávněném dni');
}
echo 'OK: '.$checks." kontrol\n";
