<?php
declare(strict_types=1);
/* Ověří pouze e-mail první registrace; nikdy nenahrazuje existující telefon. */
const CB_TELEFON_EMAIL_UCEL='parovani';
const CB_TELEFON_EMAIL_VSTUP='registrace_email_vstup.php';
require __DIR__.'/telefon_email_stranka.php';
