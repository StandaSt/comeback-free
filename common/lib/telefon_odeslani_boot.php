<?php
declare(strict_types=1);
/* Načte společné zabezpečení jednoúčelových tlačítek; účel určuje výhradně vlastní vstupní soubor. */
require_once __DIR__.'/session_boot.php';
require_once __DIR__.'/app.php';
require_once __DIR__.'/system.php';
require_once __DIR__.'/../config/secrets.php';
require_once __DIR__.'/telefon_vstup.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
