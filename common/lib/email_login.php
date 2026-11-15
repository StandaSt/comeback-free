<?php
declare(strict_types=1);

/* Sestaví patnáctiminutový e-mail pro přihlášení, první registraci nebo výslovnou změnu telefonu a předá ho SMTP odesílači. */
require_once __DIR__ . '/mailer.php';

/* Odesle pouze odkaz; heslo ani technicke udaje o uctu do zpravy nepatri. */
function cb_email_login_odeslat(string $email, string $odkaz, string $ucel = 'login', array $audit = []): void
{
    $pairing = in_array($ucel, ['parovani','zmena_telefonu'], true);
    $title = $pairing ? 'Ověření registrace telefonu do IS Comeback' : 'Přihlášení do IS Comeback bez mobilu';
    $instruction = $pairing ? 'Pro povolení registrace nebo výměny telefonu otevřete tento odkaz:' : 'Pro přihlášení otevřete tento odkaz:';
    if ($ucel === 'zmena_telefonu') {
        $title = 'Potvrzení změny telefonu do IS Comeback';
        $instruction = 'Vyžádali jste si ZMĚNU TELEFONU. Tento odkaz dovolí po dokončení nahradit dosavadní registrovaný telefon:';
    }
    $safeLink = htmlspecialchars($odkaz, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = $title . "\n\n" . $instruction . "\n" . $odkaz . "\n\n"
        . "Odkaz platí 15 minut od vyžádání a lze ho použít jen jednou.\n"
        . "Pokud jste o přihlášení nežádali, odkaz neotevírejte a nikomu jej nepřeposílejte.\n\nIS Comeback";
    $html = '<!doctype html><html lang="cs"><head><meta charset="utf-8"></head>'
        . '<body style="font-family:Arial,sans-serif;color:#1e293b;line-height:1.5">'
        . '<h2>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2><p>' . htmlspecialchars($instruction, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><a style="display:inline-block;padding:12px 22px;background:#e30613;color:white;border-radius:6px;text-decoration:none" href="'
        . $safeLink . '">' . ($pairing ? 'Povolit registraci telefonu' : 'Přihlásit do IS Comeback') . '</a></p>'
        . '<p>Odkaz platí <strong>15 minut od vyžádání</strong> a lze ho použít jen jednou.</p>'
        . '<p>Pokud jste o přihlášení nežádali, odkaz neotevírejte a nikomu jej nepřeposílejte.</p></body></html>';
    cb_mail_send('hr', $email, $title, $html, $text, [], [], $audit);
}
