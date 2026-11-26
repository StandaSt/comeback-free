<?php
declare(strict_types=1);
/* Vyžádá pouze přidání ověřeného profilu stávajícího telefonu, bez rušení ostatních registrací. */
require_once __DIR__.'/telefon_odeslani_boot.php';
cb_telefon_odeslat_pozadavek('profil');
