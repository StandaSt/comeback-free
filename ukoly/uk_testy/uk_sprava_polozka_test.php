<?php
/* Izolovane scenare jednopolozkove spravy; pametovy adapter nikdy neotevre skutecnou databazi. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
if(extension_loaded('mysqli'))exit("Spouštějte php -n s rozšířením mbstring.\n");
class mysqli {
    public array $levels=[['id'=>'1','poradi'=>'1'],['id'=>'2','poradi'=>'2']],$names=[1=>'Level 1',2=>'Level 2'],$roles=['2:3'=>1],$abilities=['2:hotovo'=>1],$rules=['1:2:predat'=>1],$settings=['limit_hodin'=>24,'vedeni_level'=>2],$audit=[];
    public int $insert_id=3;public bool $fail=false;private array $snapshot=[];
    public function begin_transaction(){$this->snapshot=[$this->levels,$this->names,$this->roles,$this->abilities,$this->rules,$this->settings,$this->audit];}
    public function commit(){}public function rollback(){[$this->levels,$this->names,$this->roles,$this->abilities,$this->rules,$this->settings,$this->audit]=$this->snapshot;}
}
class Result{public int $num_rows;public function __construct(private array $rows=[]){$this->num_rows=count($rows);}public function get_result(){return $this;}public function fetch_all($m=null){return $this->rows;}public function fetch_assoc(){return array_shift($this->rows);}}
define('MYSQLI_ASSOC',1);
function uk_ma_pravo($db,$user,$right){return $user===1&&$right===507;}
function uk_sql($db,$sql,$p=[]){
    if(str_starts_with($sql,'SELECT id FROM uk_nastaveni'))return new Result([['id'=>1]]);
    if(str_starts_with($sql,'SELECT id,poradi'))return new Result($db->levels);
    if(str_contains($sql,'FROM cis_role'))return new Result($p[0]===3?[['id_role'=>3]]:[]);
    foreach(['uk_level_role'=>'roles','uk_level_schopnost'=>'abilities','uk_pravidlo'=>'rules'] as $table=>$prop){
        $key=implode(':',$p);
        if(str_contains($sql,'FROM '.$table.' WHERE')&&str_starts_with($sql,'SELECT'))return new Result(isset($db->{$prop}[$key])?[['found'=>1]]:[]);
        if(str_starts_with($sql,'INSERT INTO '.$table.'(')){$db->{$prop}[$key]=1;return new Result();}
        if(str_starts_with($sql,'DELETE FROM '.$table.' WHERE')){unset($db->{$prop}[$key]);return new Result();}
    }
    if(str_starts_with($sql,'SELECT nazev'))return new Result([['nazev'=>$db->names[$p[0]]]]);
    if(str_starts_with($sql,'SELECT limit_hodin'))return new Result([$db->settings]);
    if(str_starts_with($sql,'UPDATE uk_level SET nazev=?')){$db->names[$p[1]]=$p[0];return new Result();}
    if(str_starts_with($sql,'UPDATE uk_level SET nazev=IF')){foreach($db->levels as &$l)if((int)$l['poradi']>=$p[0]){if($db->names[(int)$l['id']]==='Level '.$l['poradi'])$db->names[(int)$l['id']]='Level '.((int)$l['poradi']+1);$l['poradi']=(string)((int)$l['poradi']+1);}unset($l);return new Result();}
    if(str_starts_with($sql,'INSERT INTO uk_level(nazev,poradi)')){$db->levels[]=['id'=>(string)$db->insert_id,'poradi'=>(string)$p[1]];$db->names[$db->insert_id]=$p[0];usort($db->levels,fn($a,$b)=>(int)$a['poradi']<=>(int)$b['poradi']);return new Result();}
    if(str_starts_with($sql,'UPDATE uk_nastaveni SET limit_hodin=')){$db->settings['limit_hodin']=$p[0];return new Result();}
    if(str_starts_with($sql,'UPDATE uk_nastaveni SET vedeni_level=')){$db->settings['vedeni_level']=$p[0];return new Result();}
    if(str_starts_with($sql,'INSERT INTO uk_sprava_historie')){if($db->fail)throw new RuntimeException('Audit selhal');$db->audit[]=$p;return new Result();}
    throw new RuntimeException('Neočekávané SQL: '.$sql);
}
// Nacitame skutecne funkce s nahrazenymi hranicemi DB a autentizace.
foreach(['uk_stavy','uk_sprava','uk_sprava_polozka'] as $name){$s=file_get_contents(__DIR__.'/../uk_lib/'.$name.'.php');$s=preg_replace('~require_once\s+__DIR__\s*\.\s*[\'\"][^\'\"]+[\'\"]\s*;~','',$s);eval(preg_replace('~^<\?php~','',$s));}
$db=new mysqli();$checks=0;
function check($test,$label){global $checks;$checks++;if(!$test)throw new RuntimeException('SELHALO '.$label);echo 'OK '.$label."\n";}
function refuse($fn,$label){try{$fn();}catch(DomainException){check(true,$label);return;}throw new RuntimeException('Neodmítnuto '.$label);}
uk_sprava_polozka($db,1,['typ'=>'role','level'=>1,'role'=>3,'puvodni'=>0,'hodnota'=>1]);
check(isset($db->roles['1:3'],$db->roles['2:3']),'Jedna role neprepise jiny level');
check(isset($db->abilities['2:hotovo'],$db->rules['1:2:predat']),'Role neprepise schopnosti ani pravidla');
$count=count($db->audit);uk_sprava_polozka($db,1,['typ'=>'role','level'=>1,'role'=>3,'puvodni'=>0,'hodnota'=>1]);check(count($db->audit)===$count,'Opakovany cil nepridava dalsi audit');
uk_sprava_polozka($db,1,['typ'=>'role','level'=>1,'role'=>3,'puvodni'=>1,'hodnota'=>0]);check(!isset($db->roles['1:3'])&&isset($db->roles['2:3']),'Odskrtnuti odebere jen jednu vazbu');
uk_sprava_polozka($db,1,['typ'=>'schopnost','level'=>1,'akce'=>'prijmout','puvodni'=>0,'hodnota'=>1]);check(isset($db->abilities['1:prijmout'],$db->abilities['2:hotovo']),'Schopnost zachova ostatni schopnosti');
uk_sprava_polozka($db,1,['typ'=>'pravidlo','level'=>2,'cil'=>2,'akce'=>'pozadat','puvodni'=>0,'hodnota'=>1]);check(isset($db->rules['2:2:pozadat'],$db->rules['1:2:predat']),'Jedno pravidlo zachova ostatni vztahy');
uk_sprava_polozka($db,1,['typ'=>'limit_hodin','puvodni'=>'24','hodnota'=>48]);check($db->settings===['limit_hodin'=>48,'vedeni_level'=>2],'Limit nemeni level vedeni');
refuse(fn()=>uk_sprava_polozka($db,1,['typ'=>'limit_hodin','puvodni'=>24,'hodnota'=>72]),'Zastarela hodnota neprepise soubeznou zmenu');
refuse(fn()=>uk_sprava_polozka($db,2,['typ'=>'limit_hodin','puvodni'=>48,'hodnota'=>72]),'Bez prava 507 nelze zapisovat');
refuse(fn()=>uk_sprava_polozka($db,1,['typ'=>'pravidlo','level'=>2,'cil'=>99,'akce'=>'predat','puvodni'=>0,'hodnota'=>1]),'Neznamy cilovy level je odmitnut');
$before=serialize([$db->roles,$db->audit]);$db->fail=true;try{uk_sprava_polozka($db,1,['typ'=>'role','level'=>1,'role'=>3,'puvodni'=>0,'hodnota'=>1]);}catch(RuntimeException){}check($before===serialize([$db->roles,$db->audit]),'Selhani auditu vrati zmenu vazby');
$db->fail=false;$structure=hash('sha256',json_encode($db->levels,JSON_THROW_ON_ERROR));
$new=uk_sprava_polozka($db,1,['typ'=>'novy_level','hodnota'=>'Nový level','poradi'=>2,'puvodni'=>$structure]);
check($new['obnovit']&&$new['hodnota']['id']===3&&$db->names[2]==='Level 3'&&isset($db->roles['2:3']),'Vlozeni levelu zachova stabilni ID a prirazeni');
refuse(fn()=>uk_sprava_polozka($db,1,['typ'=>'novy_level','hodnota'=>'Nový level','poradi'=>2,'puvodni'=>$structure]),'Opakovane vlozeni se starym otiskem nevytvori duplicitu');
echo 'Celkem '.$checks." kontrol bez skutecne DB.\n";
