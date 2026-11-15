<?php
/* Vytvoreni udalosti s JSON odpovedi pro modal a puvodnim navratem pro bezny formular. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_kalendar_http.php';
require_once __DIR__.'/../uk_lib/uk_udalost.php';
uk_kalendar_http(static function(mysqli $db,int $user){return uk_udalost_vytvorit($db,$user,$_POST);});

