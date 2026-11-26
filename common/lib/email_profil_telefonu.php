<?php
declare(strict_types=1);
/* E-mail dokončení ověření konkrétního prohlížeče; název pochází z původního požadavku, ostatní profily zůstanou platné. */
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/email_qr.php';
require_once __DIR__.'/telefon_vstup.php';

/** Odkaz je nutné otevřít v přidávaném prohlížeči, protože prohlížeče mezi sebou cookies nesdílejí. */
function cb_email_profil_telefonu(string $email,string $url,string $deadline,array $audit=[],string $browser=''): void
{
    $browser=in_array($browser,cb_prohlizec_nazvy(),true)?$browser:'';
    $title='Ověření prohlížeče'.($browser!==''?' '.$browser:'').' v IS Comeback';$until=cb_odkaz_plati_do($deadline);
    $intro='Dokončete ověření dalšího prohlížeče na svém registrovaném telefonu. Dosavadní ověřené prohlížeče zůstávají platné.';
    $guide='Otevřete tento odkaz '.($browser!==''?'v prohlížeči '.$browser:'v prohlížeči, ze kterého jste ověření zahájili').'. Pokud se odkaz otevře v jiném prohlížeči, zkopírujte původní odkaz z tohoto emailu do ověřovaného prohlížeče.';
    $button='Dokončit ověření'.($browser!==''?' prohlížeče '.$browser:' prohlížeče');
    $text=$intro."\n\n".$guide."\n".$button.': '.$url."\n\nOdkaz platí do ".$until.".\nPokud jste o ověření nežádali, email ignorujte.";
    $html='<h2>'.h($title).'</h2><p>'.$intro.'</p><p>'.h($guide).'</p><p><a href="'.h($url).'">'.h($button).'</a></p><p><img src="cid:profil-telefonu" width="280" height="280" alt="QR pro ověření prohlížeče"></p><p>Odkaz platí do <strong>'.h($until).'</strong>.</p><p>Pokud jste o ověření nežádali, email ignorujte.</p>';
    cb_mail_send('hr',$email,$title,$html,$text,[['content'=>cb_email_qr_png($url),'name'=>'prohlizec.png','type'=>'image/png','cid'=>'profil-telefonu']],[],$audit);
}
