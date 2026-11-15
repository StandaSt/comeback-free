<?php
/* Atomicke ulozeni jedine zmeny spravy; neprepisuje ostatni checkboxy ani nastaveni jineho spravce. */
declare(strict_types=1);
require_once __DIR__.'/uk_sprava.php';

// Vstup pripousti pouze zname typy poli a stabilni ID, nikdy SQL identifikator od klienta.
function uk_sprava_polozka(mysqli $db,int $user,array $d): array
{
    if(!uk_ma_pravo($db,$user,507))throw new DomainException('Nemáte právo Správa úkolů.');
    if(array_diff(array_keys($d),['typ','level','cil','role','akce','hodnota','puvodni','poradi']))throw new DomainException('Neplatná pole nastavení.');
    foreach($d as $value)if(!is_scalar($value)&&$value!==null)throw new DomainException('Neplatná struktura nastavení.');
    $type=(string)($d['typ']??'');
    if(!in_array($type,['role','schopnost','pravidlo','nazev','limit_hodin','vedeni_level','novy_level'],true))throw new DomainException('Neznámé nastavení.');
    $db->begin_transaction();
    try{
        uk_sql($db,'SELECT id FROM uk_nastaveni WHERE id=1 FOR UPDATE');
        $levels=uk_sql($db,'SELECT id,poradi FROM uk_level ORDER BY poradi')->get_result()->fetch_all(MYSQLI_ASSOC);
        $ids=array_map('intval',array_column($levels,'id'));
        $level=(int)($d['level']??0);$target=(int)($d['cil']??0);$role=(int)($d['role']??0);$action=(string)($d['akce']??'');
        if(in_array($type,['role','schopnost','pravidlo','nazev'],true)&&!in_array($level,$ids,true))throw new DomainException('Level již není dostupný. Obnovte stránku.');
        $params=[];$old=null;$next=null;$insert=false;
        if($type==='novy_level'){
            $name=uk_text($d,'hodnota',80);$position=filter_var($d['poradi']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>count($ids)+1]]);
            if($position===false)throw new DomainException('Vyberte platné pořadí nového levelu.');
            // Otisk struktury zabrani opakovanemu vlozeni po ztrate odpovedi nebo soubehu spravcu.
            $fingerprint=hash('sha256',json_encode($levels,JSON_THROW_ON_ERROR));
            if(!hash_equals($fingerprint,(string)($d['puvodni']??'')))throw new DomainException('Seznam levelů se změnil. Obnovte stránku.');
            uk_sql($db,"UPDATE uk_level SET nazev=IF(nazev=CONCAT('Level ',poradi),CONCAT('Level ',poradi+1),nazev),poradi=poradi+1 WHERE poradi>=? ORDER BY poradi DESC",[$position]);
            uk_sql($db,'INSERT INTO uk_level(nazev,poradi) VALUES(?,?)',[$name,(int)$position]);
            $next=['id'=>(int)$db->insert_id,'nazev'=>$name,'poradi'=>(int)$position];$insert=true;
        }elseif(in_array($type,['role','schopnost','pravidlo'],true)){
            $value=$d['hodnota']??null;$previous=$d['puvodni']??null;
            if(!in_array($value,[0,1],true)||!in_array($previous,[0,1],true))throw new DomainException('Neplatný stav přepínače.');
            if($type==='role'){
                if(!uk_sql($db,'SELECT 1 FROM cis_role WHERE id_role=? AND aktivni=1',[$role])->get_result()->num_rows)throw new DomainException('Role není aktivní.');
                $select='SELECT 1 FROM uk_level_role WHERE level_id=? AND role_id=?';$params=[$level,$role];
                $add='INSERT INTO uk_level_role(level_id,role_id) VALUES(?,?)';$remove='DELETE FROM uk_level_role WHERE level_id=? AND role_id=?';
            }elseif($type==='schopnost'){
                if(!isset(uk_schopnosti_akce()[$action]))throw new DomainException('Neplatná schopnost.');
                $select='SELECT 1 FROM uk_level_schopnost WHERE level_id=? AND akce=?';$params=[$level,$action];
                $add='INSERT INTO uk_level_schopnost(level_id,akce) VALUES(?,?)';$remove='DELETE FROM uk_level_schopnost WHERE level_id=? AND akce=?';
            }else{
                if(!in_array($target,$ids,true)||!isset(uk_pravidla_akce()[$action]))throw new DomainException('Neplatný vztah levelů.');
                $select='SELECT 1 FROM uk_pravidlo WHERE zdroj=? AND cil=? AND akce=?';$params=[$level,$target,$action];
                $add='INSERT INTO uk_pravidlo(zdroj,cil,akce) VALUES(?,?,?)';$remove='DELETE FROM uk_pravidlo WHERE zdroj=? AND cil=? AND akce=?';
            }
            $old=uk_sql($db,$select,$params)->get_result()->num_rows?1:0;$next=$value;
            // Shodny cil uz je ulozeny; opakovany pozadavek nic neprepise a netvori dalsi audit.
            if($old!==$next&&$old!==$previous)throw new DomainException('Tuto volbu mezitím změnil jiný správce. Obnovte stránku.');
            if($old!==$next)uk_sql($db,$next?$add:$remove,$params);
        }else{
            if($type==='nazev'){
                $old=uk_sql($db,'SELECT nazev FROM uk_level WHERE id=?',[$level])->get_result()->fetch_assoc()['nazev'];
                $next=uk_text($d,'hodnota',80);$update='UPDATE uk_level SET nazev=? WHERE id=?';$params=[$next,$level];
            }else{
                $settings=uk_sql($db,'SELECT limit_hodin,vedeni_level FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc();
                $old=(int)$settings[$type];
                $next=filter_var($d['hodnota']??null,FILTER_VALIDATE_INT);
                if($next===false||($type==='limit_hodin'&&($next<1||$next>8760))||($type==='vedeni_level'&&!in_array($next,$ids,true)))throw new DomainException('Neplatná hodnota nastavení.');
                $update=$type==='limit_hodin'?'UPDATE uk_nastaveni SET limit_hodin=? WHERE id=1':'UPDATE uk_nastaveni SET vedeni_level=? WHERE id=1';$params=[$next];
            }
            if($old!==$next&&(string)$old!==(string)($d['puvodni']??''))throw new DomainException('Toto pole mezitím změnil jiný správce. Obnovte stránku.');
            if($old!==$next)uk_sql($db,$update,$params);
        }
        if($insert||$old!==$next)uk_sql($db,'INSERT INTO uk_sprava_historie(akter,akce,data) VALUES(?,?,?)',[$user,'polozka',json_encode(['typ'=>$type,'level'=>$level,'cil'=>$target,'role'=>$role,'akce'=>$action,'pred'=>$old,'po'=>$next],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $db->commit();return ['hodnota'=>$next,'obnovit'=>$insert];
    }catch(Throwable $e){$db->rollback();throw $e;}
}
