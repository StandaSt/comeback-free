<?php
/* Konfigurace levelu, roli a vztahu; stabilni ID zachova pravidla pri vlozeni nove urovne. */
declare(strict_types=1);
require_once __DIR__.'/uk_prava.php';
require_once __DIR__.'/uk_stavy.php';
function uk_pravidla_akce(): array
{
    return ['zadat'=>'Zadávat úkoly','pozadat'=>'Posílat požadavky','predat'=>'Předávat úkoly','kontrolovat'=>'Kontrolovat a zastupovat'];
}
// Schopnosti se vztahuji k celemu levelu; vztahova matice pak omezi cilove levely.
function uk_schopnosti_akce(): array
{
    return ['zadat'=>'Zadávat úkoly','pozadat'=>'Posílat požadavky','prijmout'=>'Přijímat a reagovat','predat'=>'Předávat','upravit'=>'Upravovat vlastní zadání','odebrat'=>'Odebírat jako zadavatel / zástupce','hotovo'=>'Označovat hotovo','kontrolovat'=>'Kontrolovat a zastupovat','uzavrit'=>'Potvrzovat uzavření','kalendar'=>'Používat kalendář'];
}
function uk_sprava_ulozit(mysqli $db,int $user,array $d): void
{
    if(!uk_ma_pravo($db,$user,507))throw new DomainException('Nemáte právo Správa úkolů.');
    $limit=filter_var($d['limit_hodin']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>8760]]);
    if($limit===false)throw new DomainException('Limit musí být 1 až 8760 hodin.');
    $db->begin_transaction();
    try{
        uk_sql($db,'SELECT id FROM uk_nastaveni WHERE id=1 FOR UPDATE');
        $levels=uk_sql($db,'SELECT * FROM uk_level ORDER BY poradi FOR UPDATE')->get_result()->fetch_all(MYSQLI_ASSOC);
        if(($d['uk_complete']??'')!=='1')throw new DomainException('Formulář není kompletní. Zkontrolujte limit max_input_vars PHP.');
        $before=['levely'=>$levels,'role'=>uk_sql($db,'SELECT * FROM uk_level_role')->get_result()->fetch_all(MYSQLI_ASSOC),'pravidla'=>uk_sql($db,'SELECT * FROM uk_pravidlo')->get_result()->fetch_all(MYSQLI_ASSOC),'nastaveni'=>uk_sql($db,'SELECT * FROM uk_nastaveni')->get_result()->fetch_all(MYSQLI_ASSOC),'schopnosti'=>uk_sql($db,'SELECT * FROM uk_level_schopnost')->get_result()->fetch_all(MYSQLI_ASSOC)];
        $stamp=hash('sha256',json_encode($before));
        if(!hash_equals($stamp,(string)($d['otisk']??'')))throw new DomainException('Nastavení změnil jiný správce. Obnovte stránku.');
        $roles=array_map('intval',array_column(uk_sql($db,'SELECT id_role FROM cis_role WHERE aktivni=1')->get_result()->fetch_all(MYSQLI_ASSOC),'id_role'));
        $ids=array_map('intval',array_column($levels,'id'));
        foreach($levels as $l){
            $id=(int)$l['id'];$name=uk_text(['nazev'=>$d['nazev'][$id]??''],'nazev',80);
            uk_sql($db,'UPDATE uk_level SET nazev=? WHERE id=?',[$name,$id]);
            uk_sql($db,'DELETE FROM uk_level_role WHERE level_id=?',[$id]);
            foreach(array_unique(array_map('intval',(array)($d['role'][$id]??[]))) as $role){
                if(!in_array($role,$roles,true))throw new DomainException('Neplatná přístupová role.');
                uk_sql($db,'INSERT INTO uk_level_role(level_id,role_id) VALUES(?,?)',[$id,$role]);
            }
        }
        uk_sql($db,'DELETE FROM uk_pravidlo');
        uk_sql($db,'DELETE FROM uk_level_schopnost');
        foreach((array)($d['schopnost']??[]) as $key=>$enabled){
            $parts=explode(':',(string)$key);if(count($parts)!==2)throw new DomainException('Neplatná schopnost.');
            [$level,$action]=$parts;$level=(int)$level;
            if(!in_array($level,$ids,true)||!isset(uk_schopnosti_akce()[$action]))throw new DomainException('Neplatná schopnost levelu.');
            uk_sql($db,'INSERT INTO uk_level_schopnost(level_id,akce) VALUES(?,?)',[$level,$action]);
        }
        foreach((array)($d['pravidlo']??[]) as $key=>$enabled){
            $parts=explode(':',(string)$key);if(count($parts)!==3)throw new DomainException('Neplatné pravidlo.');
            [$from,$to,$action]=$parts;$from=(int)$from;$to=(int)$to;
            if(!in_array($from,$ids,true)||!in_array($to,$ids,true)||!isset(uk_pravidla_akce()[$action]))throw new DomainException('Neplatný vztah levelů.');
            uk_sql($db,'INSERT INTO uk_pravidlo(zdroj,cil,akce) VALUES(?,?,?)',[$from,$to,$action]);
        }
        $lead=(int)($d['vedeni_level']??0);if(!in_array($lead,$ids,true))throw new DomainException('Vyberte level vedení.');
        uk_sql($db,'UPDATE uk_nastaveni SET limit_hodin=?,vedeni_level=? WHERE id=1',[(int)$limit,$lead]);
        $new=trim((string)($d['novy_level']??''));
        if($new!==''){
            $name=uk_text(['nazev'=>$new],'nazev',80);$pos=(int)($d['nove_poradi']??0);
            if($pos<1||$pos>count($levels)+1)throw new DomainException('Neplatné pořadí nového levelu.');
            // Sestupny posun neporusi unikatni poradi existujicich levelu.
            uk_sql($db,"UPDATE uk_level SET nazev=IF(nazev=CONCAT('Level ',poradi),CONCAT('Level ',poradi+1),nazev),poradi=poradi+1 WHERE poradi>=? ORDER BY poradi DESC",[$pos]);
            uk_sql($db,'INSERT INTO uk_level(nazev,poradi) VALUES(?,?)',[$name,$pos]);
        }
        uk_sql($db,'INSERT INTO uk_sprava_historie(akter,akce,data) VALUES(?,?,?)',[$user,'nastaveni',json_encode(['pred'=>$before,'po'=>['levely'=>uk_sql($db,'SELECT * FROM uk_level ORDER BY poradi')->get_result()->fetch_all(MYSQLI_ASSOC),'role'=>uk_sql($db,'SELECT * FROM uk_level_role')->get_result()->fetch_all(MYSQLI_ASSOC),'pravidla'=>uk_sql($db,'SELECT * FROM uk_pravidlo')->get_result()->fetch_all(MYSQLI_ASSOC),'schopnosti'=>uk_sql($db,'SELECT * FROM uk_level_schopnost')->get_result()->fetch_all(MYSQLI_ASSOC),'limit'=>$limit,'vedeni'=>$lead]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}
