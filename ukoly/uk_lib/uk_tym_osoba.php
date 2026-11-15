<?php
/* Co-Tym: dvojice typ a ID rozlisuje ucty IS a externisty bez kopirovani HR. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
require_once __DIR__.'/../../common/db/db_prava.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';

/** Stabilni klic pro mapy i hodnoty formulare; do SQL vzdy predavame oddelene parametry. */
function uk_tym_klic(array $a): string { return (int)$a['typ'].':'.(int)$a['id']; }

/** Zkontroluje cely format identity, aby neproslo implicitni pretypovani podvrzeneho vstupu. */
function uk_tym_osoba_klic(string $key): array
{
    if(!preg_match('/^([12]):([1-9][0-9]{0,9})$/D',$key,$m))throw new DomainException('Neplatná osoba.');
    return ['typ'=>(int)$m[1],'id'=>(int)$m[2]];
}

/** Nacte aktualni identitu a prava; stejne ID ve dvou tabulkach se nikdy neslouci. */
function uk_tym_osoba(mysqli $db,int $typ,int $id): ?array
{
    if($typ===1){
        $p=uk_sql($db,'SELECT p.id_user id,p.id_firma firma_id,'.cb_osoba_jmeno_sql('p.id_person').' jmeno,u.email FROM hr_person p JOIN user u ON u.id_user=p.id_user WHERE p.id_user=? AND p.aktivni=1 AND p.testovaci=0',[$id])->get_result()->fetch_assoc();
        if(!$p)return null;
        $r=cb_db_prava_cti($db,$id);
        if(empty($r['prava'][500])||empty($r['prava_stav'][500]))return null;
        $p['prava']=[];
        foreach(uk_tym_prava() as $name=>$right)$p['prava'][$name]=!empty($r['prava'][$right])&&!empty($r['prava_stav'][$right]);
    }elseif($typ===2){
        $p=uk_sql($db,'SELECT * FROM uk_externista WHERE id=? AND aktivni=1',[$id])->get_result()->fetch_assoc();
        if(!$p)return null;
        $p['prava']=[];foreach(uk_tym_prava() as $name=>$right)$p['prava'][$name]=(bool)$p[$name];
    }else return null;
    unset($p['heslo_hash']);$p['typ']=$typ;$p['id']=(int)$p['id'];$p['firma_id']=(int)$p['firma_id'];
    if($p['prava']['zaklada_projekty'])$p['prava']['zaklada_ukoly']=true;
    return $p;
}

/** Ukoly vyuzivaji existujici prava 501/503/504; nove ID maji jen projekty a pozvanky. */
function uk_tym_prava(): array
{
    return ['zaklada_projekty'=>510,'zaklada_ukoly'=>501,'predava_ukoly'=>503,'resi_projekty'=>513,'resi_ukoly'=>504,'zve_lidi'=>515];
}

/** Objektove opravneni se kontroluje zvlast; schopnost sama neotevira zadny cizi projekt. */
function uk_tym_vyzaduj_pravo(array $a,string $name): void
{
    if(empty($a['prava'][$name]))throw new DomainException('K této akci nemáte oprávnění.');
}
