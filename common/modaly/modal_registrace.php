<?php
declare(strict_types=1);
/* Zobrazuje ověřené párování: PC nabízí čitelný QR, telefon přímé pokračování; stav patří otevřenému registračnímu odkazu. */
require_once __DIR__.'/../lib/parovani_zarizeni.php';
require_once __DIR__.'/../lib/ochrana_crf.php';
$pairUser=$pairUser??cb_prvni_vstup_user(db(),(int)($_SESSION['cb_user']['id_user']??0));
$pairAllowed=is_array($pairUser)&&cb_parovani_overeno($pairUser);
$pairRow=null;$pairError=trim((string)($_SESSION['cb_flash']??''));unset($_SESSION['cb_flash']);
if ($pairAllowed) {
    try {$pairRow=cb_parovani_priprav(db(),$pairUser);} catch(Throwable $error){$pairError='Registraci nelze připravit. Kontaktujte správce IS kvůli přípravě zabezpečení.';}
}
$pairUrl=$pairRow?cb_public_url_abs('mobil/mobil_registrace.php?t='.rawurlencode($pairRow['token'])):'';
$previous=$pairRow?cb_parovani_predchozi(db(),(int)$pairUser['id_user'],(int)$pairRow['id']):'';
$seconds=$pairRow?max(0,(int)$pairRow['zbyva_sec']):0;
// První vykreslení rozliší běžný mobil; společná diagnostika následně opraví i desktopové hlášení telefonu.
$pairMobile=preg_match('/Android|iPhone|iPad|iPod/i',(string)($_SERVER['HTTP_USER_AGENT']??''))===1
    || ($_SERVER['HTTP_SEC_CH_UA_MOBILE']??'')==='?1';
?>
<div class="modal-overlay" role="dialog" aria-modal="true" aria-label="Registrace zařízení">
 <div class="modal">
  <div class="modal-head"><div class="modal-logo"><img src="<?= h(cb_public_url('img/logo_comeback.png')) ?>" alt="Comeback"></div><div><p class="modal-title">Registrace telefonu</p></div></div>
  <?php if ($pairError!==''): ?><p role="alert"><?= h($pairError) ?></p><?php endif; ?>
  <?php if (!$pairAllowed): ?>
   <p>Registrace telefonu není dokončená nebo je potřeba obnovit ověření zařízení. Před připojením nového telefonu potvrdíme, že patří k vašemu účtu.</p>
   <p>Ověřovací odkaz pošleme na <strong><?= h((string)($pairUser['email']??'')) ?></strong>. Platí 15 minut.</p>
   <p>Pokud tuto schránku nepoznáváte nebo do ní nemáte přístup, kontaktujte správce IS. Samotný QR kód registraci nepovolí.</p>
   <form method="post" action="<?= h(cb_root_url('')) ?>"><input type="hidden" name="cb_action" value="registrace_email"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><button class="modal-btn primary" type="submit">Poslat ověřovací e-mail</button></form>
  <?php elseif ($pairRow): ?>
   <p><strong>Párování zařízení — pokus č. <?= (int)$pairRow['poradi'] ?></strong><br><small>Číslování od zavedení nového sledování; obnovení stránky číslo nezvyšuje.</small></p>
   <?php if ($previous!==''): ?><p>Předchozí nedokončený pokus: <?= h($previous) ?></p><?php endif; ?>
   <div id="cbPairMobile"<?= $pairMobile?'':' hidden' ?>>
   <p>Pokračujte v registraci na tomto telefonu.</p>
   <a class="modal-btn primary" href="<?= h($pairUrl) ?>">Pokračovat na tomto telefonu</a>
   </div>
   <div id="cbPairPc"<?= $pairMobile?' hidden':'' ?>>
   <p>Načtěte tento QR kód telefonem, který chcete zaregistrovat.</p>
   <?php // Souvislý bílý okraj a celočíselné vykreslení zlepší čitelnost hustého kódu; okolní tlačítko nesmí zasáhnout do QR. ?>
   <div class="modal-qr modal-qr-main" id="cbPrvniQr" aria-label="QR pro ověřenou registraci" style="width:224px;height:224px;padding:24px;box-sizing:content-box;background:#fff;margin:16px auto"></div>
   </div>
   <p><small>Stav zařízení, na kterém byl otevřen registrační odkaz:</small></p>
   <p id="cbPrvniStatus" role="status"><?= h($seconds>0?cb_parovani_duvod((string)$pairRow['duvod']):'Platnost tohoto pokusu vypršela. Zahajte nový pokus.') ?></p>
   <p id="cbPairCountdown"></p>
   <form method="post" action="<?= h(cb_root_url('')) ?>"><input type="hidden" name="cb_action" value="registrace_opakovat"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><button class="modal-btn" type="submit">Zahájit nový pokus</button></form>
  <?php endif; ?>
  <button class="modal-btn" type="button" id="cbPrvniClose">Zrušit a vrátit se k přihlášení</button>
 </div>
</div>
<?php if ($pairRow): ?><script src="<?= h(cb_public_url('js/qrcode.min.js')) ?>"></script><?php endif; ?>
<script src="<?= h(cb_public_url('js/zarizeni.js').'?v='.filemtime(__DIR__.'/../js/zarizeni.js')) ?>"></script>
<script>
(function(){
 /* Stejné rozpoznání jako přihlášení; určuje jen nabídku ovládání, nikdy oprávnění k registraci. */
 function deviceView(){var mobile=window.CB_ZARIZENI?window.CB_ZARIZENI.info().typ==='mobil':<?= $pairMobile?'true':'false' ?>;
  var phone=document.getElementById('cbPairMobile'),pc=document.getElementById('cbPairPc');
  if(phone)phone.hidden=!mobile;if(pc)pc.hidden=mobile;}
 deviceView();window.addEventListener('cb-zarizeni-change',deviceView);
 /* Párování sleduje jen vlastní pokus; chybu odpovědi nezaměňuje za úspěch. */
 var st=document.getElementById('cbPrvniStatus'),timer=null;
 var remaining=<?= (int)$seconds ?>,deadline=Date.now()+remaining*1000;
 /* Udržuje viditelný čas podle poslední odpovědi serveru. */
 function countdown(){var e=document.getElementById('cbPairCountdown');if(e){var s=Math.max(0,Math.ceil((deadline-Date.now())/1000));e.textContent='Zbývá '+Math.floor(s/60)+':'+String(s%60).padStart(2,'0');}}
 /* Dokončení potvrdí až výsledek konkrétního pokusu této session. */
 function check(){fetch(<?= json_encode(cb_url('?action=registrace_check'),JSON_UNESCAPED_SLASHES) ?>,{cache:'no-store'}).then(function(r){if(!r.ok)throw Error();return r.json();}).then(function(j){if(!j.ok)throw Error();if(j.paired){clearInterval(timer);window.location.href=j.cil;return;}if(st)st.textContent=j.duvod;deadline=Date.now()+j.zbyva_sec*1000;countdown();if(j.zbyva_sec===0)clearInterval(timer);}).catch(function(){if(st)st.textContent='Stav registrace se nepodařilo načíst. Zkontrolujte připojení; přihlášení nebylo potvrzeno.';});}
 var url=<?= json_encode($pairUrl,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
 if(url&&typeof QRCode==='function'){new QRCode(document.getElementById('cbPrvniQr'),{text:url,width:224,height:224,correctLevel:QRCode.CorrectLevel.M});if(remaining>0){timer=setInterval(check,2500);setInterval(countdown,1000);countdown();}}
 document.getElementById('cbPrvniClose').addEventListener('click',function(){fetch(<?= json_encode(cb_url('?action=registrace_abort'),JSON_UNESCAPED_SLASHES) ?>,{method:'POST',headers:{'X-Comeback-Crf':<?= json_encode(cb_crf_token()) ?>},cache:'no-store'}).then(function(r){if(r.ok)window.location.href=<?= json_encode(cb_login_url(),JSON_UNESCAPED_SLASHES) ?>;});});
})();
</script>
