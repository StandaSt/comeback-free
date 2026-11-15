<?php
/* Potvrzeni konkretniho vyskytu pozvanky; JSON chyba ponecha komentar ve formulari. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_kalendar_http.php';
require_once __DIR__.'/../uk_lib/uk_udalost.php';
uk_kalendar_http(static function(mysqli $db,int $user){return uk_udalost_odpovedet($db,$user,$_POST);});

