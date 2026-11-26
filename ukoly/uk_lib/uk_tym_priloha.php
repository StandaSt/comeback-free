<?php
/* Co-Tym: soukrome prilohy s kontrolou MIME, vetve a aktualniho clenstvi pri kazdem stazeni. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';
require_once __DIR__.'/uk_tym_oznameni.php';

/** Neverejne uloziste je mimo www; databaze nikdy neobsahuje uzivatelem zvolenou cestu. */
function uk_tym_prilohy_cesta(): string { return dirname(__DIR__,3).'/data/ukoly/prilohy'; }

/** Selhani transakce odstrani pouze soubor vytvoreny touto operaci. */
function uk_tym_priloha_nahrat(mysqli $db,array $a,array $d,array $file): int
{
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))throw new DomainException('Vyberte přílohu do 20 MB.');
    $size=filesize($file['tmp_name']);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if(!$size||$size>20*1024*1024||!in_array($mime,['application/pdf','image/png','image/jpeg','image/webp','text/plain'],true))throw new DomainException('Povoleny jsou PDF, obrázky a text do 20 MB.');
    $name=uk_text(['nazev'=>basename(str_replace('\\','/',(string)$file['name']))],'nazev',200);
    $stored=bin2hex(random_bytes(32));$path=uk_tym_prilohy_cesta().'/'.$stored;
    try{return uk_tym_zmenit($db,$a,$d,static function(array $t,array $c)use($db,$a,$d,$file,$size,$mime,$name,$stored,$path):void{
        $branch=(int)($d['prideleni']??0);
        if(!$c['pristup']['plny']&&!($branch===0&&!empty($c['pristup']['spolecne'])))uk_tym_vlastni_prideleni($a,$c,$branch,false);
        if(!is_dir(dirname($path))&&!mkdir(dirname($path),0700,true))throw new RuntimeException('Úložiště není dostupné.');
        if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('Přílohu nelze uložit.');
        uk_sql($db,'INSERT INTO uk_priloha(zadani,autor,autor_typ,prideleni,nazev,soubor,mime,velikost) VALUES(?,?,?,?,?,?,?,?)',[(int)$t['id'],$a['id'],$a['typ'],$branch?:null,$name,$stored,$mime,(int)$size]);
        uk_tym_historie($db,(int)$t['id'],$a,'priloha',$name,[],$branch?:null);
        uk_tym_oznamit_zmenu($db,$a,$c,'priloha',$branch?:null);
    });}catch(Throwable $e){if(is_file($path))unlink($path);throw $e;}
}
