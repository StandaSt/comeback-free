<?php
/* HTTP obsluha uk_sprava_ulozit: overeni session, CSRF a predani jedine aplikacni operaci. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_odpoved.php';
require_once __DIR__.'/../uk_lib/uk_sprava.php';
uk_odpoved('sprava',static function(mysqli $db,int $user){return uk_sprava_ulozit($db,$user,$_POST);});

