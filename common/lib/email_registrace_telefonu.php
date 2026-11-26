<?php
declare(strict_types=1);
/* Jednoúčelový e-mail první registrace telefonu, s QR a přímým odkazem na cílovém mobilu. */
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/email_qr.php';
require_once __DIR__.'/telefon_vstup.php';

/** Text a tlačítko se týkají výhradně první registrace, nikdy výměny nebo přihlášení. */
function cb_email_registrace_telefonu(string $email,string $url,string $deadline,array $audit=[]): void
{
    $title='Registrace mobilního telefonu do IS Comeback';$until=cb_odkaz_plati_do($deadline);
    $text="Zaregistrujte svůj mobilní telefon do IS Comeback.\n\nČtete email na telefonu který chcete registrovat?\nRegistrovat z mobilu: ".$url."\n\nJinak načtěte QR kód z tohoto emailu mobilem.\nOdkaz platí do ".$until.".\nPokud jste o registraci nežádali, email ignorujte.";
    $html='<h2>'.$title.'</h2><p>Zaregistrujte svůj mobilní telefon do IS Comeback.</p><p>Čtete email na telefonu který chcete registrovat?</p><p><a href="'.h($url).'">Registrovat z mobilu</a></p><p>Jinak načtěte tento QR kód mobilem:</p><p><img src="cid:registrace-telefonu" width="280" height="280" alt="QR pro první registraci telefonu"></p><p>Odkaz platí do <strong>'.h($until).'</strong>.</p><p>Pokud jste o registraci nežádali, email ignorujte.</p>';
    cb_mail_send('hr',$email,$title,$html,$text,[['content'=>cb_email_qr_png($url),'name'=>'registrace.png','type'=>'image/png','cid'=>'registrace-telefonu']],[],$audit);
}
