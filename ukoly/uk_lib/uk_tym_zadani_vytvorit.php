<?php
/* Co-Tým: vytvoření zadání s ověřenými řešiteli, termínem a případnými zdrojovými přílohami. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';
require_once __DIR__.'/uk_tym_oznameni.php';
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';

/** Cil musi byt v povolenem adresari a mit schopnost prijmout dany typ prace. */
function uk_tym_prijemci_overit(mysqli $db,array $a,array $keys,string $type): array
{
    if(!$keys||count($keys)>100)throw new DomainException('Vyberte jednoho až 100 řešitelů.');
    if($type==='projekt'&&count($keys)!==1)throw new DomainException('Projekt přebírá právě jeden člověk.');
    $allowed=[];foreach(uk_tym_adresar($db,$a) as $p)$allowed[uk_tym_klic($p)]=$p;
    $out=[];
    foreach(array_unique($keys) as $key){
        $ref=uk_tym_osoba_klic((string)$key);
        if(!isset($allowed[$key]))throw new DomainException('Řešitel není ve vašem povoleném okruhu.');
        $person=$allowed[$key];
        if(!$person)throw new DomainException('Řešitel nemá aktivní přístup do Co-Týmu.');
        uk_tym_vyzaduj_pravo($person,$type==='projekt'?'resi_projekty':'resi_ukoly');$out[]=$person;
    }
    return $out;
}

/** Vytvoreni vetve nemeni identitu autora zadani; predani zustava dohledatelne. */
function uk_tym_prideleni_vlozit(mysqli $db,int $task,array $a,array $people,?int $parent=null): int
{
    uk_sql($db,'INSERT INTO uk_prideleni(zadani,nadrazene_id,zadal,zadal_typ,firma_id) VALUES(?,?,?,?,?)',[$task,$parent,$a['id'],$a['typ'],$a['firma_id']]);
    $id=(int)$db->insert_id;
    foreach($people as $p)uk_sql($db,'INSERT INTO uk_ucastnik(prideleni,uzivatel,uzivatel_typ) VALUES(?,?,?)',[$id,$p['id'],$p['typ']]);
    return $id;
}

/** Jedna transakce vytvori cele zadani; opakovane odeslani vrati puvodni klientsky identifikator. */
function uk_tym_vytvorit(mysqli $db,array $a,array $d,?array $source=null): int
{
    $type=(string)($d['typ']??'ukol');if(!in_array($type,['projekt','ukol'],true))throw new DomainException('Neplatný typ.');
    uk_tym_vyzaduj_pravo($a,$type==='projekt'?'zaklada_projekty':'zaklada_ukoly');
    $title=uk_text($d,'nazev',200);$body=uk_text($d,'popis',20000,false);$due=uk_datum((string)($d['termin']??''),$type==='projekt');
    $client=uk_text($d,'klient_id',60);if(!preg_match('/^[a-f0-9]{36}$/D',$client))throw new DomainException('Obnovte formulář.');
    $people=uk_tym_prijemci_overit($db,$a,(array)($d['prijemci']??[]),$type);
    $project=(int)($d['projekt_id']??0);if($type==='projekt'&&$project)throw new DomainException('Projekt nelze vložit do projektu.');
    if ($project && uk_tym_koren_zadani($db, $project) !== $project) throw new DomainException('Úkol nelze vložit do dalšího úkolu.');
    $created=[];$db->begin_transaction();
    try{
        if($project){
            $p=uk_tym_zamknout($db,$project,$project);$c=uk_tym_kontext($db,$project,$a);
            if($p['typ']!=='projekt'||in_array($p['stav'],['hotovo','uzavreno'],true)||(!uk_tym_autor($a,$p)&&!$c['pristup']['resi']))throw new DomainException('Projekt nemůžete rozdělovat.');
            if($due!==null&&$due>$p['termin'])throw new DomainException('Termín úkolu nesmí být pozdější než termín projektu.');
            $due??=$p['termin'];
        }
        $old=uk_sql($db,'SELECT id FROM uk_zadani WHERE zadavatel=? AND klient_id=?',[$a['id'],$a['typ'].':'.$client])->get_result()->fetch_assoc();
        if($old){$db->commit();return (int)$old['id'];}
        uk_sql($db,'INSERT INTO uk_zadani(typ,nazev,popis,zadavatel,zadavatel_typ,odpovedny,odpovedny_typ,termin,klient_id,firma_id,projekt_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$type,$title,$body,$a['id'],$a['typ'],$a['id'],$a['typ'],$due,$a['typ'].':'.$client,$a['firma_id'],$project?:null]);
        $id=(int)$db->insert_id;$branch=uk_tym_prideleni_vlozit($db,$id,$a,$people);
        if(isset($source['typ'])){
            uk_sql($db,'UPDATE uk_zadani SET zdroj_typ=?,zdroj_klic=?,zdroj_data=? WHERE id=?',[$source['typ'],$source['klic']??null,json_encode($source['data'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id]);
        }
        // Kopie přílohy patří ke stejné větvi jako přidělení úkolu a potvrzuje se s ním.
        if(isset($source['prilohy'])){
            require_once __DIR__.'/uk_zdroj_prilohy.php';uk_zdroj_prilohy($db,$id,$a['id'],($source['prilohy'])(),$created);
            uk_sql($db,'UPDATE uk_priloha SET prideleni=? WHERE zadani=?',[$branch,$id]);
        }
        uk_tym_historie($db,$id,$a,'vytvoreno',$body,['termin'=>$due]);
        uk_tym_oznameni($db,$a,$id,$type==='projekt'?'projekt_zadani':'zadani','tym-nove:'.$id,$people,$branch);
        if($project)uk_tym_projekt_procenta($db,$project);
        $db->commit();return $id;
    }catch(Throwable $e){$db->rollback();foreach($created as $path)if(is_file($path))unlink($path);throw $e;}
}
