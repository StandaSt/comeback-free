<?php
/* HTTP obsluha upravy zadani zachovava vsechny pracovni vazby. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_odpoved.php';
require_once __DIR__.'/../uk_lib/uk_zadani_upravit.php';
uk_odpoved('detail',static fn(mysqli $db,int $user)=>uk_zadani_upravit($db,$user,$_POST));
