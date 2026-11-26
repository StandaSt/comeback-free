<?php
declare(strict_types=1);
/* Jednoúčelový e-mail výměny registrovaného telefonu; všechny původní profily platí do ověření nového telefonu. */
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/email_qr.php';
require_once __DIR__.'/telefon_vstup.php';

/** Výměna má vlastní předmět, tlačítko i QR odkaz a neslučuje se s první registrací. */
function cb_email_vymena_telefonu(string $email,string $url,string $deadline,array $audit=[]): void
{
    $title='Změna registrovaného telefonu v IS Comeback';$until=cb_odkaz_plati_do($deadline);
    $text="Požádali jste o změnu registrovaného telefonu. Původní telefon zůstane platný až do dokončení výměny. Potom se zneplatní všechny dosavadní registrace a všechny jejich prohlížeče.\n\nČtete email na novém telefonu?\nZměnit mobil: ".$url."\n\nJinak načtěte QR kód z tohoto emailu novým mobilem.\nOdkaz platí do ".$until.".\nPokud jste o výměnu nežádali, email ignorujte.";
    $html='<h2>'.$title.'</h2><p>Požádali jste o změnu registrovaného telefonu. Původní telefon zůstane platný až do dokončení výměny. Potom se zneplatní všechny dosavadní registrace a všechny jejich prohlížeče.</p><p>Čtete email na novém telefonu?</p><p><a href="'.h($url).'">Změnit mobil</a></p><p>Jinak načtěte tento QR kód novým mobilem:</p><p><img src="cid:vymena-telefonu" width="280" height="280" alt="QR pro výměnu telefonu"></p><p>Odkaz platí do <strong>'.h($until).'</strong>.</p><p>Pokud jste o výměnu nežádali, email ignorujte.</p>';
    cb_mail_send('hr',$email,$title,$html,$text,[['content'=>cb_email_qr_png($url),'name'=>'vymena.png','type'=>'image/png','cid'=>'vymena-telefonu']],[],$audit);
}
