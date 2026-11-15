<?php
/* Regresni testy HR zdroje levelu, skupinovych prijemcu, eskalaci a kalendare bez skutecne DB. */
declare(strict_types=1);
/** HR a puvodni kalendar se zde overuji bez aktivovane migrace Co-Tymu. */
function uk_tym_schema($db): bool{return false;}
if(PHP_SAPI!=='cli')exit;
if(extension_loaded('mysqli'))throw new RuntimeException('Spustte PHP s -n, aby test nepouzil skutecne DB spojeni.');
class mysqli{}
define('MYSQLI_ASSOC',1);
class UkHrResult
{
    public function __construct(private array $rows){}
    public function get_result(): self{return $this;}
    public function fetch_assoc(): ?array{return $this->rows[0]??null;}
    public function fetch_all(int $mode): array{return $this->rows;}
}
// Ucty a osoby maji umyslne rozdilna ID; role Admin neni manazerska funkce.
$persons=[
    11=>['id_person'=>101,'id_user'=>11,'id_firma'=>1],
    12=>['id_person'=>102,'id_user'=>12,'id_firma'=>1],
    13=>['id_person'=>103,'id_user'=>13,'id_firma'=>1],
    14=>['id_person'=>104,'id_user'=>14,'id_firma'=>1],
    15=>['id_person'=>105,'id_user'=>15,'id_firma'=>2],
];
$levels=[3=>1,5=>2,7=>3,9=>2];
$functionRoles=[101=>3,102=>5,103=>5,104=>7,105=>5];
$managers=[101=>true,102=>false,103=>true,104=>false,105=>false];
$main=[101=>[],102=>[10],103=>[],104=>[20],105=>[10]];
$places=[101=>[10,20],102=>[10,20],103=>[20],104=>[20],105=>[10]];
$rights=[];foreach($persons as $id=>$p)$rights[$id]=['prava'=>[500=>1,501=>1,507=>1],'prava_stav'=>[500=>1,501=>1,507=>1]];
$abilities=[['level_id'=>1,'akce'=>'kalendar'],['level_id'=>2,'akce'=>'kalendar'],['level_id'=>1,'akce'=>'zadat']];
function cb_db_prava_cti($db,$user){return $GLOBALS['rights'][$user];}
function cb_db_user_role_data($db,$person,$actual=false){return [([101=>1,102=>1,103=>3,104=>2,105=>9][$person])=>'Testovaci role'];}
function cb_hr_funkce_osoby($db,$person){$role=$GLOBALS['functionRoles'][$person];return $role===null?null:['id_role'=>$role,'zarazeni'=>($GLOBALS['managers'][$person]??false)?'manazerske':'provozni'];}
function cb_firemni_pristup_firmy($db,$user){return [1];}
function cb_hr_main_ids($db,$person){return $GLOBALS['main'][$person]??[];}
function cb_hr_mista_sql(){return 'hr_test_mista';}
function cb_hr_ucinne_sql($alias){return $alias.'.platny=1';}
function uk_pripraveno($db){return true;}
function db(){return $GLOBALS['db'];}
function uk_sql($db,$sql,$params=[])
{
    global $persons,$levels,$abilities,$places;
    if(str_contains($sql,'FROM hr_person WHERE id_user='))return new UkHrResult(isset($persons[$params[0]])?[$persons[$params[0]]]:[]);
    if(str_contains($sql,'SELECT DISTINCT id_user FROM hr_person'))return new UkHrResult(array_map(static fn($id)=>['id_user'=>$id],array_keys($persons)));
    if(str_contains($sql,'FROM uk_level l JOIN')){
        if(str_contains($sql,'hr_pristupovy_profil'))throw new RuntimeException('Level nesmi cist technicky profil uctu.');
        $ids=array_filter(array_map(static fn($role)=>$levels[$role]??null,$params));
        $id=$ids?min($ids):null;return new UkHrResult($id?[['id'=>$id,'poradi'=>$id]]:[]);
    }
    if(str_contains($sql,'FROM uk_level_schopnost'))return new UkHrResult($abilities);
    if(str_contains($sql,'SELECT DISTINCT t.id_pob'))return new UkHrResult(array_map(static fn($b)=>['id_pob'=>$b],$places[$params[0]]??[]));
    if(str_contains($sql,'FROM uk_pravidlo'))return new UkHrResult([['zdroj'=>1,'cil'=>2,'akce'=>'zadat']]);
    if(str_contains($sql,'SELECT poradi FROM uk_level'))return new UkHrResult([['poradi'=>$params[0]]]);
    if(str_contains($sql,'SELECT id FROM uk_level'))return new UkHrResult($params[0]>1?[['id'=>1]]:[]);
    throw new RuntimeException('Neocekavany SQL v izolovanem testu.');
}
// Nacitame produkcni funkce, nahrazene jsou pouze jejich externi zdroje dat.
function uk_test_load(string $file): void
{
    $source=file_get_contents(dirname(__DIR__).'/uk_lib/'.$file);
    $source=preg_replace('~require_once\s+__DIR__\s*\.\s*[\'\"][^\'\"]+[\'\"]\s*;~','',$source);
    eval(preg_replace('~^<\?php~','',$source));
}
uk_test_load('uk_identita.php');uk_test_load('uk_pusobnost.php');uk_test_load('uk_prava.php');uk_test_load('uk_pages.php');uk_test_load('uk_prijemci.php');uk_test_load('uk_eskalace.php');
$n=0;
function verify(bool $ok,string $name): void
{
    global $n;$n++;if(!$ok)throw new RuntimeException('SELHALO '.$name);echo 'OK '.$name."\n";
}
$db=new mysqli();
verify(uk_identita($db,11)['level']['id']===1,'Level Admin uctu vychazi z pracovni skupiny aktualni HR funkce');
verify(uk_identita($db,11)['pracovni_role']===[3],'HR funkce se nesjednoti s technickou roli Admin');
verify(uk_muze_kalendar($db,11),'Kalendar povolen schopnosti bez rezervovaneho prava');
verify(!uk_muze_kalendar($db,14),'Level bez schopnosti kalendar neotevre');
$rights[14]['prava'][506]=1;$rights[14]['prava_stav'][506]=1;$db=new mysqli();
verify(!uk_muze_kalendar($db,14),'Rezervovane pravo neobejde vypnutou schopnost');
$rights[11]['prava_stav'][506]=0;$db=new mysqli();
verify(uk_muze_kalendar($db,11),'Neaktivni rezervovane pravo neblokuje kalendar');
unset($rights[11]['prava'][500]);$db=new mysqli();
verify(!uk_muze_kalendar($db,11),'Schopnost neobejde zakaz vstupu do modulu');
$rights[11]['prava'][500]=1;$db=new mysqli();
verify(uk_pusobnost($db,11,12)&&uk_pusobnost($db,11,14),'HR manazer pokryva vice pobocek svych oblasti');
verify(uk_pusobnost($db,11,13),'HR manazer vidi manazera v prekryvajici se oblasti');
verify(!uk_pusobnost($db,12,14),'Vypomoc nerozsiri MAIN pracovnika na jinou pobocku');
verify(!uk_pusobnost($db,12,13),'Role Admin neobejde HR pusobnost');
verify(!uk_pusobnost($db,14,12),'Role top management neobejde HR pusobnost');
verify(!uk_pusobnost($db,13,12),'Manazer mimo MAIN pracovnika neziska pristup pres jeho vypomoc');
verify(uk_pusobnost($db,12,11),'Pracovnik dosahne na manazera pokryvajiciho jeho MAIN');
verify(!uk_pusobnost($db,11,15),'HR oblast neobejde firemni rozsah');
verify(uk_vztah($db,11,12,'zadat'),'Povoleny levelovy vztah v HR pusobnosti zustava funkcni');
verify(!uk_vztah($db,11,12,'predat'),'HR manazer neobejde zakaz predavani v matici');
$levels[3]=null;$db=new mysqli();
verify(uk_pusobnost($db,11,14),'HR manazerske zarazeni nezavisi na obsazeni levelu');
verify(!uk_muze_kalendar($db,11),'Chybejici level nema automaticky povoleny kalendar');
verify(!uk_vztah($db,11,12,'zadat'),'Chybejici level neobejde hierarchii zadavani');
$levels[3]=1;$db=new mysqli();
verify(uk_clenove_levelu($db,1)===[11],'Spolecna fronta zahrne HR manazera s odlisnym profilem uctu');
verify(uk_prijemci($db,12,['role_prijemci'=>[3]])===[11],'Hromadny vyber pracovni skupiny pouziva HR funkci');
verify(uk_prijemci($db,12,['level_prijemci'=>[1]])===[11],'Hromadny vyber levelu souhlasi s identitou');
verify(uk_prijemci($db,12,['role_prijemci'=>[1]])===[],'Technicky Admin neni pracovni skupinou cloveka s jinou HR funkci');
verify(uk_prijemci($db,14,['level_prijemci'=>[2]])===[13],'Skupinovy vyber zachova HR pusobnost');
verify(uk_vyssi_level($db,12)===[11],'Eskalace najde manazera podle HR levelu i s profilem Admin');
$functionRoles[105]=null;$db=new mysqli();
verify(uk_identita($db,15)['pracovni_role']===[9]&&uk_identita($db,15)['level']['id']===2,'Osoba bez evidovane funkce zachova skupinu sveho HR profilu');
$functionRoles[105]=88;$db=new mysqli();
verify(uk_identita($db,15)['level']===null,'Nemapovana HR funkce neprevezme jiny level z profilu uctu');
$functionRoles[105]=5;$db=new mysqli();
$_SESSION=['login_ok'=>true,'cb_user'=>['id_user'=>11],'prava'=>[500=>1,507=>1]];
verify(in_array('kalendar',array_column(cb_ukoly_pages(),'page'),true),'Skutecne menu nabizi kalendar bez rezervovaneho prava v session');
$_SESSION['cb_user']['id_user']=14;
verify(!in_array('kalendar',array_column(cb_ukoly_pages(),'page'),true),'Skutecne menu skryje kalendar pri zakazane schopnosti');
$_SESSION['cb_user']['id_user']=11;$_SESSION['cb_prebrani_prav']=['id_user_zdroj'=>12];
verify(!in_array('kalendar',array_column(cb_ukoly_pages(),'page'),true),'Prebrana prava neobejdou ochranu modulu');
echo 'Celkem '.$n." kontrol; zadna skutecna DB nebyla otevrena.\n";
