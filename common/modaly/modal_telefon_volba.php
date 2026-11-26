<?php
declare(strict_types=1);
/* Vysvětlí ověření dalšího prohlížeče; pouze při otevřené QR výzvě odmítne cizí telefon jménem vlastníka bez dalších voleb. */
require_once __DIR__.'/../lib/telefon_vstup.php';
require_once __DIR__.'/../lib/ochrana_crf.php';
$choiceError='';$choice=null;
try{
    $choice=cb_telefon_zadatel(db(),isset($telefonVyzva)?(string)$telefonVyzva:'');
    $choiceUser=$choice['user'];$choiceEmail=(string)$choiceUser['email'];
    $choiceForeign=cb_telefon_cizi_vlastnik(db(),(int)$choiceUser['id_user'],$choice['endpoint']);
    // Běžné volby po hesle zůstávají stejné; cizí mobil nesmí pokračovat z načtené QR výzvy.
    if(isset($telefonVyzva) && $choiceForeign)
        throw new DomainException(cb_telefon_cizi_zprava(db(),(int)$choiceUser['id_user'],false,$choice['endpoint']));
    $choiceRegistered=cb_duveryhodne_zarizeni_aktivni_id(db(),(int)$choiceUser['id_user'])>0;
    $choiceCurrent=cb_prohlizec_aktualni();
    $choiceBrowsers=$choiceRegistered && !$choiceForeign?cb_telefon_overene_prohlizece(db(),(int)$choiceUser['id_user']):['nazvy'=>[],'nezjistene'=>0];
}catch(Throwable $error){$choiceError=$error instanceof DomainException?$error->getMessage():'Volby přihlášení se nepodařilo načíst. Zkuste to znovu.';}
?>
<div class="modal-overlay" role="dialog" aria-modal="true" aria-label="Ověření vstupu"><div class="modal modal-telefon-volba">
<?php if($choiceError!==''): ?><p><?= h($choiceError) ?></p>
<?php else: ?>
<?php if(!empty($_SESSION['cb_flash'])): ?><p role="alert"><?= h((string)$_SESSION['cb_flash']) ?></p><?php unset($_SESSION['cb_flash']);endif; ?>
<?php if($choiceForeign): ?>
<p><strong>Tento telefon je registrované zařízení jiného uživatele a nelze ho použít pro Váš vstup.</strong></p>
<p>Ověřit přihlášení pomocí odkazu odeslaného na email <strong><?= h($choiceEmail) ?></strong>?</p>
<?php elseif($choiceRegistered): ?>
<p><strong>Ověření dalšího prohlížeče</strong></p>
<?php if(count($choiceBrowsers['nazvy'])===1 && $choiceBrowsers['nezjistene']===0): ?>
<p>Máte registrovaný telefon a ověřený prohlížeč <strong><?= h($choiceBrowsers['nazvy'][0]) ?></strong>.</p>
<?php else: ?>
<p>Máte registrovaný telefon.<?php if($choiceBrowsers['nazvy']): ?> Ověřené prohlížeče: <strong><?= h(implode(', ',$choiceBrowsers['nazvy'])) ?></strong>.<?php endif; ?></p>
<?php if($choiceBrowsers['nezjistene']>0): ?><p>Název <?= $choiceBrowsers['nazvy']?'dalšího ověřeného':'dříve ověřeného' ?> prohlížeče nemáme uložený. Jeho registrace zůstává platná.</p><?php endif; ?>
<?php endif; ?>
<p>Nyní používáte <?= $choiceCurrent!==''?'prohlížeč <strong>'.h($choiceCurrent).'</strong>':'prohlížeč, jehož název se nepodařilo zjistit' ?>.</p>
<?php if($choiceCurrent!=='' && in_array($choiceCurrent,$choiceBrowsers['nazvy'],true)): ?><p>Tento prohlížeč může mít více profilů. Právě používaný profil zatím nepoznáváme.</p><?php endif; ?>
<p>Pokud jde o stejný telefon, dokončete ověření tohoto prohlížeče. Ověřovací odkaz odešleme na <strong><?= h($choiceEmail) ?></strong>. Dosavadní ověřené prohlížeče zůstanou platné.</p>
<?php elseif(cb_telefon_je_mobil() || isset($telefonVyzva)): ?>
<p><strong>Tento prohlížeč není ověřený v IS</strong></p>
<p>Pro vstup použiji odkaz z emailu <strong><?= h($choiceEmail) ?></strong></p>
<?php else: ?>
<p>Pokoušíte se vstoupit do IS. Neevidujeme u vás registrované zařízení, na které můžeme poslat ověřovací notifikaci.</p>
<p>Zaregistrujte si mobilní telefon pomocí odkazu, který vám zašleme na email <strong><?= h($choiceEmail) ?></strong>.</p>
<?php endif; ?>
<?php if($choiceForeign || cb_telefon_je_mobil() || isset($telefonVyzva)): ?>
<form method="post" action="<?= h(cb_root_url('common/lib/prihlaseni_email_odeslat.php')) ?>">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="vyzva" value="<?= h((string)($telefonVyzva??'')) ?>">
<button class="modal-btn<?= !$choiceRegistered || $choiceForeign?' primary':'' ?>" type="submit"><?= $choiceForeign?'Odeslat email':'Odeslat přihlašovací odkaz na '.h($choiceEmail) ?></button></form>
<?php endif; ?>
<?php if(!$choiceForeign): ?>
<form method="post" action="<?= h(cb_root_url('common/lib/'.($choiceRegistered?'profil_email_odeslat.php':'registrace_email_odeslat.php'))) ?>">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="vyzva" value="<?= h((string)($telefonVyzva??'')) ?>">
<button class="modal-btn<?= $choiceRegistered?' primary':'' ?>" type="submit"><?= $choiceRegistered?'Dokončit ověření '.($choiceCurrent!==''?'prohlížeče '.h($choiceCurrent):'tohoto prohlížeče'):(cb_telefon_je_mobil() || isset($telefonVyzva)?'Registrovat tento telefon':'Odeslat email') ?></button></form>
<?php if($choiceRegistered): ?>
<p>Mám nový telefon. Po jeho ověření se ukončí všechny dosavadní registrace a jejich prohlížeče.</p>
<form method="post" action="<?= h(cb_root_url('common/lib/vymena_email_odeslat.php')) ?>"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="vyzva" value="<?= h((string)($telefonVyzva??'')) ?>"><button class="modal-btn" type="submit">Mám nový telefon</button></form>
<?php endif; ?>
<?php if(!cb_telefon_je_mobil() && !isset($telefonVyzva)): ?>
<form method="post" action="<?= h(cb_root_url('common/lib/prihlaseni_email_odeslat.php')) ?>"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><button class="modal-btn" type="submit">Přihlásit se přes email</button></form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<a class="modal-btn" href="<?= h(cb_root_url('?zavrit_telefon=1')) ?>">Zpět k přihlášení</a>
</div></div>
