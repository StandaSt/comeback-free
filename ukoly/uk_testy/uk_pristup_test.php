<?php
/* Izolovane overeni skutecne objektove autorizace bez DB a bez session jineho uzivatele. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
class mysqli{}
/** Tento regresni scenar overuje puvodni schema pred rucnim prechodem na Co-Tym. */
function uk_tym_schema($db): bool{return false;}
class Result{public int $num_rows;public function __construct(private array $r){$this->num_rows=count($r);}public function get_result(){return $this;}public function fetch_all($mode=null){return $this->r;}}
define('MYSQLI_ASSOC',1);
function uk_identita($db,$user){if($user===99)throw new DomainException('Neaktivní osoba');$order=[1=>1,2=>3,3=>4,4=>3,5=>6,6=>3][$user];return ['id_person'=>$user,'level'=>['id'=>$order,'poradi'=>$order]];}
function uk_ma_pravo($db,$u,$r){return $u!==99;}
function uk_pusobnost($db,$v,$t){return $v===1||(($v===4)===($t===4));}
function cb_hr_funkce_osoby($db,$u){return ['zarazeni'=>in_array($u,[1,2,4,6],true)?'manazerske':'provozni'];}
function uk_email_pristup($db,$user,$account){return $user===2&&$account===12;}
function uk_sql($db,$sql,$params=[]){return new Result(str_contains($sql,'uk_pravidlo')?[['zdroj'=>3,'cil'=>4,'akce'=>'kontrolovat'],['zdroj'=>3,'cil'=>4,'akce'=>'predat']]:[]);}
$path=dirname(__DIR__).'/uk_lib/uk_prava.php';$s=file_get_contents($path);$s=preg_replace('~require_once\s+__DIR__\s*\.\s*[\'\"][^\'\"]+[\'\"]\s*;~','',$s);eval(preg_replace('~^<\?php~','',$s));
$db=new mysqli();$n=0;
function verify($ok,$name){global $n;$n++;if(!$ok)throw new RuntimeException('SELHALO '.$name);echo 'OK '.$name."\n";}
$t=['id'=>1,'zadavatel'=>3,'odpovedny'=>5,'resitel'=>5,'soukrome'=>1,'zdroj_typ'=>null];
verify(!uk_muze_videt($db,1,$t),'Ani nejvyssi level nevidi soukromy ukol jine osoby');
verify(uk_muze_videt($db,3,$t),'Autor vidi vlastni soukromy zaznam');
$t['soukrome']=0;
verify(uk_muze_videt($db,2,$t),'Manazer vidi nizsi level ve stejne pusobnosti');
verify(!uk_muze_videt($db,4,$t),'Manazer z jine oblasti neziska pristup');
$t['zadavatel']=2;$t['odpovedny']=2;$t['resitel']=2;
verify(!uk_muze_videt($db,5,$t),'Nizsi level nevidi cizi vyssi zadani');
verify(uk_muze_videt($db,6,$t),'Rovnocenny manazer ve stejne oblasti vidi pracovni zaznam');
$t['zdroj_typ']='email';$t['zdroj_data']='{"account":12}';
verify(!uk_muze_videt($db,1,$t),'Vyssi level neobejde pristup ke schrance');
verify(uk_muze_videt($db,2,$t),'Pristupny e-mail zustava pristupny resiteli');
verify(uk_zastupce($db,2,3),'Vyssi level zastoupi pouze s povolenym vztahem');
verify(!uk_zastupce($db,6,2),'Stejny level neni automaticky zastupcem');
verify(!uk_vztah($db,4,3,'predat'),'Pravo levelu nerozsiri oblast HR');
echo 'Celkem '.$n." kontrol pristupu; zadna DB nebyla otevrena.\n";
