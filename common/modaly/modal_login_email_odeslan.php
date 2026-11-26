<?php
declare(strict_types=1);
/* Zobrazí skutečný termín e-mailu a pro ověření profilu pojmenuje původně požadovaný prohlížeč. */
require_once __DIR__.'/../lib/telefon_vstup.php';
$sent=(array)($_SESSION['cb_login_email_odeslan']??[]);
$purpose=(string)($sent['ucel']??'login');$deadline=(string)($sent['platnost_do']??'');
$browser=(string)($sent['prohlizec']??'');if(!in_array($browser,cb_prohlizec_nazvy(),true))$browser='';
?>
<div class="modal-overlay" role="status" aria-live="polite"><div class="modal modal-telefon-volba">
<p><strong>Zkontrolujte email</strong></p>
<?php if(!empty($_SESSION['cb_flash'])): ?><p role="alert"><?= h((string)$_SESSION['cb_flash']) ?></p><?php unset($_SESSION['cb_flash']);endif; ?>
<p><?= match($purpose){'login'=>'Přihlašovací odkaz','profil'=>'Ověřovací odkaz','zmena_telefonu'=>'Odkaz ke změně registrovaného telefonu',default=>'Odkaz k registraci mobilního telefonu'} ?> jsme odeslali na <strong><?= h((string)($sent['email']??'')) ?></strong>.</p>
<?php if($purpose==='profil'): ?>
<p>Jděte do emailu a otevřete ověřovací odkaz <strong><?= $browser!==''?'v prohlížeči '.h($browser):'v prohlížeči, ze kterého jste ověření zahájili' ?></strong>. Pokud se odkaz otevře v jiném prohlížeči, zkopírujte původní odkaz z emailu do <?= $browser!==''?'prohlížeče '.h($browser):'ověřovaného prohlížeče' ?>.</p>
<p>Dosavadní ověřené prohlížeče zůstávají platné.</p>
<?php else: ?><p>Otevřete email a pokračujte <?= $purpose==='login'?'v přihlášení':'na telefonu, který chcete registrovat' ?>. Zkontrolujte také nevyžádanou poštu.</p><?php endif; ?>
<?php if($deadline!==''): ?><p>Odkaz platí do <strong><?= h(cb_odkaz_plati_do($deadline)) ?></strong>.</p><?php endif; ?>
<?php if(!empty($_SESSION['cb_email_opakovat']) || !empty($_SESSION['cb_vstup_volba'])): ?>
<form method="post" action="<?= h(cb_root_url('common/lib/'.match($purpose){'parovani'=>'registrace_email_odeslat.php','profil'=>'profil_email_odeslat.php','zmena_telefonu'=>'vymena_email_odeslat.php',default=>'prihlaseni_email_odeslat.php'})) ?>"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><button class="modal-btn" type="submit">Odeslat email znovu</button></form>
<?php endif; ?>
<a class="modal-btn" href="<?= h(cb_root_url('?zavrit_telefon=1')) ?>">Zpět k přihlášení</a>
</div></div>
