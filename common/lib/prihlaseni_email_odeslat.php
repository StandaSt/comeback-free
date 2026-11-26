<?php
declare(strict_types=1);
/* Odesílá pouze přihlašovací odkaz; nikdy nepovoluje registraci ani změnu telefonu. */
require_once __DIR__.'/telefon_odeslani_boot.php';
cb_telefon_odeslat_pozadavek('login');
