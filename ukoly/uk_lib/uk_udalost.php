<?php
/* Vytvoreni udalosti a reakce na konkretni vyskyt; soukrome zaznamy zustavaji autorovi. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
require_once __DIR__.'/uk_prijemci.php';
require_once __DIR__.'/uk_udalost_zadani.php';
function uk_udalost_vytvorit(mysqli $db,int $user,array $d): int
{
    $e=uk_udalost_zadani($db,$user,$d);
    $client=uk_text($d,'klient_id',60);if(!preg_match('/^[a-zA-Z0-9-]{20,60}$/D',$client))throw new DomainException('Neplatný identifikátor.');
    $db->begin_transaction();
    try{
        uk_sql($db,'SELECT id FROM uk_nastaveni WHERE id=1 FOR UPDATE');
        $old=uk_sql($db,'SELECT id FROM uk_udalost WHERE autor=? AND klient_id=?',[$user,$client])->get_result()->fetch_assoc();
        if($old){$db->commit();return (int)$old['id'];}
        $id=uk_udalost_vlozit($db,$user,$e,$client);
        uk_sql($db,'INSERT INTO uk_udalost_historie(udalost,akter,akce,obsah) VALUES(?,?,?,?)',[$id,$user,'vytvoreno',json_encode($e,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        uk_notifikace($db,0,$e['prijemci'],'udalost:'.$id,'Pozvání na událost',$e['nazev'].' '.$e['zacatek'],$id);
        $db->commit();return $id;
    }catch(Throwable $e){$db->rollback();throw $e;}
}
// Vlozeni patri transakci volajiciho; stejnou cestu pouziva rozdeleni serie od urciteho dne.
function uk_udalost_vlozit(mysqli $db,int $user,array $e,string $client): int
{
    uk_sql($db,'INSERT INTO uk_udalost(autor,nazev,popis,zacatek,konec,soukrome,klient_id) VALUES(?,?,?,?,?,?,?)',[$user,$e['nazev'],$e['popis'],$e['zacatek'],$e['konec'],$e['soukrome'],$client]);$id=(int)$db->insert_id;
    if(uk_kalendar_schema($db))uk_sql($db,'UPDATE uk_udalost SET opakovani=?,celodenni=?,predstih_minut=? WHERE id=?',[$e['opakovani'],$e['celodenni'],$e['predstih_minut'],$id]);
    foreach($e['prijemci'] as $target)uk_sql($db,'INSERT INTO uk_udalost_ucastnik(udalost,uzivatel) VALUES(?,?)',[$id,$target]);
    return $id;
}
function uk_udalost_viditelna(mysqli $db,int $user,array $e): bool
{
    if(!uk_muze_kalendar($db,$user)||!empty($e['zruseno']))return false;
    if((int)$e['autor']===$user)return true;
    if($e['soukrome'])return false;
    if(isset($e['prijemci'])?in_array($user,$e['prijemci'],true):uk_sql($db,'SELECT 1 FROM uk_udalost_ucastnik WHERE udalost=? AND uzivatel=?',[(int)$e['id'],$user])->get_result()->num_rows)return true;
    return uk_kalendar_osoba($db,$user,(int)$e['autor']);
}
// Pracovni dohled vyzaduje stejny nebo nizsi level a soucasne pusobnost HR.
function uk_kalendar_osoba(mysqli $db,int $viewer,int $target): bool
{
    return uk_pracovni_dohled($db,$viewer,$target);
}
function uk_udalost_odpovedet(mysqli $db,int $user,array $d): void
{
    if(!uk_muze_kalendar($db,$user))throw new DomainException('Nemáte přístup ke kalendáři.');
    $id=(int)($d['udalost']??0);$response=(string)($d['reakce']??'');
    if(!in_array($response,['potvrzeno','vyhrady'],true))throw new DomainException('Neplatná reakce.');
    $text=uk_text($d,'poznamka',4000,$response==='vyhrady');
    $db->begin_transaction();
    try{
        $base=uk_sql($db,'SELECT * FROM uk_udalost WHERE id=? FOR UPDATE',[$id])->get_result()->fetch_assoc();
        $e=$base?uk_udalost_vyskyt($db,$base,(string)($d['vyskyt']??$base['zacatek'])):null;
        if(!$e||$e['soukrome']||!in_array($user,$e['prijemci'],true))throw new DomainException('Nejste účastníkem této události.');
        if(isset($d['otisk'])&&!hash_equals(uk_udalost_otisk($e),(string)$d['otisk']))throw new DomainException('Událost se změnila. Obnovte kalendář a reagujte na aktuální zadání.');
        if(uk_kalendar_schema($db)){
            uk_sql($db,'INSERT INTO uk_udalost_reakce(udalost,vyskyt,uzivatel,otisk,reakce,poznamka) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE otisk=VALUES(otisk),reakce=VALUES(reakce),poznamka=VALUES(poznamka),zmeneno=NOW()',[$id,$e['vyskyt'],$user,uk_udalost_otisk($e),$response,$text]);
        }else{
        $old=uk_sql($db,'SELECT reakce,poznamka FROM uk_udalost_ucastnik WHERE udalost=? AND uzivatel=?',[$id,$user])->get_result()->fetch_assoc();
        if($old['reakce']===$response&&($old['poznamka']??'')===$text){$db->commit();return;}
        uk_sql($db,'UPDATE uk_udalost_ucastnik SET reakce=?,poznamka=?,zmeneno=NOW() WHERE udalost=? AND uzivatel=?',[$response,$text,$id,$user]);
        }
        uk_sql($db,'INSERT INTO uk_udalost_historie(udalost,akter,akce,obsah) VALUES(?,?,?,?)',[$id,$user,$response,json_encode(['vyskyt'=>$e['vyskyt'],'poznamka'=>$text],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        uk_notifikace($db,0,[(int)$e['autor']],'udalost-reakce:'.$id.':'.$db->insert_id,'Reakce na pozvání',$e['nazev'],$id);
        $db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}
