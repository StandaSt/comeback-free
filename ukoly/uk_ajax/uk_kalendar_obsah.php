<?php
/* Cte pouze obsah kalendare pro obnovu po formulari; neprovadi zadny zapis. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_zobrazeni.php';
header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store');
try{[$db,$user]=uk_http(false);require __DIR__.'/../uk_pages/uk_kalendar.php';}
catch(Throwable $e){http_response_code(403);echo '<p class="uk-alert">Kalendář se nepodařilo načíst. Obnovte stránku.</p>';}
