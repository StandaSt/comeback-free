<?php
declare(strict_types=1);
/* Izoluje přihlášení, skupiny profilů, transakční historii, verzované odběry včetně použitého ID a načítání přihlašovací adresy; bez mysqli nemůže spojit skutečnou DB. */
if (!in_array(PHP_SAPI,['cli','cli-server'],true) || extension_loaded('mysqli')) throw new RuntimeException('Test vyžaduje php -n bez mysqli.');
define('CB_VAPID_PRIVATE','pouze-fiktivni-testovaci-klic');
define('CB_VAPID_PUBLIC','fiktivni-verejny-klic');
define('MYSQLI_ASSOC',1);
// Fiktivní DB vrací stejně jako server místní čas Europe/Prague.
date_default_timezone_set('Europe/Prague');
$PROSTREDI='SERVER';$_SESSION=[];$_COOKIE=[];
$authEventsDir=sys_get_temp_dir().'/cb_2fa_test_'.bin2hex(random_bytes(8));
/** Testy nikdy nečtou ani nezapisují provozní frontu; vlastní soubory odstraní i při selhání kontroly. */
function cb_2fa_neoverene_adresar(): string {global $authEventsDir;return $authEventsDir;}
register_shutdown_function(static function() use($authEventsDir): void {
    foreach(glob($authEventsDir.'/*.json')?:[] as $file) @unlink($file);
    if(is_dir($authEventsDir)) @rmdir($authEventsDir);
});

/** Výsledek dovoluje stejné čtení jako použitá část mysqli, bez síťové vrstvy. */
class AuthTestResult
{
    public int $num_rows;
    private int $offset=0;
    public function __construct(private array $rows=[]){$this->num_rows=count($rows);}
    public function fetch_assoc(): ?array{return $this->rows[$this->offset++]??null;}
    public function fetch_all(int $mode=1): array{return $this->rows;}
    public function fetch_row(): ?array{$r=$this->fetch_assoc();return $r===null?null:array_values($r);}
    public function free(): void{}
}

/** Transakční snímek dovoluje ověřit rollback a opakované použití skutečného aplikačního toku. */
class mysqli
{
    public array $challenges=[],$devices=[],$pairs=[],$users=[],$queries=[],$snapshot=[],$notices=[],$mailTokens=[],$mails=[],$history=[],$subscriptions=[];
    public bool $auditFail=false,$profileSchema=true;
    public int $insert_id=100;
    public bool $pairConsumedBeforeLock=false,$mailFail=false,$mailLimited=false,$noticeFail=false;
    public function prepare(string $sql): AuthTestStmt{return new AuthTestStmt($this,$sql);}
    public function query(string $sql): AuthTestResult{return new AuthTestResult($this->execute($sql,[]));}
    public function begin_transaction(): void{$this->snapshot=[$this->challenges,$this->devices,$this->pairs,$this->insert_id,$this->mailTokens,$this->history,$this->subscriptions];}
    public function commit(): void{$this->snapshot=[];}
    public function rollback(): void{if($this->snapshot)[$this->challenges,$this->devices,$this->pairs,$this->insert_id,$this->mailTokens,$this->history,$this->subscriptions]=$this->snapshot;$this->snapshot=[];}
    /** Neznámý dotaz test ukončí, aby neúplný adaptér nezamaskoval jinou aplikační větev. */
    public function execute(string $raw,array $p): array
    {
        $sql=preg_replace('/\s+/',' ',trim($raw));$this->queries[]=$sql;
        if(str_starts_with($sql,"SHOW COLUMNS FROM push_zarizeni WHERE Field='telefon_id'"))return $this->profileSchema?[['Field'=>'telefon_id']]:[];
        if(str_starts_with($sql,"SHOW COLUMNS FROM push_parovani WHERE Field='pridani_profilu'"))return $this->profileSchema?[['Field'=>'pridani_profilu']]:[];
        if(preg_match('/^SELECT (COALESCE\(telefon_id,id\)|id) telefon FROM push_zarizeni/',$sql)){
            $d=$this->devices[$p[0]]??null;return $d&&$d['id_user']===$p[1]&&$d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'?[['telefon'=>$this->profileSchema?($d['telefon_id']??$d['id']):$d['id']]]:[];
        }
        if(str_starts_with($sql,'SELECT COALESCE(telefon_id,id) AS id')||str_starts_with($sql,'SELECT id AS id')){
            $rows=array_values(array_filter($this->devices,static fn($d)=>$d['id_user']===$p[0]&&$d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'));usort($rows,static fn($a,$b)=>$b['id']<=>$a['id']);return array_map(fn($d)=>['id'=>$this->profileSchema?($d['telefon_id']??$d['id']):$d['id']],$rows);
        }
        if(str_starts_with($sql,'SELECT id FROM push_zarizeni WHERE id_user=? AND endpoint_hash=')){
            foreach(array_reverse($this->devices,true) as $d)if($d['id_user']===$p[0]&&strtolower($d['endpoint_hash'])===hash('sha256',$p[1])&&$d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'&&($d['telefon_id']??$d['id'])===$p[2])return [['id'=>$d['id']]];return [];
        }
        if(str_starts_with($sql,'SELECT duvod FROM zarizeni_historie')){
            $event=str_contains($sql,"udalost='prohlizec_overen'")?'prohlizec_overen':'profil_email_prohlizec';
            foreach(array_reverse($this->history) as $r)if($r['aplikace']==='is'&&$r['user']===$p[0]&&$r['typ']===1&&$r['udalost']===$event&&($event==='prohlizec_overen'?$r['zarizeni']===$p[1]:$r['vazba']===$p[1]))return [['duvod'=>$r['duvod']]];return [];
        }
        if(str_starts_with($sql,'SELECT z.id,h.duvod AS prohlizec')){
            $rows=[];foreach($this->devices as $d){if($d['id_user']!==$p[0]||!$d['aktivni']||($d['overeni_stav']??'potvrzena')!=='potvrzena')continue;
                $name=null;foreach(array_reverse($this->history) as $r)if($r['aplikace']==='is'&&$r['user']===$p[0]&&$r['typ']===1&&$r['zarizeni']===$d['id']&&$r['udalost']==='prohlizec_overen'){$name=$r['duvod'];break;}
                $rows[]=['id'=>$d['id'],'prohlizec'=>$name];}return $rows;
        }
        if(str_starts_with($sql,'SELECT GET_LOCK('))return [['zamceno'=>1]];
        if(str_starts_with($sql,'SELECT RELEASE_LOCK('))return [['uvolneno'=>1]];
        if(str_starts_with($sql,'SELECT endpoint FROM push_zarizeni')){ $d=$this->devices[$p[0]]??null;return $d&&$d['id_user']===$p[1]&&$d['aktivni']?[['endpoint'=>$d['endpoint']??'https://fcm.googleapis.com/test']]:[]; }
        if(str_starts_with($sql,'INSERT INTO zarizeni_historie')){
            if($this->auditFail)throw new RuntimeException('Fiktivní výpadek historie');
            $this->history[]=array_combine(['aplikace','user','typ','zarizeni','udalost','duvod','puvodce','vazba','stary','novy','puvodce_typ'],$p);return [['changed'=>1]];
        }
        if(str_starts_with($sql,'INSERT INTO push_audit'))return [['changed'=>1]];
        if(str_starts_with($sql,'SELECT novy_stav FROM zarizeni_historie')){
            foreach(array_reverse($this->history) as $r)if($r['aplikace']===$p[0]&&$r['user']===$p[1]&&$r['typ']===$p[2]&&$r['zarizeni']===$p[3]&&$r['udalost']==='opravneni_pozorovano')return [['novy_stav'=>$r['novy']]];return [];
        }
        if(str_starts_with($sql,'SELECT h.*,CASE WHEN h.user_typ=1')){
            $rows=[];foreach(array_reverse($this->history) as $r){
                $index=0;if(str_contains($sql,'h.id_user=?')&&$r['user']!==$p[$index++])continue;
                if(str_contains($sql,'h.aplikace=?')&&$r['aplikace']!==$p[$index])continue;
                $rows[]=['id'=>count($this->history)-count($rows),'aplikace'=>$r['aplikace'],'id_user'=>$r['user'],'user_typ'=>$r['typ'],'id_zarizeni'=>$r['zarizeni'],'udalost'=>$r['udalost'],'duvod'=>$r['duvod'],'id_puvodce'=>$r['puvodce'],'id_vazba'=>$r['vazba'],'puvodni_stav'=>$r['stary'],'novy_stav'=>$r['novy'],'kdy'=>'2026-11-14 20:00:00','email'=>$this->users[$r['user']]['email']??null];
            }return $rows;
        }
        if(str_starts_with($sql,'SELECT id,endpoint,klic_public,klic_auth FROM zarizeni_push_odber'))return array_values(array_filter($this->subscriptions,static fn($r)=>$r['aplikace']===$p[0]&&$r['id_zarizeni']===$p[1]&&$r['stav']==='aktivni'));
        if(str_starts_with($sql,'UPDATE zarizeni_push_odber SET')){foreach($this->subscriptions as &$r)if($r['aplikace']===$p[0]&&$r['id_zarizeni']===$p[1]&&$r['stav']==='aktivni')$r['stav']='nahrazeny';return [['changed'=>1]];}
        if(str_starts_with($sql,'INSERT INTO zarizeni_push_odber')){$id=++$this->insert_id;$this->subscriptions[$id]=['id'=>$id,'aplikace'=>$p[0],'id_zarizeni'=>$p[1],'id_user'=>$p[2],'user_typ'=>$p[3],'endpoint'=>$p[4],'klic_public'=>$p[6],'klic_auth'=>$p[7],'stav'=>'aktivni'];return [['changed'=>1]];}
        if(str_starts_with($sql,'UPDATE push_zarizeni SET overeni_klic=')){$r=&$this->devices[$p[1]];if($r&&$r['id_user']===$p[2]&&$r['aktivni']&&empty($r['overeni_klic']))$r['overeni_klic']=$p[0];return [['changed'=>1]];}
        if(str_starts_with($sql,'SELECT HEX(overeni_klic)')){$r=$this->devices[$p[0]]??null;return $r&&$r['id_user']===$p[1]&&$r['aktivni']?[['klic'=>strtoupper(bin2hex($r['overeni_klic']??'')),'overeni_stav'=>$r['overeni_stav']??'potvrzena']]:[];}
        if(str_starts_with($sql,'SELECT overeni_stav FROM push_zarizeni')){$r=$this->devices[$p[0]]??null;return $r&&$r['id_user']===$p[1]&&$r['aktivni']?[['overeni_stav'=>$r['overeni_stav']??'potvrzena']]:[];}
        if(str_starts_with($sql,"UPDATE push_zarizeni SET overeni_stav='potvrzena'")){$this->devices[$p[0]]['overeni_stav']='potvrzena';return [['changed'=>1]];}
        if(str_starts_with($sql,'UPDATE push_parovani SET prohlizec_overen=')){$this->pairs[$p[0]]['prohlizec_overen']='potvrzeno';$this->pairs[$p[0]]['stav']='dokonceno';$this->pairs[$p[0]]['duvod']='dokonceno';return [['changed'=>1]];}
        if(str_starts_with($sql,'SELECT id,id_user FROM push_parovani WHERE token_hash=')){foreach($this->pairs as $r)if($r['token_hash']===hash('sha256',$p[0]))return [['id'=>$r['id'],'id_user'=>$r['id_user']]];return [];}
        if(str_starts_with($sql,"SELECT * FROM push_parovani WHERE id_user=")){foreach(array_reverse($this->pairs,true) as $r)if($r['id_user']===$p[0]&&$r['id_zarizeni']===$p[1]&&in_array($r['stav'],['ulozeno','dokonceno'],true))return [$r];return [];}
        if(str_starts_with($sql,'SHOW COLUMNS FROM push_login_2fa'))return [['Field'=>'zarizeni_token_hash'],['Field'=>'overeno_zarizeni']];
        if(str_starts_with($sql,"SHOW COLUMNS FROM push_parovani WHERE Field='prohlizec_hash'"))return [['Field'=>'prohlizec_hash']];
        if(str_starts_with($sql,'SHOW COLUMNS FROM push_parovani'))return array_fill(0,9,['Field'=>'test']);
        if(str_contains($sql,'FROM information_schema.TABLES'))return [['pocet'=>5]];
        if(str_starts_with($sql,'SELECT on_2fa'))return [['on_2fa'=>1]];
        if(str_starts_with($sql,'SELECT email, heslo_hash FROM user'))return [$this->users[$p[0]]];
        if(str_starts_with($sql,'SHOW COLUMNS FROM user_login_email_token'))return array_fill(0,2,['Field'=>'test']);
        if(str_starts_with($sql,'SELECT platnost_do FROM user_login_email_token')){
            $r=$this->mailTokens[$p[0]]??null;return $r?[['platnost_do'=>date('Y-m-d H:i:s',$r['platnost_do'])]]:[];
        }
        if(str_starts_with($sql,'SELECT id_token,id_user,platnost_do,registrace_puvodni_id FROM user_login_email_token')){
            $r=$this->mailTokens[$p[0]]??null;return $r&&$r['ucel']===$p[1]&&$r['pouzito']===null&&$r['zruseno']===null&&$r['platnost_do']>time()?[['id_token'=>$r['id_token'],'id_user'=>$r['id_user'],'platnost_do'=>date('Y-m-d H:i:s',$r['platnost_do']),'registrace_puvodni_id'=>$r['registrace_puvodni_id']??null]]:[];
        }
        if(str_starts_with($sql,'SELECT registrace_puvodni_id FROM user_login_email_token'))return [['registrace_puvodni_id'=>$this->mailTokens[$p[0]]['registrace_puvodni_id']??null]];
        if(str_starts_with($sql,'UPDATE user_login_email_token SET registrace_puvodni_id=')){
            $this->mailTokens[$p[2]]['registrace_puvodni_id']=$p[0];$this->mailTokens[$p[2]]['registrace_vyzva_id']=$p[1];return [['changed'=>1]];
        }
        if(str_starts_with($sql,'SELECT e.id_token,e.id_user')){
            $ch=$this->challenges[$p[0]]??null;if(!$ch)return [];
            foreach(array_reverse($this->mailTokens) as $r)if(($r['registrace_vyzva_id']??0)===$ch['id']&&$r['id_user']===$ch['id_user']&&$r['zruseno']===null&&$r['platnost_do']>time())return [['id_token'=>$r['id_token'],'id_user'=>$r['id_user'],'ucel'=>$r['ucel'],'platnost_do'=>date('Y-m-d H:i:s',$r['platnost_do']),'identita_hash'=>$r['identita_hash']]];return [];
        }
        if(str_starts_with($sql,'SELECT id_token,ucel,platnost_do FROM user_login_email_token')){
            foreach(array_reverse($this->mailTokens) as $r)if($r['id_user']===$p[0]&&$r['identita_hash']===$p[1]&&$r['ucel']===$p[2]&&$r['pouzito']===null&&$r['zruseno']===null&&$r['platnost_do']>time())return [['id_token'=>$r['id_token'],'ucel'=>$r['ucel'],'platnost_do'=>date('Y-m-d H:i:s',$r['platnost_do'])]];return [];
        }
        if(str_starts_with($sql,'SELECT z.id_user FROM push_zarizeni')){
            $owners=[];foreach($this->devices as $d)if($d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'&&strtolower($d['endpoint_hash'])===hash('sha256',$p[0]))$owners[]=['id_user'=>$d['id_user']];
            foreach($this->subscriptions as $o){$d=$this->devices[$o['id_zarizeni']]??null;if($d&&$d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'&&$o['aplikace']==='is'&&$o['stav']==='aktivni'&&$o['endpoint']===$p[1])$owners[]=['id_user'=>$d['id_user']];}return $owners;
        }
        if(str_starts_with($sql,'SELECT COUNT(*) AS pocet'))return [['pocet'=>$this->mailLimited?5:0,'nedavno'=>$this->mailLimited?1:0]];
        if(str_starts_with($sql,'SELECT id_token FROM user_login_email_token')){
            foreach($this->mailTokens as $r)if($r['id_user']===$p[0]&&$r['identita_hash']===$p[1]&&$r['ucel']===$p[2]&&$r['pouzito']===null&&$r['zruseno']===null&&$r['platnost_do']>time()&&(!isset($p[3])||($r['registrace_puvodni_id']??null)===$p[3]))return [['id_token'=>1]];
            return [];
        }
        // Diagnostické čtení vysvětlí odmítnutí, ale neobchází původní kontrolu při spotřebování.
        if(str_starts_with($sql,'SELECT id_token,id_user,pouzito,zruseno,')){
            $r=$this->mailTokens[$p[0]]??null;
            return $r?[['id_token'=>$r['id_token']??1,'id_user'=>$r['id_user'],'pouzito'=>$r['pouzito'],
                'zruseno'=>$r['zruseno'],'prosly'=>$r['platnost_do']<=time()?1:0]]:[];
        }
        if(str_starts_with($sql,'SELECT id FROM push_login_2fa WHERE token=')){
            $r=$this->challenges[$p[0]]??null;return $r&&$r['id_user']===$p[1]&&in_array($r['stav'],['ceka','exp'],true)?[['id'=>$r['id']]]:[];
        }
        if(str_starts_with($sql,'INSERT INTO user_login_email_token')){
            $this->mailTokens[$p[1]]=['id_token'=>++$this->insert_id,'id_user'=>$p[0],'token_hash'=>$p[1],'identita_hash'=>$p[2],'cil_modul'=>$p[3],'ucel'=>$p[4],'pouzito'=>null,'zruseno'=>null,'platnost_do'=>time()+900];return [['changed'=>1]];
        }
        if(str_starts_with($sql,'UPDATE user_login_email_token SET zruseno=')){
            foreach($this->mailTokens as &$r)if(($r['id_user']===$p[0]||$r['token_hash']===$p[0])&&$r['pouzito']===null&&(!isset($p[1])||$r['ucel']===$p[1])&&(!str_contains($sql,"ucel IN")||in_array($r['ucel'],['parovani','profil','zmena_telefonu'],true)))$r['zruseno']='zruseno';return [['changed'=>1]];
        }
        if(str_starts_with($sql,'SELECT id_user, identita_hash, cil_modul, ucel FROM user_login_email_token')){
            $r=$this->mailTokens[$p[0]]??null;return $r&&$r['pouzito']===null&&$r['zruseno']===null&&$r['platnost_do']>time()?[$r]:[];
        }
        if(str_starts_with($sql,'UPDATE user_login_email_token SET pouzito=')){
            $r=&$this->mailTokens[$p[0]];if(!$r||$r['pouzito']!==null||$r['zruseno']!==null||$r['platnost_do']<=time())return [];$r['pouzito']='pouzito';return [['changed'=>1]];
        }
        if(str_starts_with($sql,'INSERT INTO push_login_2fa')){
            $this->challenges[$p[1]]=['id'=>++$this->insert_id,'id_user'=>$p[0],'token'=>$p[1],'stav'=>'ceka','id_zarizeni'=>$p[5],'zbyva_sec'=>$p[4],'zarizeni_token_hash'=>null,'overeno_zarizeni'=>null];return [['changed'=>1]];
        }
        if(str_contains($sql,'FROM push_login_2fa p WHERE p.id=?')){
            foreach($this->challenges as $row)if($row['id']===$p[0])return [$row];return [];
        }
        if(str_contains($sql,'FROM push_login_2fa WHERE token=?')){
            $r=$this->challenges[$p[0]]??null;
            if(str_starts_with($sql,'SELECT id,id_zarizeni,UNIX_TIMESTAMP(vyprsi)')) {
                return $r&&$r['id_user']===$p[1]&&$r['stav']==='ceka'&&$r['zbyva_sec']>0
                    ? [['id'=>$r['id'],'id_zarizeni'=>$r['id_zarizeni'],'vyprsi'=>time()+$r['zbyva_sec']]] : [];
            }
            // Skutečný polling váže právě dva sloupce; adaptér musí zachovat jejich pořadí stejně jako SQL.
            if(str_starts_with($sql,'SELECT stav, TIMESTAMPDIFF'))return $r?[['stav'=>$r['stav'],'zbyva_sec'=>$r['zbyva_sec']]]:[];
            if(str_contains($sql,"vytvoreno>=NOW()-INTERVAL 15 MINUTE"))return $r&&(!isset($p[1])||$r['id_user']===$p[1])&&in_array($r['stav'],['ceka','exp'],true)&&($r['obnova_platna']??true)?[['id'=>$r['id'],'id_user'=>$r['id_user']]]:[];
            if($r&&str_starts_with($sql,'SELECT id, id_user, stav'))$r=array_intersect_key($r,array_flip(['id','id_user','stav','ip','prohlizec','vytvoreno','vyprsi','id_zarizeni','zarizeni_token_hash','zbyva_sec']));
            if($r&&str_starts_with($sql,'SELECT id, id_user, stav'))$r=array_replace(array_fill_keys(['id','id_user','stav','ip','prohlizec','vytvoreno','vyprsi','id_zarizeni','zarizeni_token_hash','zbyva_sec'],null),$r);
            return $r?[$r]:[];
        }
        if(str_starts_with($sql,'UPDATE push_login_2fa SET stav=?')){
            foreach($this->challenges as &$r)if($r['id']===$p[2]&&$r['stav']==='ceka'&&$r['zbyva_sec']>0){$r['stav']=$p[0];$r['overeno_zarizeni']=$p[1];return [['changed'=>1]];}
            return [];
        }
        if(str_starts_with($sql,'UPDATE push_login_2fa SET zarizeni_token_hash=')){
            $r=&$this->challenges[$p[1]];
            if(!$r||$r['id_user']!==$p[2]||$r['id_zarizeni']!==$p[3]||$r['stav']!=='ceka'||$r['zbyva_sec']<=0)return [];
            if(str_contains($sql,'zarizeni_token_hash IS NULL')&&$r['zarizeni_token_hash']!==null)return [];
            $r['zarizeni_token_hash']=$p[0];return [['changed'=>1]];
        }
        if(str_contains($sql,'FROM push_login_2fa p JOIN push_zarizeni')){
            $r=$this->challenges[$p[0]]??null;$d=$r?($this->devices[$r['id_zarizeni']]??null):null;
            return $r&&$d&&$d['aktivni']&&$r['id_user']===$p[1]&&$d['id_user']===$p[1]&&$r['stav']==='ok'&&$r['zbyva_sec']>0&&($r['overeno_zarizeni']??0)===$r['id_zarizeni']?[['id'=>$r['id']]]:[];
        }
        if(str_contains($sql,'SELECT HEX(endpoint_hash)')){
            $d=$this->devices[$p[0]]??null;return $d&&$d['id_user']===$p[1]&&$d['aktivni']?[['endpoint_hash'=>$d['endpoint_hash']]]:[];
        }
        if(str_starts_with($sql,'SELECT id_user FROM push_zarizeni')){$d=$this->devices[$p[0]]??null;return $d&&$d['aktivni']?[['id_user'=>$d['id_user']]]:[];}
        if(str_starts_with($sql,'SELECT id_user,aktivni FROM push_zarizeni WHERE endpoint_hash='))return array_values(array_map(static fn($d)=>['id_user'=>$d['id_user'],'aktivni'=>$d['aktivni']],array_filter($this->devices,static fn($d)=>strtolower($d['endpoint_hash'])===hash('sha256',$p[0]))));
        if(str_starts_with($sql,'SELECT id FROM push_zarizeni')){
            if(count($p)===1){$rows=array_values(array_filter($this->devices,static fn($d)=>$d['id_user']===$p[0]&&$d['aktivni']&&($d['overeni_stav']??'potvrzena')==='potvrzena'));usort($rows,static fn($a,$b)=>$b['id']<=>$a['id']);return array_map(static fn($d)=>['id'=>$d['id']],$rows);}
            $d=$this->devices[$p[0]]??null;return $d&&$d['aktivni']&&$d['id_user']===$p[1]&&(!str_contains($sql,'overeni_stav=')||($d['overeni_stav']??'potvrzena')==='potvrzena')?[['id'=>$p[0]]]:[];
        }
        if(str_starts_with($sql,'UPDATE push_zarizeni SET naposledy'))return [['changed'=>1]];
        if(str_starts_with($sql,'SELECT id_user FROM user WHERE'))return [['id_user'=>$p[0]]];
        if(str_starts_with($sql,'SELECT jmeno jmeno, u.email FROM user u'))return [$this->users[$p[0]]];
        if(str_starts_with($sql,'SELECT jmeno jmeno FROM user u'))return [$this->users[$p[0]]];
        if(str_starts_with($sql,'SELECT jmeno AS cele_jmeno, u.email FROM user u'))return [['cele_jmeno'=>$this->users[$p[0]]['jmeno'],'email'=>$this->users[$p[0]]['email']]];
        if(str_starts_with($sql,'SELECT *,TIMESTAMPDIFF')&&str_contains($sql,'token_hash=')){
            if(str_contains($sql,"stav IN ('ulozeno','dokonceno')")){
                foreach($this->pairs as $r)if($r['token_hash']===hash('sha256',$p[0])&&$r['id_user']===$p[1]&&$r['id_zarizeni']===$p[2]&&in_array($r['stav'],['ulozeno','dokonceno'],true)&&$r['zbyva_sec']>0)return [$r];return [];
            }
            foreach($this->pairs as $r)if($r['token_hash']===hash('sha256',$p[0])&&$r['aktivni']&&$r['zbyva_sec']>0&&$r['pouzito_kdy']===null&&$r['poradi']!==null)return [$r];return [];
        }
        if(str_starts_with($sql,'SELECT *,expirace>NOW()')){
            $r=$this->pairs[$p[0]]??null;
            if($this->pairConsumedBeforeLock&&$r){$r['pouzito_kdy']='soubezne';$r['aktivni']=0;}
            return $r&&$r['id_user']===$p[1]?[$r+['platny'=>$r['zbyva_sec']>0]]:[];
        }
        if(str_starts_with($sql,'SELECT *, TIMESTAMPDIFF')&&str_contains($sql,'FROM push_parovani')){$r=$this->pairs[$p[0]]??null;return $r&&$r['id_user']===$p[1]?[$r]:[];}
        if(str_starts_with($sql,'UPDATE push_zarizeni SET push_platny=0')){
            $d=&$this->devices[$p[0]];
            if(!$d||$d['id_user']!==$p[1]||!$d['aktivni']||!($d['push_platny']??1)||$d['endpoint_hash']!==strtoupper(hash('sha256',$p[2])))return [];
            $d['push_platny']=0;return [['changed'=>1]];
        }
        if(str_starts_with($sql,'SELECT z.id, o.endpoint, o.klic_public, o.klic_auth, z.nazev')){
            $out=[];foreach($this->devices as $d)if($d['id_user']===$p[0]&&$d['aktivni']&&($d['push_platny']??1))$out[]=['id'=>$d['id'],'endpoint'=>$d['endpoint']??'', 'klic_public'=>'test', 'klic_auth'=>'test','nazev'=>'test','odber_id'=>$d['id']+1000];return $out;
        }
        if(str_starts_with($sql,'UPDATE push_zarizeni SET aktivni=0')){foreach($this->devices as &$d)if($d['id_user']===$p[3]&&(str_contains($sql,'id<>?')?$d['id']!==$p[4]:$d['id']===$p[4])&&$d['aktivni']){$d['aktivni']=0;$d['zrusil_user']=$p[0];$d['nahrazeno_id']=$p[2];}return [['changed'=>1]];}
        if(str_starts_with($sql,'INSERT INTO push_zarizeni')){
            $id=++$this->insert_id;$this->devices[$id]=['id'=>$id,'id_user'=>$p[0],'aktivni'=>1,'overeni_stav'=>'pripravena','endpoint'=>$p[1],'endpoint_hash'=>strtoupper(hash('sha256',$p[1])),'telefon_id'=>$p[6]??null];return [['changed'=>1]];
        }
        if(str_starts_with($sql,"UPDATE push_parovani SET aktivni=0,pouzito_kdy")){
            $r=&$this->pairs[$p[1]];
            if(!$r||!$r['aktivni']||$r['pouzito_kdy']!==null||$r['zbyva_sec']<=0)return [];
            $r['aktivni']=0;$r['pouzito_kdy']='spotrebovano';$r['stav']='ulozeno';$r['duvod']='ulozeno';$r['id_zarizeni']=$p[0];return [['changed'=>1]];
        }
        if(str_starts_with($sql,'SELECT COALESCE(MAX(poradi)')){return [['poradi'=>1+max([0,...array_map(static fn($r)=>$r['id_user']===$p[0]?(int)$r['poradi']:0,$this->pairs)])]];}
        if(str_starts_with($sql,"UPDATE push_parovani SET aktivni=0,stav='nahrazeno'")&&str_contains($sql,'id<>?')){
            foreach($this->pairs as &$r)if($r['id_user']===$p[0]&&$r['id']!==$p[1]&&!in_array($r['stav'],['dokonceno','zruseno','nahrazeno'],true)){$r['aktivni']=0;$r['stav']='nahrazeno';$r['duvod']='nahrazeno';}return [['changed'=>1]];
        }
        if(str_starts_with($sql,"UPDATE push_parovani SET aktivni=0,stav='nahrazeno'")){foreach($this->pairs as &$r)if($r['id_user']===$p[0]&&$r['aktivni']){$r['aktivni']=0;$r['stav']='nahrazeno';}return [['changed'=>1]];}
        if(str_starts_with($sql,'INSERT INTO push_parovani')){$id=++$this->insert_id;$this->pairs[$id]=['id'=>$id,'id_user'=>$p[0],'token_hash'=>hash('sha256',$p[1]),'expirace'=>$p[2],'poradi'=>$p[3],'identita_hash'=>$p[4],'zmena_telefonu'=>$p[5]??0,'nahrazuje_id'=>$p[6]??0,'prohlizec_hash'=>$p[7]??null,'pridani_profilu'=>$p[8]??0,'aktivni'=>1,'zbyva_sec'=>900,'pouzito_kdy'=>null,'stav'=>'vytvoreno','duvod'=>'vytvoreno','id_zarizeni'=>null];return [['changed'=>1]];}
        if(str_starts_with($sql,'SELECT duvod,expirace'))return [];
        if(str_starts_with($sql,'UPDATE push_parovani SET duvod='))return [['changed'=>1]];
        throw new RuntimeException('Test nemá obsluhu dotazu: '.$sql);
    }
}

/** Parametry zůstávají referencemi stejně jako při bind_param, aby se testovala skutečná pozdější hodnota. */
class AuthTestStmt
{
    private array $params=[],$rows=[],$results=[];public int $affected_rows=0,$num_rows=0;
    public function __construct(private mysqli $db,private string $sql){}
    public function bind_param(string $types,&...$values): void{$this->params=&$values;if(strlen($types)!==count($values))throw new RuntimeException('Počet bind parametrů');}
    public function execute(): bool{$this->rows=$this->db->execute($this->sql,$this->params);$this->affected_rows=isset($this->rows[0]['changed'])?1:0;return true;}
    public function get_result(): AuthTestResult{return new AuthTestResult($this->rows);}
    /** Kontrola registrace používá uložený počet řádků stejně jako mysqli_stmt. */
    public function store_result(): bool{$this->num_rows=count($this->rows);return true;}
    public function bind_result(&...$values): void{$this->results=&$values;}
    public function fetch(): bool{if(!$this->rows)return false;$r=array_values(array_shift($this->rows));foreach($this->results as $i=>&$v)$v=$r[$i]??null;return true;}
    public function close(): void{}
}

/** Načte skutečné funkce izolovaně; odstraní jen bootstrap závislosti, nikoli testovanou logiku. */
function auth_test_functions(string $file,?array $names=null): void
{
    $tokens=token_get_all(file_get_contents($file));$n=count($tokens);
    for($i=0;$i<$n;$i++)if(is_array($tokens[$i])&&$tokens[$i][0]===T_FUNCTION){
        $j=$i+1;while($j<$n&&is_array($tokens[$j])&&$tokens[$j][0]===T_WHITESPACE)$j++;
        if(!is_array($tokens[$j])||$tokens[$j][0]!==T_STRING)continue;$name=$tokens[$j][1];
        $code='';$depth=0;$opened=false;
        for(;$i<$n;$i++){$t=$tokens[$i];$text=is_array($t)?$t[1]:$t;$code.=$text;if(!is_array($t)&&$t==='{'){$depth++;$opened=true;}if(!is_array($t)&&$t==='}'&&--$depth===0&&$opened)break;}
        if(($names===null||in_array($name,$names,true))&&!function_exists($name))eval(preg_replace('~require_once[^;]+;~','',$code));
    }
}

class_alias(AuthTestStmt::class,'mysqli_stmt');
$authDb=new mysqli();
function db(): mysqli{global $authDb;return $authDb;}
function cb_prvni_vstup_user(mysqli $db,int $id): ?array{return $db->users[$id]??null;}
function cb_osoba_jmeno_sql(string $expression,bool $first=false): string{return 'jmeno';}
function cb_osoby_nacist(mysqli $db,array $ids): array{return array_intersect_key($db->users,array_flip($ids));}
function cb_osoba_jmeno(array $r,bool $first=false): string{return (string)($r['jmeno']??'');}
function cb_info_posli_jednou(...$args): array{if(db()->noticeFail)throw new RuntimeException('Fiktivní výpadek notifikace');db()->notices[$args[4]]=$args;return ['ok'=>1];}
function h(string $s): string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function cb_root_url(string $s=''): string{return '/'.ltrim($s,'/');}
function cb_module_url(string $s): string{return '/'.$s.'/';}
function cb_public_url(string $s): string{return '/common/'.$s;}
function cb_public_url_abs(string $s): string{return 'http://127.0.0.1:8097/common/'.$s;}
function cb_url(string $s): string{return '/'.$s;}
function cb_url_abs(string $s): string{return 'http://127.0.0.1:8097/'.$s;}
function cb_login_url(): string{return '/';}
function cb_login_target_url(): string{return '/?m=provoz';}
function cb_system_setting(string $s,int $fallback): int{return 1;}
function cb_pin_nastaveni(mysqli $db,int $id): ?array{return null;}
function cb_db_ensure_user_set(mysqli $db,int $id): void{}
/** Dokončení simuluje i identitu a spotřebování výzvy, aby šlo ověřit skutečný souběžný polling. */
function cb_prvni_vstup_dokonci_login(mysqli $db,array $user): bool{$_SESSION['login_ok']=1;$_SESSION['cb_auth_policy']=2;$_SESSION['cb_user']=['id_user'=>(int)$user['id_user']];unset($_SESSION['cb_2fa_token'],$_SESSION['cb_local_login_user_id']);return true;}
function cb_push_obnova_drivejsi_registrace(mysqli $db,int $id): bool{return false;}
function cb_push_send_2fa(int $id,string $token): bool{$_SESSION['test_push']=true;return true;}
function cb_session_forget_auth(): void{$_SESSION=[];}
function cb_push_send_first_entry_admin(...$args): bool{return true;}
function cb_mail_send(...$args): void{if(db()->mailFail)throw new RuntimeException('Fiktivní chyba SMTP');db()->mails[]=$args;}
function cb_session_log_rejection(...$args): void{}
function cb_osoby_zdroj_sql(): string{return 'hr_osobni_udaje';}
require_once __DIR__.'/../../../vendor/autoload.php';
auth_test_functions(__DIR__.'/../lib/login_email.php');
require_once __DIR__.'/../lib/zarizeni_historie.php';
// Čisté knihovny bez bootstrapu načteme přímo, aby je šablony mohly bezpečně použít přes require_once.
require_once __DIR__.'/../lib/ochrana_crf.php';
require_once __DIR__.'/../lib/prohlizec_nazev.php';
auth_test_functions(__DIR__.'/../lib/telefon_profily.php');
auth_test_functions(__DIR__.'/../lib/duveryhodne_zarizeni.php');
auth_test_functions(__DIR__.'/../lib/prihlaseni_zabezpeceni.php');
auth_test_functions(__DIR__.'/../lib/telefon_vstup.php');
auth_test_functions(__DIR__.'/../lib/parovani_zarizeni.php');
auth_test_functions(__DIR__.'/../lib/email_qr.php');
auth_test_functions(__DIR__.'/../lib/email_registrace_telefonu.php');
auth_test_functions(__DIR__.'/../lib/email_vymena_telefonu.php');
auth_test_functions(__DIR__.'/../lib/email_profil_telefonu.php');

/** Vykreslí skutečnou šablonu bez produkčního bootstrapu; neobchází její vlastní rozhodovací podmínky. */
function auth_test_view(string $file,array $vars=[]): string
{
    extract($vars,EXTR_SKIP);$source=preg_replace('~require_once[^;]+;~','',file_get_contents($file));
    ob_start();try{eval('?>'.$source);return ob_get_contents();}finally{ob_end_clean();}
}

/** Každý případ začíná dvěma různými vlastníky a oddělenými push tajemstvími. */
function auth_test_reset(): void
{
    foreach(glob(cb_2fa_neoverene_adresar().'/*.json')?:[] as $file) @unlink($file);
    global $authDb;$authDb=new mysqli();$_SESSION=[];$_COOKIE=[];
    foreach([7,8]as$id)$authDb->users[$id]=['id_user'=>$id,'aktivni'=>1,'jmeno'=>'Testovací osoba '.$id,'prijmeni'=>'Test','druhe_jmeno'=>'','titul_za'=>'','email'=>'osoba'.$id.'@example.invalid','hr_email'=>'hr-osoba'.$id.'@example.invalid','heslo_hash'=>'fiktivni-hash-'.$id];
    foreach([70=>7,80=>8]as$id=>$uid)$authDb->devices[$id]=['id'=>$id,'id_user'=>$uid,'aktivni'=>1,'overeni_stav'=>'potvrzena','overeni_klic'=>str_repeat($uid===7?'k':'l',32),'endpoint_hash'=>str_repeat($uid===7?'A':'B',64)];
    $token=str_repeat('a',64);$authDb->challenges[$token]=['id'=>1,'id_user'=>7,'token'=>$token,'id_zarizeni'=>70,'stav'=>'ceka','zbyva_sec'=>120,'zarizeni_token_hash'=>hash('sha256',str_repeat('b',64)),'overeno_zarizeni'=>null,'ip'=>'TEST','prohlizec'=>'Testovací prohlížeč','vytvoreno'=>'2026-11-10 12:00:00','vyprsi'=>'2099-01-01 00:00:00'];
    $authDb->pairs[10]=['id'=>10,'id_user'=>7,'nahrazuje_id'=>70,'zmena_telefonu'=>0,'expirace'=>date('Y-m-d H:i:s',time()+900),'prohlizec_hash'=>hash('sha256','testovaci-cil'),'token_hash'=>hash('sha256',str_repeat('c',64)),'aktivni'=>1,'poradi'=>1,'stav'=>'vytvoreno','duvod'=>'vytvoreno','zbyva_sec'=>900,'pouzito_kdy'=>null,'id_zarizeni'=>null,'identita_hash'=>cb_login_email_identita($authDb->users[7])];
    $_SESSION['cb_registrace_cil']=['user'=>7,'pokus'=>hash('sha256',str_repeat('c',64)),'doklad'=>'testovaci-cil'];
}

/** Fiktivní cookie má skutečný produkční podpis; lze tak ověřit zamítnutí staré verze i jiného vlastníka. */
function auth_test_cookie(int $user,int $device,string $version='v2'): string
{
    $expiry=time()+3600;return $version.'.'.$device.'.'.$expiry.'.'.cb_duveryhodne_zarizeni_podpis($user,$device,$expiry,db()->devices[$device]['endpoint_hash']);
}
auth_test_reset();
