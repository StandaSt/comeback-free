<?php
declare(strict_types=1);
/* Jednoúčelový přihlašovací e-mail; tento odkaz nikdy nepovoluje změnu registrovaného telefonu. */
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/telefon_vstup.php';

/** Přihlašovací šablona přijímá pouze účel login a zobrazuje skutečný uložený termín. */
function cb_email_login_odeslat(string $email,string $odkaz,string $ucel='login',array $audit=[],string $deadline=''): void
{
    if($ucel!=='login' || $deadline==='')throw new InvalidArgumentException('Přihlašovací e-mail vyžaduje vlastní účel a termín.');
    $title='Přihlášení do IS Comeback';$until=cb_odkaz_plati_do($deadline);
    $text=$title."\n\nPro vstup použijte přihlašovací odkaz:\n".$odkaz."\n\nOdkaz platí do ".$until.".\nPokud jste o přihlášení nežádali, email ignorujte.";
    $html='<h2>'.$title.'</h2><p>Pro vstup použijte přihlašovací odkaz:</p><p><a href="'.h($odkaz).'">Přihlásit do IS Comeback</a></p><p>Odkaz platí do <strong>'.h($until).'</strong>.</p><p>Pokud jste o přihlášení nežádali, email ignorujte.</p>';
    cb_mail_send('hr',$email,$title,$html,$text,[],[],$audit);
}
