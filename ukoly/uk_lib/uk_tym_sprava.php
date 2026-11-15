<?php
/* Co-Tym: zmena intervalu upozorneni a prav externistu pouze v povolenem firemnim rozsahu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_auth.php';

/** Spravu globalnich intervalu ma pouze interni uzivatel s existujicim pravem spravy Ukolu. */
function uk_tym_spravce(mysqli $db,array $a): bool
{
    if($a['typ']!==1)return false;$r=cb_db_prava_cti($db,$a['id']);return !empty($r['prava'][507])&&!empty($r['prava_stav'][507]);
}

/** Rozsirena prava nelze rozdat nad vlastni schopnosti ani upravit externistu jine firmy. */
function uk_tym_externista_prava(mysqli $db,array $a,array $d): void
{
    uk_tym_vyzaduj_pravo($a,'zve_lidi');$id=(int)($d['externista']??0);
    if($a['typ']===2&&$a['id']===$id)throw new DomainException('Vlastní práva zde neměníte.');
    $p=uk_sql($db,'SELECT id FROM uk_externista WHERE id=? AND firma_id=?',[$id,$a['firma_id']])->get_result()->fetch_assoc();
    if(!$p)throw new DomainException('Externista není ve vaší firmě.');
    $params=[];$set=[];$meta=[];
    foreach(uk_tym_prava() as $name=>$right){$value=empty($d[$name])?0:1;if($value&&empty($a['prava'][$name]))throw new DomainException('Nemůžete přidělit právo, které sami nemáte.');$params[]=$value;$set[]=$name.'=?';$meta[$name]=$value;}
    $active=empty($d['aktivni'])?0:1;$params[]=$active;$params[]=$id;
    $db->begin_transaction();try{
        uk_sql($db,'UPDATE uk_externista SET '.implode(',',$set).',aktivni=?,auth_verze=auth_verze+1 WHERE id=?',$params);
        uk_sql($db,"INSERT INTO uk_sprava_historie(akter,akter_typ,akce,data) VALUES(?,?,'externista_prava',?)",[$a['id'],$a['typ'],json_encode(['externista'=>$id,'prava'=>$meta,'aktivni'=>$active],JSON_THROW_ON_ERROR)]);$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}

/** Intervaly jsou omezene, aby chybnou hodnotou neslo vypnout planovac ani zahltit frontu. */
function uk_tym_nastaveni_ulozit(mysqli $db,array $a,array $d): void
{
    if(!uk_tym_spravce($db,$a))throw new DomainException('Nemáte právo správy Co-Týmu.');
    $v=[];foreach(['stagnace_hodin','predstih_hodin','opakovani_hodin'] as $key){$n=filter_var($d[$key]??null,FILTER_VALIDATE_INT);if($n===false||$n<1||$n>8760)throw new DomainException('Interval musí být 1 až 8760 hodin.');$v[]=$n;}
    uk_sql($db,'UPDATE uk_nastaveni SET stagnace_hodin=?,predstih_hodin=?,opakovani_hodin=? WHERE id=1',$v);
    uk_sql($db,"INSERT INTO uk_sprava_historie(akter,akter_typ,akce,data) VALUES(?,?,'tym_intervaly',?)",[$a['id'],$a['typ'],json_encode($v,JSON_THROW_ON_ERROR)]);
}
