<?php
/* Ulozeni serverem overenych zdrojovych priloh jako nemennych podkladu ukolu. */
declare(strict_types=1);
require_once __DIR__.'/uk_priloha_nahrat.php';
// Generator zdroje drzi v pameti vzdy jen jednu prilohu; soubory pri rollbacku uklizi volajici.
function uk_zdroj_prilohy(mysqli $db,int $task,int $user,iterable $files,array &$created): void
{
    $dir=uk_prilohy_adresar();if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Úložiště podkladů není dostupné.');
    $total=0;$count=0;
    foreach($files as $file){
        $content=$file['obsah'];$size=strlen($content);$total+=$size;
        if(++$count>30||$total>50*1024*1024||$size>20*1024*1024)throw new DomainException('Podklady překračují limit: 30 souborů, 20 MB na soubor a 50 MB celkem.');
        $stored=bin2hex(random_bytes(32));$path=$dir.'/'.$stored;$created[]=$path;
        if(file_put_contents($path,$content,LOCK_EX)!==$size)throw new RuntimeException('Podklad se nepodařilo uložit.');
        $name=mb_substr(basename(str_replace('\\','/',(string)$file['nazev'])),0,200);
        uk_sql($db,'INSERT INTO uk_priloha(zadani,autor,nazev,soubor,mime,velikost) VALUES(?,?,?,?,?,?)',[$task,$user,$name,$stored,'application/octet-stream',$size]);
    }
}
