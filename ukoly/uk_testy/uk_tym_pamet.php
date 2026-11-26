<?php
/* Co-Tým: paměťové transakce, účastníci a fronta pro regresní testy bez skutečné DB. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
if(extension_loaded('mysqli'))throw new RuntimeException('Spustte s php -n bez mysqli.');
define('MYSQLI_ASSOC',1);
/** Hranice existujiciho IS v testu; produkcni cteni prav se zde nikdy nesmi pripojit k DB. */
function cb_db_prava_cti($db,$id):array{return ['prava'=>array_fill_keys([500,501,503,504,507,510,513,515],1),'prava_stav'=>array_fill_keys([500,501,503,504,507,510,513,515],1)];}
class mysqli
{
    public array $securityEvents=[],$notifications=[],$files=[];
    public array $tasks=[],$assign=[],$members=[],$history=[],$queries=[],$board=[],$invites=[],$externals=[];public int $insert_id=0,$affected_rows=1;private array $snapshot=[];
    /** Zachova vsechny pracovni zaznamy pro kontrolu skutecneho rollbacku. */
    public function begin_transaction():void{$this->snapshot=[$this->tasks,$this->assign,$this->members,$this->history,$this->invites,$this->externals,$this->securityEvents,$this->notifications];}
    public function commit():void{}
    public function rollback():void{[$this->tasks,$this->assign,$this->members,$this->history,$this->invites,$this->externals,$this->securityEvents,$this->notifications]=$this->snapshot;}
    public function prepare(string $sql):mysqli_stmt{return new mysqli_stmt($this,$sql);}
}
class mysqli_stmt
{
    private array $params=[],$rows=[];
    public function __construct(private mysqli $db,private string $sql){}
    public function bind_param(string $types,&...$params):void{$this->params=$params;}
    /** Neznamy SQL tvar test okamzite zastavi; placeholdery se overuji i u davkovych dotazu. */
    public function execute():bool
    {
        $s=$this->sql;$p=$this->params;$d=$this->db;
        if(substr_count($s,'?')!==count($p))throw new RuntimeException('Nesouhlasi pocet parametru: '.$s);
        $d->queries[]=[$s,$p];
        if(str_starts_with($s,'INSERT INTO zarizeni_historie'))$d->securityEvents[]=$p;
        elseif(str_starts_with($s,'SELECT DISTINCT COALESCE(projekt_id,id)')){$roots=[];foreach($p as $id)if(isset($d->tasks[$id])){$t=$d->tasks[$id];$roots[(int)($t['projekt_id']?:$t['id'])]=true;}foreach(array_keys($roots) as $root)$this->rows[]=['koren'=>$root];}
        elseif(str_starts_with($s,'SELECT COALESCE(projekt_id,id)')){$t=$d->tasks[$p[0]]??null;$this->rows=$t?[['koren'=>$t['projekt_id']?:$t['id']]]:[];}
        elseif(str_starts_with($s,'SELECT p.* FROM uk_pozvanka'))$this->rows=array_values(array_filter($d->invites,static fn($r)=>$r['token_hash']===$p[0]&&$r['pouzito']===null&&$r['zruseno']===null&&$r['platnost']>date('Y-m-d H:i:s')));
        elseif(str_starts_with($s,'SELECT id_user FROM user WHERE email='))$this->rows=[];
        elseif(str_starts_with($s,'INSERT INTO uk_externista(')){$id=++$d->insert_id;$d->externals[$id]=['id'=>$id,'firma_id'=>$p[0],'email'=>$p[1],'jmeno'=>$p[2],'heslo_hash'=>$p[3]];}
        elseif(str_starts_with($s,'UPDATE uk_pozvanka SET pouzito=')){foreach($d->invites as &$invite)if($invite['id']===$p[0])$invite['pouzito']='ano';unset($invite);}
        elseif(str_starts_with($s,'SELECT id FROM uk_zadani WHERE zadavatel='))$this->rows=array_values(array_filter($d->tasks,static fn($r)=>$r['zadavatel']===$p[0]&&($r['klient_id']??'')===$p[1]));
        elseif(str_starts_with($s,'SELECT id FROM uk_zadani'))$this->rows=isset($d->tasks[$p[0]])?[['id'=>$p[0]]]:[];
        elseif(str_starts_with($s,'SELECT 1 FROM uk_zadani WHERE projekt_id='))$this->rows=array_values(array_filter($d->tasks,static fn($r)=>$r['projekt_id']===$p[0]&&$r['stav']!=='uzavreno'));
        elseif(str_starts_with($s,'SELECT * FROM uk_zadani WHERE id IN'))$this->rows=array_values(array_filter($d->tasks,static fn($t)=>in_array($t['id'],$p)||in_array($t['projekt_id'],$p)));
        elseif(str_starts_with($s,'SELECT * FROM uk_zadani WHERE id=? OR'))$this->rows=array_values(array_filter($d->tasks,static fn($t)=>$t['id']===$p[0]||$t['projekt_id']===$p[1]));
        elseif(str_starts_with($s,'SELECT * FROM uk_zadani WHERE id='))$this->rows=isset($d->tasks[$p[0]])?[$d->tasks[$p[0]]]:[];
        elseif((str_starts_with($s,'SELECT p.* FROM uk_prideleni')||str_starts_with($s,'SELECT p.*,COALESCE'))){foreach($d->assign as $a){$t=$d->tasks[$a['zadani']];$this->rows[]=$a+['koren'=>(int)($t['projekt_id']?:$t['id'])];}}
        elseif((str_starts_with($s,'SELECT u.* FROM uk_ucastnik')||str_starts_with($s,'SELECT u.*,COALESCE'))){foreach($d->members as $m){foreach($d->assign as $a)if($a['id']===$m['prideleni']){$t=$d->tasks[$a['zadani']];$this->rows[]=$m+['koren'=>(int)($t['projekt_id']?:$t['id'])];}}}
        elseif(str_starts_with($s,'SELECT procenta FROM'))$this->rows=[['procenta'=>$d->tasks[$p[0]]['procenta']]];
        elseif(str_starts_with($s,'UPDATE uk_zadani SET verze='))$d->tasks[$p[0]]['verze']++;
        elseif(str_starts_with($s,'UPDATE uk_zadani SET posledni_prace='))$d->tasks[$p[0]]['posledni_prace']='2026-11-13 12:00:00';
        elseif(str_starts_with($s,'UPDATE uk_zadani SET procenta=')){[$pct,$manual,$id]=$p;$d->tasks[$id]['procenta']=$pct;$d->tasks[$id]['procenta_rucne']=$manual;}
        elseif(str_starts_with($s,'INSERT INTO uk_historie'))$d->history[]=$p;
        elseif(str_starts_with($s,'INSERT INTO uk_upozorneni')&&str_contains($s,' VALUES ')){
            // Stejný unikátní klíč jako v lokálním schématu: událost a typ i číslo příjemce.
            foreach(array_chunk($p,8) as $job){
                $row=array_combine(['klic','uzivatel','uzivatel_typ','zadani','prideleni','druh','nadpis','obsah'],$job);
                $d->notifications[$job[0].':'.$job[2].':'.$job[1]]??=$row+['odeslano'=>null];
            }
        }
        elseif(str_starts_with($s,'INSERT INTO uk_upozorneni')){} // Plánování připomínek cvičí skutečný SQL parser zvlášť.
        elseif(str_starts_with($s,'UPDATE uk_upozorneni SET odeslano=')){
            foreach($d->notifications as &$job)if($job['zadani']===$p[0]&&$job['odeslano']===null&&
                ($job['druh']==='odevzdano'||($job['prideleni']===$p[1]&&in_array($job['druh'],['odevzdana_vetev','odevzdat'],true))))$job['odeslano']='storno';
            unset($job);
        }
        elseif(str_starts_with($s,'SELECT z.id,z.typ,z.nazev'))$this->rows=$d->board;
        elseif(str_starts_with($s,'SELECT id_firma,id_firma_nadrazena FROM firma'))$this->rows=[];
        elseif(str_starts_with($s,'SELECT 1 typ,p.id_user'))$this->rows=[['typ'=>1,'id'=>2,'firma_id'=>$p[0],'jmeno'=>'Jan Novák'],['typ'=>1,'id'=>3,'firma_id'=>$p[0],'jmeno'=>'Pepa Dvořák'],['typ'=>2,'id'=>3,'firma_id'=>$p[0],'jmeno'=>'Externí dodavatel','zaklada_projekty'=>0,'zaklada_ukoly'=>0,'predava_ukoly'=>0,'resi_projekty'=>0,'resi_ukoly'=>1,'zve_lidi'=>0]];
        elseif(str_starts_with($s,'SELECT hp.id_person id,g.id_pravo')){foreach([2,3] as $id)foreach([500,501,503,504,510,513,515] as $right)$this->rows[]=['id'=>$id,'id_pravo'=>$right,'povoleno'=>1,'priorita'=>0];}
        elseif(str_starts_with($s,'SELECT * FROM uk_historie')){
            $this->rows=array_values(array_filter($d->history,static fn($r)=>is_array($r)&&isset($r['zadani'])&&(int)$r['zadani']===$p[0]));
            if(count($p)>1)$this->rows=array_values(array_filter($this->rows,static fn($r)=>in_array($r['prideleni'],array_slice($p,1),true)));
        }
        elseif(str_starts_with($s,'SELECT id,nazev,velikost,prideleni FROM uk_priloha')){
            $rows=array_filter($d->files,static fn($row)=>$row['zadani']===$p[0]&&(!str_contains($s,' AND (')||
                (in_array($row['prideleni'],array_slice($p,1),true)||($row['prideleni']===null&&str_contains($s,'prideleni IS NULL')))));
            usort($rows,static fn($a,$b)=>$b['id']<=>$a['id']);
            preg_match('/LIMIT (\d+) OFFSET (\d+)/',$s,$limit);
            $this->rows=array_slice($rows,(int)$limit[2],(int)$limit[1]);
        }
        elseif(str_starts_with($s,'SELECT p.id_user id,p.id_firma firma_id,u.email')){foreach($p as $id)$this->rows[]=['id'=>$id,'firma_id'=>1,'email'=>'interni@example.invalid'];}
        elseif(str_starts_with($s,'SELECT id,firma_id,email,zaklada_projekty')){foreach($p as $id)$this->rows[]=['id'=>$id,'firma_id'=>2,'email'=>'externi@example.invalid','zaklada_projekty'=>0,'zaklada_ukoly'=>0,'predava_ukoly'=>0,'resi_projekty'=>0,'resi_ukoly'=>1,'zve_lidi'=>0];}
        elseif(str_starts_with($s,'SELECT * FROM uk_externista WHERE firma_id='))$this->rows=$d->externals;
        elseif(str_starts_with($s,'SELECT stagnace_hodin,predstih_hodin,opakovani_hodin FROM uk_nastaveni'))$this->rows=[['stagnace_hodin'=>72,'predstih_hodin'=>24,'opakovani_hodin'=>24]];
        elseif(str_starts_with($s,'SELECT p.id_user id,')||str_starts_with($s,'SELECT id,jmeno FROM uk_externista')){$this->rows=[];foreach($p as $id)$this->rows[]=['id'=>$id,'jmeno'=>'Člen týmu '.$id,'firma_id'=>1,'email'=>'test@example.invalid'];}
        elseif(str_starts_with($s,'UPDATE uk_zadani SET nazev=')){[$name,$body,$due,$id]=$p;$d->tasks[$id]=array_replace($d->tasks[$id],['nazev'=>$name,'popis'=>$body,'termin'=>$due]);}
        elseif(str_starts_with($s,'UPDATE uk_zadani p JOIN')){$values=[];foreach($d->tasks as $row)if($row['projekt_id']===$p[0])$values[]=$row['procenta'];if($values){$d->tasks[$p[1]]['procenta']=(int)round(array_sum($values)/count($values));$d->tasks[$p[1]]['procenta_rucne']=null;$d->tasks[$p[1]]['verze']++;}}
        elseif(str_starts_with($s,'INSERT INTO uk_zadani(')){$id=++$d->insert_id;$d->tasks[$id]=array_combine(['typ','nazev','popis','zadavatel','zadavatel_typ','odpovedny','odpovedny_typ','termin','klient_id','firma_id','projekt_id'],$p)+['id'=>$id,'stav'=>'nabidnuto','verze'=>1,'procenta'=>0,'procenta_rucne'=>null,'posledni_prace'=>'2026-11-13 12:00:00'];}
        elseif(str_starts_with($s,'UPDATE uk_ucastnik SET prijato=')){foreach($d->members as &$m)if($m['prideleni']===$p[0]&&$m['uzivatel_typ']===$p[1]&&$m['uzivatel']===$p[2]&&$m['odebran']===null)$m['prijato']='ano';unset($m);}
        elseif(str_starts_with($s,"UPDATE uk_zadani SET stav='resi',posledni_prace")){if($d->tasks[$p[0]]['stav']==='nabidnuto')$d->tasks[$p[0]]['stav']='resi';}
        elseif(str_starts_with($s,"UPDATE uk_zadani SET stav='hotovo'")){$d->tasks[$p[0]]['stav']='hotovo';$d->tasks[$p[0]]['procenta']=100;}
        elseif(str_starts_with($s,"UPDATE uk_zadani SET stav='resi',procenta=")){$d->tasks[$p[1]]['stav']='resi';$d->tasks[$p[1]]['procenta']=$p[0];$d->tasks[$p[1]]['procenta_rucne']=null;}
        elseif(str_starts_with($s,"UPDATE uk_zadani SET stav='uzavreno'")){$d->tasks[$p[0]]['stav']='uzavreno';$d->tasks[$p[0]]['procenta_rucne']=null;}
        elseif(str_starts_with($s,'UPDATE uk_zadani SET stav=?')){$d->tasks[$p[1]]['stav']=$p[0];$d->tasks[$p[1]]['procenta_rucne']=null;}
        elseif(str_starts_with($s,'INSERT INTO uk_prideleni(')){$id=++$d->insert_id;$d->assign[]=['id'=>$id,'zadani'=>$p[0],'nadrazene_id'=>$p[1],'zadal'=>$p[2],'zadal_typ'=>$p[3],'firma_id'=>$p[4],'stav'=>'nabidnuto'];}
        elseif(str_starts_with($s,'INSERT INTO uk_ucastnik(')){$id=++$d->insert_id;$reverse=str_starts_with($s,'INSERT INTO uk_ucastnik(prideleni,uzivatel_typ');$d->members[]=['id'=>$id,'prideleni'=>$p[0],'uzivatel'=>$reverse?$p[2]:$p[1],'uzivatel_typ'=>$reverse?$p[1]:$p[2],'odebran'=>null,'prijato'=>null];}
        elseif(str_starts_with($s,'SELECT id FROM uk_ucastnik WHERE'))$this->rows=array_values(array_filter($d->members,static fn($r)=>$r['prideleni']===$p[0]&&$r['uzivatel_typ']===$p[1]&&$r['uzivatel']===$p[2]&&$r['odebran']===null));
        elseif(str_starts_with($s,'UPDATE uk_ucastnik SET odebran=NOW() WHERE prideleni IN')){foreach($d->members as &$m)if(in_array($m['prideleni'],$p,true))$m['odebran']='odebrano';unset($m);}
        elseif(str_starts_with($s,'UPDATE uk_prideleni SET stav=')){
            preg_match("/stav='([^']+)'/",$s,$state);
            foreach($d->assign as &$branch)if($branch['id']===$p[0])$branch['stav']=$state[1];
            unset($branch);
        }
        else throw new RuntimeException('Test nezna SQL: '.$s);
        return true;
    }
    public function close():void{}
    public function get_result():UkTymResult{return new UkTymResult($this->rows);}
}
class UkTymResult
{
    public int $num_rows;
    public function __construct(private array $rows){$this->num_rows=count($rows);}
    public function fetch_assoc():?array{return $this->rows[0]??null;}
    public function fetch_all(int $mode):array{return $this->rows;}
}
