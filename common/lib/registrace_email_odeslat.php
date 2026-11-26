<?php
declare(strict_types=1);
/* Žádá pouze první registraci účtu bez platně registrovaného telefonu. */
require_once __DIR__.'/telefon_odeslani_boot.php';
cb_telefon_odeslat_pozadavek('parovani');
