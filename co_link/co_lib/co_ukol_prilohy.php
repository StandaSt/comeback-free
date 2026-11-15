<?php
/* Overeni novych HTTP priloh k zadani; znovu pouziva kontrolu typu a nazvu z Co-Linku, nic neuklada. */
declare(strict_types=1);
require_once __DIR__.'/co_chyba.php';
require_once __DIR__.'/co_priloha_overit.php';
// Prijmeme pouze skutecne HTTP uploady; vsechny soubory overime pred zahajenim zapisu ukolu.
function co_ukol_prilohy(array $files): array
{
    if(!$files)return [];
    if(!isset($files['error'])||!is_array($files['error'])||count($files['error'])>30)throw new DomainException('K zadání lze připojit nejvýše 30 souborů.');
    $out=[];$total=0;
    foreach($files['error'] as $index=>$error){
        if($error===UPLOAD_ERR_NO_FILE)continue;
        $tmp=$files['tmp_name'][$index]??null;$name=$files['name'][$index]??null;
        if($error!==UPLOAD_ERR_OK||!is_string($tmp)||!is_string($name)||!is_uploaded_file($tmp))throw new DomainException('Přílohu se nepodařilo přijmout. Zkontrolujte velikost souboru.');
        $meta=co_priloha_overit($tmp,$name,20*1024*1024);$total+=$meta['velikost'];
        if($total>50*1024*1024)throw new DomainException('Přílohy překračují celkový limit 50 MB.');
        $out[]=['nazev'=>$meta['nazev'],'cesta'=>$tmp];
    }
    return $out;
}
