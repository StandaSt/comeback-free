<?php
declare(strict_types=1);

/*
 * Ucel souboru: Zobrazit cekani na 2FA schvaleni pro prihlaseni
 * z počítače nebo neznámého zařízení. QR lze potvrdit jen ověřeným registrovaným prohlížečem.
 * Registraci neruší při chybě push; nabídne QR a přímý přihlašovací e-mail bez nové registrace.
 * Žádost o změnu mobilu odesílá jednou a ihned zobrazuje probíhající odesílání e-mailu.
 * Při nejasném rozpoznání nabízí okamžitou místní změnu zobrazení bez zásahu do kontroly 2FA.
 * U nerozpoznaného mobilu vysvětlí obnovu stávajícího rozpoznání; nevybízí k opakované registraci.
 */

if (!empty($_SESSION['login_ok'])) {
    return;
}

require_once __DIR__ . '/../lib/ochrana_crf.php';
$cbAuthOk = !empty($_SESSION['cb_auth_ok']);
$cb2faToken = (string)($_SESSION['cb_2fa_token'] ?? '');

if ($cb2faToken !== '') {
    $pollMs = defined('CB_2FA_POLL_MS') ? (int)CB_2FA_POLL_MS : 2000;

    $pairUrl = cb_module_url('provoz') . 'mobil/mobil_overeni.php?t=' . rawurlencode($cb2faToken);
    $checkUrl = cb_root_url('common/lib/push_2fa_api.php?check=1');
    $cancelUrl = cb_root_url('common/lib/push_2fa_api.php?cancel=1');
    $targetUrl = cb_login_target_url();
    $loginUrl = cb_login_url();

    echo '<div class="cb-login-fill"></div>';
    ?>
    <div id="cb-2fa-ovl" class="modal-overlay" role="dialog" aria-modal="true" aria-label="Schválení přihlášení">
      <div class="modal">
        <button type="button" class="modal-x" id="cb2faClose" aria-label="Zavřít">×</button>

        <div class="modal-head">
          <div class="modal-logo" aria-hidden="true">
            <img src="<?= h(cb_public_url('img/logo_comeback.png')) ?>" alt="Comeback">
          </div>
          <div>
            <p class="modal-title">Schválení přihlášení</p>
            <p class="modal-sub">Comeback</p>
          </div>
        </div>

        <div id="cb2faZarizeniVolba"></div>
        <div class="modal-center">
          <div class="modal-box">
            <p class="modal-copy" style="text-align:center;">Máte registrované zařízení.</p>
            <?php if (($_SESSION['wait_spy_info']['typ']??'')==='mobil' && !empty($_SESSION['cb_2fa_push_odeslan'])): ?>
            <p class="modal-copy" role="status">Omlouváme se za komplikace. Tento prohlížeč teď nedokážeme rozpoznat, ale váš telefon zůstává zaregistrovaný. Potvrďte přihlášení v aktuální notifikaci na tomto telefonu. Tím obnovíme jeho rozpoznání. Nová registrace není potřeba.</p>
            <?php endif; ?>
            <?php if (!empty($_SESSION['cb_2fa_push_odeslan'])): ?>
            <p class="modal-copy" style="text-align:center;">Na vaše registrované zařízení byla odeslána ověřovací notifikace.</p>
            <?php else: ?>
            <p class="modal-copy" role="alert">Ověřovací notifikaci se nepodařilo doručit. Registrace telefonu zůstává platná. Přihlášení potvrďte načtením QR kódu svým registrovaným telefonem.</p>
            <form method="post" action="<?= h(cb_root_url('')) ?>">
              <input type="hidden" name="cb_action" value="prihlaseni_email">
              <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
              <button class="modal-btn" type="submit">Přihlásit odkazem v e-mailu</button>
            </form>
            <?php endif; ?>
            <div class="modal-status modal-status-center" id="cb2faStatus">Na potvrzení přihlášení zbývá: --:--</div>
          </div>

          <div class="modal-divider"></div>

          <div>
            <p class="modal-sub modal-copy-wide">
              QR slouží k potvrzení přihlášení již rozpoznaným telefonem. Pokud se rozpoznání telefonu obnovuje,
              otevřete aktuální přihlašovací notifikaci. Novou registraci kvůli tomu nepotřebujete.
            </p>
            <div class="modal-qr modal-qr-main" id="cb2faQr"></div>
            <details><summary class="modal-copy">Používáte nový telefon?</summary>
            <p class="modal-copy">Tato volba slouží pouze k výměně telefonu. Rozpoznání současného telefonu obnovíte potvrzením přihlašovací notifikace.</p>
            <form method="post" action="<?= h(cb_root_url('')) ?>" id="cbChangeMobileForm">
              <input type="hidden" name="cb_action" value="zmena_telefonu_email">
              <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
              <button class="modal-btn" type="submit">Mám nový telefon</button>
            </form>
            </details>
          </div>
        </div>
      </div>
    </div>

    <script src="<?= h(cb_public_url('js/qrcode.min.js')) ?>"></script>
    <script src="<?= h(cb_public_url('js/zarizeni.js') . '?v=' . filemtime(__DIR__ . '/../js/zarizeni.js')) ?>"></script>
    <script>window.CB_ZARIZENI?.mount(document.getElementById('cb2faZarizeniVolba'));</script>
    <script>
      (function(){
        /* Ucel funkce: Ridit cekani na vysledek 2FA a nasledne presmerovani. */
        var st = document.getElementById('cb2faStatus');
        var btnX = document.getElementById('cb2faClose');
        var kontrolaInterval = null;
        var obnoveniDo = 0;
        var obnoveniTimeout = null;
        var kontrolaZastavena = false;
        var changeForm = document.getElementById('cbChangeMobileForm');

        /* První odeslání ihned zamkne formulář; polling nesmí během SMTP přesměrovat stránku. */
        if (changeForm) changeForm.addEventListener('submit', function(event){
          if (changeForm.dataset.sending === '1') { event.preventDefault(); return; }
          changeForm.dataset.sending = '1';
          changeForm.setAttribute('aria-busy', 'true');
          var button = changeForm.querySelector('button[type="submit"]');
          if (button) { button.disabled = true; button.textContent = 'Odesílám ověřovací e-mail…'; }
          kontrolaZastavena = true;
          if (kontrolaInterval !== null) clearInterval(kontrolaInterval);
          ukonciObnoveni();
          setTxt('Odesílám ověřovací e-mail…');
          if (btnX) btnX.disabled = true;
        });

        /* Prevede pocet sekund na zapis mm:ss. */
        function fmt(sec){
          if (typeof sec !== 'number' || sec < 0) sec = 0;
          var m = Math.floor(sec / 60);
          var s = sec % 60;
          return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
        }

        /* Zapise aktualni stav do cekaciho modalu. */
        function setTxt(t){
          if (st) st.textContent = t;
        }

        /* Ukonci docasny rezim opakovane kontroly. */
        function ukonciObnoveni(){
          obnoveniDo = 0;
          if (obnoveniTimeout !== null) {
            clearTimeout(obnoveniTimeout);
            obnoveniTimeout = null;
          }
        }

        /* Zastavi kontrolu po vyprseni obnovovaciho intervalu. */
        function ukonciKontroluPoChybe(){
          kontrolaZastavena = true;
          if (kontrolaInterval !== null) {
            clearInterval(kontrolaInterval);
            kontrolaInterval = null;
          }
          setTxt('Přihlášení selhalo, zkuste to později. Administrátor byl o chybě informován.');
        }

        /* Zobrazi odpocet behem opakovane kontroly po chybe. */
        function zobrazObnoveniKontroly(){
          if (kontrolaZastavena) return;

          if (obnoveniDo === 0) {
            obnoveniDo = Date.now() + 30000;
            obnoveniTimeout = setTimeout(ukonciKontroluPoChybe, 30000);
          }

          var zbyva = Math.max(0, Math.ceil((obnoveniDo - Date.now()) / 1000));
          setTxt('Došlo k chybě při kontrole stavu schválení přihlášení. Vydržte, pokouším se o opakované přihlášení. Zbývá: ' + fmt(zbyva));
        }

        try {
          /* QR zaloha musi fungovat i na dotykovem PC, ktere nema presny ukazatel. */
          if (typeof QRCode !== 'undefined') {
            var el = document.getElementById('cb2faQr');
            if (el) {
              new QRCode(el, {
                text: <?= json_encode($pairUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
                width: 168,
                height: 168
              });
            }
          }
        } catch (e) {}

        /* Nacte aktualni stav 2FA a zpracuje jeho vysledek. */
        function kontrola2fa(){
          if (kontrolaZastavena) return;

          fetch('<?= h($checkUrl) ?>', { cache: 'no-store' })
            .then(function(r){ return r.json(); })
            .then(function(j){
              if (kontrolaZastavena) return;
              if (!j || j.ok !== true) {
                zobrazObnoveniKontroly();
                return;
              }
              ukonciObnoveni();
              if (j.stav === 'ok') {
                setTxt('Přístup schválen - načítám modul');
                setTimeout(function(){
                  window.location.href = '<?= h($targetUrl) ?>';
                }, 400);
                return;
              }
              if (j.stav === 'ne') {
                setTxt('Přístup zamítnut. Přesměrovávám…');
                window.location.href = '<?= h($loginUrl) ?>';
                return;
              }
              if (j.stav === 'exp') {
                setTxt('Vypršelo. Přesměrovávám…');
                window.location.href = '<?= h($loginUrl) ?>';
                return;
              }
              if (typeof j.zbyva_sec === 'number') {
                setTxt('Na potvrzení přihlášení zbývá: ' + fmt(j.zbyva_sec));
                return;
              }
              setTxt('Na potvrzení přihlášení zbývá: --:--');
            })
            .catch(function(){
              zobrazObnoveniKontroly();
            });
        }

        if (btnX) {
          btnX.addEventListener('click', function(){
            fetch('<?= h($cancelUrl) ?>', { cache: 'no-store' })
              .then(function(){ window.location.href = '<?= h($loginUrl) ?>'; })
              .catch(function(){ window.location.href = '<?= h($loginUrl) ?>'; });
          });
        }

        kontrola2fa();
        kontrolaInterval = setInterval(kontrola2fa, <?= (int)$pollMs ?>);
      })();
    </script>
    </div>
    </body>
    </html>
    <?php
    exit;
}

if ($cbAuthOk) {
    return;
}

echo '<div class="cb-login-fill"></div>';
require_once __DIR__ . '/modal_login.php';
?>
</div>
</body>
</html>
