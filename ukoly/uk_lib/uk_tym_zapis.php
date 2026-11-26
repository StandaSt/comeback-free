<?php
/* Co-Tým: společné zamykání, transakce, historie a přepočet projektu. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
require_once __DIR__.'/uk_stavy.php';

/** Neměnnou vazbu čteme před transakcí, aby čekání na zámek nezastarávalo její čtecí snímek. */
function uk_tym_koren_zadani(mysqli $db,int $id): int
{
    $r=uk_sql($db,'SELECT COALESCE(projekt_id,id) koren FROM uk_zadani WHERE id=?',[$id])->get_result()->fetch_assoc();
    if(!$r)throw new DomainException('Zadání není dostupné.');
    return (int)$r['koren'];
}

/** Projekt se zamyká před úkolem, ostatní údaje načítáme až po zámku. */
function uk_tym_zamknout(mysqli $db,int $id,int $root): array
{
    if ($id !== $root) uk_sql($db,'SELECT id FROM uk_zadani WHERE id=? FOR UPDATE',[$root]);
    $t=uk_sql($db,'SELECT * FROM uk_zadani WHERE id=? FOR UPDATE',[$id])->get_result()->fetch_assoc();
    if(!$t)throw new DomainException('Zadání není dostupné.');return $t;
}

/** Zapis stale znovu overi aktualni clenstvi a verzi uvnitr transakce. */
function uk_tym_zmenit(mysqli $db,array $a,array $d,callable $operation): int
{
    $id = (int)($d['id'] ?? 0);
    $root = uk_tym_koren_zadani($db, $id);
    $db->begin_transaction();
    try{
        $t=uk_tym_zamknout($db,$id,$root);
        if((int)$t['verze']!==(int)($d['verze']??0))throw new DomainException('Zadání se mezitím změnilo. Obnovte stránku.');
        if($t['stav']==='uzavreno')throw new DomainException('Zadání je již uzavřené.');
        $c=uk_tym_kontext($db,(int)$t['id'],$a);
        // I spravce smi zapisovat pouze do vetve aktualniho zadani, nikdy do ciziho ukolu.
        $branch=(int)($d['prideleni']??0);
        if($branch){$valid=false;foreach($c['prideleni'] as $p)if((int)$p['id']===$branch&&(int)$p['zadani']===(int)$t['id'])$valid=true;if(!$valid)throw new DomainException('Neplatné přidělení.');}
        $operation($t,$c);
        uk_sql($db,'UPDATE uk_zadani SET verze=verze+1,zmeneno=NOW() WHERE id=?',[(int)$t['id']]);
        if($t['projekt_id']){
            $after=uk_sql($db,'SELECT procenta FROM uk_zadani WHERE id=?',[(int)$t['id']])->get_result()->fetch_assoc();
            if((int)$after['procenta']!==(int)$t['procenta'])uk_tym_projekt_procenta($db,(int)$t['projekt_id']);
        }
        $db->commit();return (int)$t['id'];
    }catch(Throwable $e){$db->rollback();throw $e;}
}

/** Procenta projektu jsou prumer; explicitni korekce zadavatele je viditelna az do dalsi prace na ukolu. */
function uk_tym_projekt_procenta(mysqli $db,int $id): void
{
    uk_sql($db,'UPDATE uk_zadani p JOIN (SELECT projekt_id,ROUND(AVG(procenta)) n FROM uk_zadani WHERE projekt_id=? GROUP BY projekt_id) x ON x.projekt_id=p.id SET p.procenta=x.n,p.procenta_rucne=NULL,p.verze=p.verze+1,p.zmeneno=NOW() WHERE p.id=?',[$id,$id]);
}

/** Ulozi obsah spolu s vetvi, aby predani externistovi neotevrelo starsi interní komunikaci. */
function uk_tym_historie(mysqli $db,int $id,array $a,string $action,string $text,array $meta=[],?int $branch=null): void
{
    uk_sql($db,'INSERT INTO uk_historie(zadani,akter,akter_typ,akce,obsah,data,prideleni) VALUES(?,?,?,?,?,?,?)',[$id,$a['id'],$a['typ'],$action,$text,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$branch]);
}

/** Vybere skutecne vlastni aktivni prideleni; potomci samotneho clena z nej nedelaji resitele. */
function uk_tym_vlastni_prideleni(array $a,array $c,int $id,bool $accepted=true): array
{
    $p=null;foreach($c['prideleni'] as $row)if((int)$row['id']===$id&&(int)$row['zadani']===(int)$c['zadani']['id'])$p=$row;
    if($p)foreach($c['ucastnici'] as $m)if((int)$m['prideleni']===$id&&$m['odebran']===null&&(!$accepted||$m['prijato']!==null)&&uk_tym_je($a,(int)$m['uzivatel_typ'],(int)$m['uzivatel']))return $p;
    throw new DomainException('Toto přidělení vám nepatří nebo není přijaté.');
}
