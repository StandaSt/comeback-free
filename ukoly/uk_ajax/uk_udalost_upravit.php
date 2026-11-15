<?php
/* Zapis zmeny udalosti nebo vybrane casti serie po overeni autora, verze a CSRF. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_kalendar_http.php';
require_once __DIR__.'/../uk_lib/uk_udalost_upravit.php';
uk_kalendar_http(static fn(mysqli $db,int $user)=>uk_udalost_upravit($db,$user,$_POST));
