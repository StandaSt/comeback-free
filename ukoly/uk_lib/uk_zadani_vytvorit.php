<?php
/* Stare vytvoreni zadani; po rucni migraci deleguje integrace do Co-Tymu bez zmen kalendare. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
require_once __DIR__.'/uk_prijemci.php';
function uk_zadani_vytvorit(mysqli $db,int $user,array $d,?array $source=null): int
{
    require_once __DIR__.'/uk_tym_schema.php';
    if(uk_tym_schema($db)){require_once __DIR__.'/uk_tym_integrace.php';return uk_tym_zdroj_vytvorit($db,$user,$d,$source);}
    $type=(string)($d['typ']??'ukol');
    if(!in_array($type,['ukol','pozadavek','osobni'],true))throw new DomainException('Neplatný typ zadání.');
    $allowed=$type==='osobni'?uk_muze_kalendar($db,$user):uk_ma_pravo($db,$user,$type==='ukol'?501:505);
    if(!$allowed)throw new DomainException('Nemáte právo vytvořit toto zadání.');
    $title=uk_text($d,'nazev',200);$text=uk_text($d,'popis',20000,false);$due=uk_datum((string)($d['termin']??''),$type!=='osobni');
    $client=uk_text($d,'klient_id',60);if(!preg_match('/^[a-zA-Z0-9-]{20,60}$/D',$client))throw new DomainException('Chybí identifikátor zadání.');
    $group=!empty($d['vedeni']);
    $targets=uk_prijemci($db,$user,$d);
    if($group){
        if($type!=='pozadavek')throw new DomainException('Vedení přijímá společný požadavek.');
        $level=(int)uk_sql($db,'SELECT vedeni_level FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc()['vedeni_level'];
        $targets=uk_clenove_levelu($db,$level);
    }
    if($type==='osobni')$targets=[$user];
    if(!$targets||count($targets)>200)throw new DomainException('Vyberte jednoho až 200 příjemců.');
    foreach($targets as $target){
        if($type!=='osobni'&&(!uk_ma_pravo($db,$target,504)||!uk_vztah($db,$user,$target,$type==='ukol'?'zadat':'pozadat')))throw new DomainException('Zvolenému příjemci nelze toto zadání poslat.');
        if($source&&$source['typ']==='email'){
            require_once __DIR__.'/uk_zdroj_email.php';
            if(!uk_email_pristup($db,$target,(int)$source['data']['account']))throw new DomainException('Příjemce nemá přístup ke společné schránce.');
        }
    }
    $created=[];
    $db->begin_transaction();
    try{
        // Sdileny zamek nastaveni serializuje opakovany klik pred kontrolou klient_id.
        uk_sql($db,'SELECT id FROM uk_nastaveni WHERE id=1 FOR UPDATE');
        $existing=uk_sql($db,'SELECT id FROM uk_zadani WHERE zadavatel=? AND klient_id LIKE ? ORDER BY id LIMIT 1',[$user,$client.':%'])->get_result()->fetch_assoc();
        if($existing){$db->commit();return (int)$existing['id'];}
        $ids=[];$batches=$group?[$targets]:array_map(static fn($id)=>[$id],$targets);
        foreach($batches as $index=>$recipients){
            $personal=$type==='osobni';
            uk_sql($db,'INSERT INTO uk_zadani(typ,nazev,popis,zadavatel,odpovedny,resitel,stav,termin,soukrome,skupina,zdroj_typ,zdroj_klic,zdroj_data,fronta_level,klient_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
                $type,$title,$text,$user,$user,$personal?$user:null,$personal?'resi':'nabidnuto',$due,$personal?1:0,count($targets)>1?$client:null,
                $source['typ']??null,$source['klic']??null,$source?json_encode($source['data'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null,$group?$level:null,$client.':'.$index]);
            $id=(int)$db->insert_id;$ids[]=$id;
            foreach($recipients as $target)uk_sql($db,'INSERT INTO uk_nabidka(zadani,prijemce,reakce) VALUES(?,?,?)',[$id,$target,$personal?'prijal':'ceka']);
            uk_historii_vlozit($db,$id,$user,'vytvoreno',$text,['prijemci'=>$recipients,'termin'=>$due]);
            if(isset($source['prilohy'])){
                require_once __DIR__.'/uk_zdroj_prilohy.php';
                uk_zdroj_prilohy($db,$id,$user,($source['prilohy'])(),$created);
            }
            if(!$personal)uk_notifikace($db,$id,$recipients,'vytvoreni:'.$id,'Nové zadání',$title);
        }
        $db->commit();return $ids[0];
    }catch(Throwable $e){$db->rollback();foreach($created as $path)if(is_file($path))unlink($path);throw $e;}
}
