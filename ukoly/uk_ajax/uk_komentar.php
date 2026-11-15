<?php
/* HTTP obsluha uk_komentar: overeni session, CSRF a predani jedine aplikacni operaci. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_odpoved.php';
require_once __DIR__.'/../uk_lib/uk_komentar_pridat.php';
uk_odpoved('detail',static function(mysqli $db,int $user){return uk_komentar_pridat($db,$user,$_POST);});

