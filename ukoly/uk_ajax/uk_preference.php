<?php
/* Nastaveni vlastnich pripominek nemeni povinna pracovni upozorneni. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_odpoved.php';
uk_odpoved('kalendar',static function(mysqli $db,int $user){
    if(!uk_muze_kalendar($db,$user))throw new DomainException('Nemáte právo ke kalendáři.');
    $hours=filter_var($_POST['pripominka_hodin']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>8760]]);
    if($hours===false)throw new DomainException('Neplatný předstih připomínky.');
    uk_sql($db,'INSERT INTO uk_preference(uzivatel,pripominka_hodin,pripominky) VALUES(?,?,?) ON DUPLICATE KEY UPDATE pripominka_hodin=VALUES(pripominka_hodin),pripominky=VALUES(pripominky)',[$user,$hours,empty($_POST['pripominky'])?0:1]);
});
