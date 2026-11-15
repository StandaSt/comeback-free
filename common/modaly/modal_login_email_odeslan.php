<?php
declare(strict_types=1);

/*
 * Ucel souboru: Po vyzadani prihlaseni bez mobilu zobrazit samostatnou
 * jednorázovou informaci s přesnou HR adresou a platností; bez telefonu výslovně vysvětlí nutnost registrace.
 */
$sent = $_SESSION['cb_login_email_odeslan'] ?? [];
$sentEmail = is_array($sent) ? (string)($sent['email'] ?? '') : '';
$sentPair = is_array($sent) && in_array($sent['ucel'] ?? '', ['parovani','zmena_telefonu'], true);
$withoutDevice = is_array($sent) && !empty($sent['bez_zarizeni']);
unset($_SESSION['cb_login_email_odeslan']);
?>
<div class="modal-overlay" role="status" aria-live="polite" aria-label="Přihlašovací odkaz odeslán">
  <div class="modal modal-login-email-sent">
    <?php if ($withoutDevice): ?><p><strong>Nemáte registrované zařízení, proveďte registraci.</strong></p><?php endif; ?>
    <p><?= $sentPair ? 'Odkaz pro povolení registrace telefonu' : 'Přihlašovací odkaz' ?> jsme odeslali na <strong><?= h($sentEmail) ?></strong>.</p>
    <?php if ($withoutDevice): ?><p>Otevřete e-mail na telefonu, který chcete zaregistrovat. Ověřovací odkaz vás provede povolením oznámení a dokončením registrace.</p><?php endif; ?>
    <p>Otevřete právě tuto schránku a použijte odkaz. Platí <strong>15 minut</strong> od vyžádání a lze jej použít jednou. Zkontrolujte také nevyžádanou poštu.</p>
    <p>Pokud tuto adresu nepoznáváte nebo do schránky nemáte přístup, obraťte se na správce IS kvůli ověření přihlašovací adresy.</p>
  </div>
</div>
