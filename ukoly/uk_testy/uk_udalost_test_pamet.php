<?php
/* Pametovy adapter izolovanych testu udalosti; nikdy nesmi otevrit skutecnou databazi. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&PHP_SAPI!=='cli-server')exit;
if(extension_loaded('mysqli'))throw new RuntimeException('Test spustte s php -n a mbstring, bez mysqli.');
class mysqli
{
    public array $events=[],$targets=[],$exceptions=[],$reactions=[],$history=[],$notifications=[],$personal=[],$globals=[],$jobs=[];
    public int $insert_id=0;public bool $extended=true,$failAudit=false;private array $snapshot=[];
    public function begin_transaction(): void{$this->snapshot=[$this->events,$this->targets,$this->exceptions,$this->reactions,$this->history,$this->notifications,$this->insert_id,$this->personal];}
    public function commit(): void{}
    public function rollback(): void{[$this->events,$this->targets,$this->exceptions,$this->reactions,$this->history,$this->notifications,$this->insert_id,$this->personal]=$this->snapshot;}
}
class UkEventResult
{
    public int $num_rows;
    public function __construct(private array $rows=[]){$this->num_rows=count($rows);}
    public function get_result(): self{return $this;}
    public function fetch_assoc(): ?array{return $this->rows[0]??null;}
    public function fetch_all(int $mode): array{return $this->rows;}
}
define('MYSQLI_ASSOC',1);
function uk_kalendar_schema($db): bool{return $db->extended;}
function uk_muze_kalendar($db,$user): bool{return $user>0&&$user!==99;}
function uk_ma_pravo($db,$user,$right): bool{return $user!==99;}
function uk_vztah($db,$user,$target,$action): bool{return $target!==98;}
function uk_prijemci($db,$user,$d): array{return array_values(array_unique(array_map('intval',(array)($d['prijemci']??[]))));}
function uk_pracovni_dohled($db,$user,$target): bool{return $user===1;}
function uk_notifikace($db,$task,$users,$key,$title,$text,$event=null): void{$db->notifications[]=[$users,$key,$title,$text];}
function uk_sql($db,string $sql,array $p=[]): UkEventResult
{
    if(str_starts_with($sql,'SELECT')){
        if(str_contains($sql,'FROM hr_person p WHERE p.id_user'))return new UkEventResult([['jmeno'=>'Účastník #'.$p[0]]]);
        if(str_contains($sql,'FROM uk_nastaveni'))return new UkEventResult([['id'=>1]]);
        if(str_contains($sql,'FROM uk_udalost WHERE autor='))return new UkEventResult(array_values(array_filter($db->events,static fn($e)=>$e['autor']===$p[0]&&$e['klient_id']===$p[1])));
        if(str_contains($sql,'FROM uk_udalost WHERE id='))return new UkEventResult(isset($db->events[$p[0]])?[$db->events[$p[0]]]:[]);
        if(str_contains($sql,'FROM uk_udalost_ucastnik')){
            $rows=$db->targets[$p[0]]??[];if(isset($p[1]))$rows=array_values(array_filter($rows,static fn($r)=>$r['uzivatel']===$p[1]));return new UkEventResult($rows);
        }
        if(str_contains($sql,'FROM uk_udalost_vyjimka'))return new UkEventResult(array_values($db->exceptions[$p[0]]??[]));
        if(str_contains($sql,'FROM uk_udalost_reakce'))return new UkEventResult(array_values(array_filter($db->reactions,static fn($r)=>$r['udalost']===$p[0]&&$r['vyskyt']===$p[1]&&$r['otisk']===$p[2])));
        if(str_contains($sql,'FROM uk_udalost_preference'))return new UkEventResult($p?($db->personal[$p[0].':'.$p[1]]??[]):array_merge([], ...array_values($db->personal)));
        if(str_contains($sql,'FROM uk_udalost'))return new UkEventResult(array_values($db->events));
        if(str_contains($sql,'FROM uk_preference'))return new UkEventResult($p?($db->globals[$p[0]]??[]):array_merge([], ...array_values($db->globals)));
        if(str_contains($sql,'FROM uk_zadani'))return new UkEventResult();
        if(str_contains($sql,'FROM cis_role'))return new UkEventResult([['id_role'=>3,'role'=>'Manager']]);
        if(str_contains($sql,'FROM uk_level'))return new UkEventResult([['id'=>2,'nazev'=>'Level 2']]);
    }
    elseif(str_starts_with($sql,'INSERT IGNORE INTO uk_upozorneni')){
        $db->jobs[$p[0]]=array_combine(['klic','uzivatel','udalost','nadpis','obsah','vyskyt','otisk'],$p);
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost(')){
        $id=++$db->insert_id;$db->events[$id]=array_combine(['autor','nazev','popis','zacatek','konec','soukrome','klient_id'],$p)+['id'=>$id,'opakovani'=>null,'celodenni'=>0,'predstih_minut'=>null,'verze'=>1,'zruseno'=>0];
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost_preference')){
        foreach(array_slice($p,2) as $user)if(isset($db->personal[$p[1].':'.$user]))$db->personal[$p[0].':'.$user]=[['udalost'=>$p[0],'uzivatel'=>$user,'predstih_minut'=>$db->personal[$p[1].':'.$user][0]['predstih_minut']]];
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost_ucastnik')){
        $db->targets[$p[0]][]=['udalost'=>$p[0],'uzivatel'=>$p[1],'reakce'=>'ceka','poznamka'=>null];
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost_historie')){
        if($db->failAudit)throw new RuntimeException('Simulovane selhani auditu');$db->history[]=$p;
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost_vyjimka')){
        $db->exceptions[$p[0]][$p[1]]=['udalost'=>$p[0],'vyskyt'=>$p[1],'data'=>$p[2],'zruseno'=>$p[3]];
    }elseif(str_starts_with($sql,'INSERT INTO uk_udalost_reakce')){
        $db->reactions[$p[0].':'.$p[1].':'.$p[2]]=array_combine(['udalost','vyskyt','uzivatel','otisk','reakce','poznamka'],$p);
    }elseif(str_starts_with($sql,'UPDATE uk_udalost SET opakovani=?,celodenni=')){
        [$rule,$all,$lead,$id]=$p;$db->events[$id]=array_replace($db->events[$id],['opakovani'=>$rule,'celodenni'=>$all,'predstih_minut'=>$lead]);
    }elseif(str_starts_with($sql,'UPDATE uk_udalost SET nazev=')){
        $id=$p[8];$db->events[$id]=array_replace($db->events[$id],array_combine(['nazev','popis','zacatek','konec','soukrome','opakovani','celodenni','predstih_minut'],array_slice($p,0,8)));$db->events[$id]['verze']++;
    }elseif(str_starts_with($sql,'UPDATE uk_udalost SET opakovani=?,zruseno=')){
        [$rule,$cancel,$id]=$p;$db->events[$id]['opakovani']=$rule;$db->events[$id]['zruseno']=$cancel;$db->events[$id]['verze']++;
    }elseif(str_starts_with($sql,'UPDATE uk_udalost SET zruseno=1')){
        $db->events[$p[0]]['zruseno']=1;$db->events[$p[0]]['verze']++;
    }elseif(str_starts_with($sql,'UPDATE uk_udalost SET verze='))$db->events[$p[0]]['verze']++;
    elseif(str_starts_with($sql,'DELETE FROM uk_udalost_vyjimka'))unset($db->exceptions[$p[0]]);
    elseif(str_starts_with($sql,'DELETE FROM uk_udalost_ucastnik'))unset($db->targets[$p[0]]);
    else throw new RuntimeException('Test nezna SQL: '.$sql);
    return new UkEventResult();
}
function uk_event_load(string $file): void
{
    $s=file_get_contents(dirname(__DIR__).'/uk_lib/'.$file);$s=preg_replace('~require_once[^;]+;~','',$s);eval(preg_replace('~^<\?php~','',$s));
}
uk_event_load('uk_stavy.php');uk_event_load('uk_udalost_opakovani.php');uk_event_load('uk_udalost_nacist.php');uk_event_load('uk_udalost_zadani.php');uk_event_load('uk_udalost.php');uk_event_load('uk_udalost_upravit.php');
