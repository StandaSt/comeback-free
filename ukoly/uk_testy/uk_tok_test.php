<?php
/* Izolovane scenare skutecnych aplikacnich funkci; pametovy adapter neotevira zadnou DB. Spoustet php -n s mbstring. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
class mysqli {
    public array $t=[],$offers=[],$history=[],$notifications=[];private array $snapshot=[];
    public function begin_transaction(){ $this->snapshot=[$this->t,$this->offers,$this->history,$this->notifications]; }
    public function commit(){}
    public function rollback(){[$this->t,$this->offers,$this->history,$this->notifications]=$this->snapshot;}
}
class UkResult {
    public int $num_rows;public function __construct(private array $rows){$this->num_rows=count($rows);}
    public function get_result(){return $this;}public function fetch_assoc(){return array_shift($this->rows);}
    public function fetch_all($mode=null){return $this->rows;}
}
define('MYSQLI_ASSOC',1);
$root=dirname(__DIR__).'/';
// Importuje produkcni funkce s nahrazenymi hranicemi DB a autentizace, nikoli kopii jejich logiky.
function loadService(string $file): void {
    $s=file_get_contents($file);$s=preg_replace('~require_once\s+__DIR__\s*\.\s*[\'\"][^\'\"]+[\'\"]\s*;~','',$s);
    $s=preg_replace('~^<\?php~','',$s);eval($s);
}
function uk_ukol_nacist(mysqli $db,int $id,bool $lock=false){return $db->t['id']===$id?$db->t:null;}
function uk_vyzaduj_viditelnost($db,$user,$t){if($user===99)throw new DomainException('Zakázáno.');}
function uk_ma_pravo($db,$user,$right){return $user!==99;}
function uk_schopnost($db,$user,$action){return $user!==99;}
function uk_zastupce($db,$user,$author){return $user===$author;}
function uk_vztah($db,$user,$target,$action){return $target!==99;}
function uk_vyssi_level($db,$user){return [1];}
function uk_vyssi_nez_level($db,$level,$user){return [1];}
function uk_historii_vlozit($db,$id,$user,$action,$text='',$data=[]){if($text==='SIMULOVANE_SELHANI')throw new RuntimeException('Audit selhal.');$db->history[]=[$user,$action,$text,$data];}
function uk_notifikace($db,$id,$users,$key,$title,$text){$db->notifications[]=[$users,$key];}
function uk_sql(mysqli $db,string $sql,array $p=[]){
    if(str_starts_with($sql,'SELECT')){
        $rows=array_values($db->offers);
        if(str_contains($sql,'prijemce=?'))$rows=isset($db->offers[$p[1]])?[$db->offers[$p[1]]]:[];
        if(str_contains($sql,"reakce='ceka'"))$rows=array_values(array_filter($rows,fn($r)=>$r['reakce']==='ceka'));
        if(str_contains($sql,"reakce<>'uzavrena'"))$rows=array_values(array_filter($rows,fn($r)=>$r['reakce']!=='uzavrena'));
        if(str_contains($sql,'COUNT(*)'))$rows=[['n'=>count($rows)]];
        return new UkResult($rows);
    }
    if(str_starts_with($sql,'UPDATE uk_zadani')){
        $set=explode(' WHERE ',explode(' SET ',$sql,2)[1],2)[0];$i=0;
        foreach(explode(',',$set) as $pair){[$key,$value]=array_map('trim',explode('=',$pair,2));
            if($value==='?')$db->t[$key]=$p[$i++];
            elseif($value==='NOW()')$db->t[$key]=date('Y-m-d H:i:s');
            elseif($value==='NULL')$db->t[$key]=null;
            elseif(str_contains($value,'+1'))$db->t[$key]++;
            else $db->t[$key]=trim($value,"'");
        }
    }elseif(str_starts_with($sql,'UPDATE uk_nabidka')){
        if(str_contains($sql,'IF(prijemce')){foreach($db->offers as $u=>&$o)$o['reakce']=$u===$p[0]?'prijal':'uzavrena';unset($o);}
        elseif(str_contains($sql,'SET reakce=?')){$db->offers[$p[3]]['reakce']=$p[0];$db->offers[$p[3]]['duvod']=$p[1];}
        else{foreach($db->offers as &$o)$o['reakce']=str_contains($sql,"reakce='ceka'")?'ceka':'uzavrena';unset($o);}
    }elseif(str_starts_with($sql,'INSERT INTO uk_nabidka'))$db->offers[$p[1]]=['zadani'=>$p[0],'prijemce'=>$p[1],'reakce'=>'ceka','precteno'=>null,'duvod'=>null];
    else throw new RuntimeException('Neocekavane SQL testu: '.$sql);
    return new UkResult([]);
}
foreach(['uk_stavy','uk_transakce','uk_prijeti','uk_neprijeti','uk_predani','uk_odebrani','uk_hotovo','uk_uzavreni'] as $service)loadService($root.'uk_lib/'.$service.'.php');
date_default_timezone_set('Europe/Prague');
$db=new mysqli();$checks=0;
function check(bool $test,string $name): void{global $checks;$checks++;if(!$test)throw new RuntimeException('SELHALO: '.$name);echo 'OK '.$name."\n";}
function resetTask(mysqli $db): void{$db->t=['id'=>10,'typ'=>'ukol','nazev'=>'Zajistit servis','popis'=>'Podklady','zadavatel'=>1,'odpovedny'=>1,'resitel'=>null,'stav'=>'nabidnuto','termin'=>'2026-11-20 12:00:00','soukrome'=>0,'zdroj_typ'=>null,'verze'=>1,'nabidnuto'=>'2026-11-01 10:00:00','kolo'=>1,'fronta_level'=>null];$db->offers=[2=>['zadani'=>10,'prijemce'=>2,'reakce'=>'ceka','duvod'=>null,'precteno'=>null]];$db->history=[];$db->notifications=[];}
function command(mysqli $db,array $d=[]): array{return ['id'=>10,'verze'=>$db->t['verze']]+$d;}
function denied(callable $fn,string $name): void{try{$fn();}catch(DomainException){check(true,$name);return;}throw new RuntimeException('Neodmitnuto: '.$name);}
resetTask($db);uk_prijeti($db,2,command($db));check($db->t['odpovedny']===2&&$db->t['resitel']===2,'Prijeti prenese odpovednost');
denied(fn()=>uk_prijeti($db,3,['id'=>10,'verze'=>1]),'Stare okno neprepise prijeti');
uk_predani($db,2,command($db,['prijemce'=>3,'duvod'=>'Předávám kolegovi']));check($db->t['odpovedny']===2&&$db->t['resitel']===2,'Predavajici odpovida do prijeti');
check($db->t['nabidnuto']!=='2026-11-01 10:00:00','Jiny prijemce resetuje lhutu');
uk_prijeti($db,3,command($db));check($db->t['odpovedny']===3,'Nastupce prevzal odpovednost');
uk_hotovo($db,3,command($db,['duvod'=>'Opraveno']));check($db->t['stav']==='hotovo','Hotovo neni uzavreno');
denied(fn()=>uk_uzavreni($db,3,command($db,['akce'=>'uzavrit'])),'Resitel nesmi potvrdit kontrolu');
uk_uzavreni($db,1,command($db,['akce'=>'vratit','duvod'=>'Doplnit doklad']));check($db->t['stav']==='resi'&&$db->t['odpovedny']===3,'Vraceni zachova resitele');
uk_odebrani($db,1,command($db,['duvod'=>'Vyřeším sám']));check($db->t['odpovedny']===1&&$db->t['resitel']===1,'Odebrani okamzite prevezme odpovednost');
uk_hotovo($db,1,command($db,['duvod'=>'Hotovo']));uk_uzavreni($db,1,command($db,['akce'=>'uzavrit']));check($db->t['stav']==='uzavreno','Zadavatel potvrdi uzavreni');
resetTask($db);uk_neprijeti($db,2,command($db,['duvod'=>'Chybí podklady','akce'=>'doplnit_pozadavek']));check($db->t['odpovedny']===1&&$db->t['resitel']===null&&$db->t['stav']==='namitka','Chybejici podklady vrati dalsi krok zadavateli');
uk_predani($db,1,command($db,['prijemce'=>2,'duvod'=>'Doplněno']));check($db->t['nabidnuto']==='2026-11-01 10:00:00','Doplneni stejnemu prijemci neresetuje lhutu');
denied(fn()=>uk_neprijeti($db,2,command($db,['duvod'=>''])),'Odmitnuti vyzaduje vysvetleni');
$before=serialize([$db->t,$db->offers,$db->history]);try{uk_neprijeti($db,2,command($db,['duvod'=>'SIMULOVANE_SELHANI']));}catch(RuntimeException){}check($before===serialize([$db->t,$db->offers,$db->history]),'Selhani historie vrati cely stav');
resetTask($db);denied(fn()=>uk_predani($db,1,command($db,['prijemce'=>99,'duvod'=>'Test'])),'Zakazany vztah levelu se nevykona');
check(uk_datum('2026-11-10T10:00')==='2026-11-10 10:00:00','Ceske datum a cas');
denied(fn()=>uk_datum('2026-02-30T10:00'),'Neplatny den se neznormalizuje');
resetTask($db);uk_prijeti($db,2,command($db));uk_predani($db,2,command($db,['prijemce'=>3,'duvod'=>'Prosím kolegu']));
uk_hotovo($db,2,command($db,['duvod'=>'Podařilo se dokončit ještě před převzetím kolegou']));
check($db->t['stav']==='hotovo'&&$db->t['odpovedny']===2,'Puvodni resitel muze dokoncit pred prijetim nastupce');
denied(fn()=>uk_prijeti($db,3,command($db)),'Dokonceni zrusi nabidku dalsimu prijemci');
resetTask($db);$db->t['fronta_level']=null;uk_prijeti($db,2,command($db));uk_predani($db,2,command($db,['prijemce'=>3,'duvod'=>'Kolega']));
uk_neprijeti($db,3,command($db,['duvod'=>'Nemohu převzít']));
check($db->offers[2]['reakce']==='uzavrena'&&$db->offers[3]['reakce']==='odmita','Odmitnuti jednotlivce nereaktivuje historicke prijemce');
resetTask($db);$db->t['fronta_level']=2;$db->offers[3]=['zadani'=>10,'prijemce'=>3,'reakce'=>'ceka','precteno'=>null,'duvod'=>null];
uk_neprijeti($db,2,command($db,['duvod'=>'Nemám podklady']));uk_neprijeti($db,3,command($db,['duvod'=>'Nemám kapacitu']));
check($db->t['kolo']===2&&$db->offers[2]['reakce']==='ceka'&&$db->offers[3]['reakce']==='ceka','Odmitnuti cele fronty otevre nove kolo vedeni');
echo 'Celkem '.$checks." kontrol; zadna skutecna DB nebyla otevrena.\n";
