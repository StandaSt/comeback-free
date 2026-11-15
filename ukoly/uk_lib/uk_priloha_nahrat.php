<?php
/* Overeny upload do neverejneho uloziste; selhani DB odstrani pouze nove vytvoreny soubor. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_prilohy_adresar(): string {return dirname(__DIR__,3).'/data/ukoly/prilohy';}
function uk_priloha_nahrat(mysqli $db,int $user,array $d,array $file): int
{
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))throw new DomainException('Vyberte platný soubor.');
    $tmp=$file['tmp_name'];$size=filesize($tmp);if(!$size||$size>20*1024*1024)throw new DomainException('Příloha smí mít nejvýše 20 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed=['application/pdf','image/jpeg','image/png','image/webp','text/plain'];
    if(!in_array($mime,$allowed,true))throw new DomainException('Povoleny jsou PDF, JPG, PNG, WebP a textové soubory.');
    $name=uk_text(['nazev'=>basename(str_replace('\\','/',(string)$file['name']))],'nazev',200);
    $dir=uk_prilohy_adresar();if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Úložiště příloh není dostupné.');
    $stored=bin2hex(random_bytes(32));$path=$dir.'/'.$stored;
    try{
        return uk_transakce($db,$user,$d,static function($t)use($db,$user,$tmp,$size,$mime,$name,$stored,$path){
            if($t['stav']==='uzavreno')throw new DomainException('Uzavřený úkol nelze měnit.');
            if(!move_uploaded_file($tmp,$path))throw new RuntimeException('Přílohu nelze uložit.');
            uk_sql($db,'INSERT INTO uk_priloha(zadani,autor,nazev,soubor,mime,velikost) VALUES(?,?,?,?,?,?)',[(int)$t['id'],$user,$name,$stored,$mime,(int)$size]);
            uk_historii_vlozit($db,(int)$t['id'],$user,'priloha',$name);
        });
    }catch(Throwable $e){if(is_file($path))unlink($path);throw $e;}
}
