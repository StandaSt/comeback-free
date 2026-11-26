<?php
declare(strict_types=1);
/* Výslovná žádost Mám nový telefon; původní registrace zůstává platná. */
require_once __DIR__.'/telefon_odeslani_boot.php';
cb_telefon_odeslat_pozadavek('zmena_telefonu');
