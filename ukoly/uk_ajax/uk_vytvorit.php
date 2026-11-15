<?php
/* HTTP obsluha uk_vytvorit: overeni session, CSRF a predani jedine aplikacni operaci. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_odpoved.php';
require_once __DIR__.'/../uk_lib/uk_zadani_vytvorit.php';
uk_odpoved('detail',static function(mysqli $db,int $user){return uk_zadani_vytvorit($db,$user,$_POST);});

