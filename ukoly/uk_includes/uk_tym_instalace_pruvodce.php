<?php
declare(strict_types=1);
/* Co-Tým: jeden instalační krok před přihlášením; registrace z pozvánky a obnova hesla mají přednost. */
$ukInviteFlow = !$actor && (!empty($_SESSION['uk_pozvanka']) || !empty($_SESSION['uk_reset']));
?>
<section class="uk-tym uk-install-guide" data-uk-install-guide data-status-url="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_instalace.php')) ?>" data-authenticated="<?= $actor ? '1' : '0' ?>" data-invitation="<?= $ukInviteFlow ? '1' : '0' ?>" data-csrf="<?= h(cb_crf_token()) ?>" data-sw="<?= h(cb_root_url('ukoly/uk_sw.js')) ?>" data-force="<?= isset($_GET['instalace']) ? '1' : '0' ?>" hidden>
  <h2>Nainstalujte si Co-Tým do mobilu</h2>
  <p data-uk-install-instructions></p>
  <button type="button" class="uk-tym-primary" data-uk-install-button hidden>Nainstalovat Co-Tým</button>
  <p data-uk-install-after>Potom otevřete novou ikonu Co-Tým na ploše telefonu.</p>
  <p data-uk-install-result role="status"></p>
  <button type="button" data-uk-install-continue>Pokračovat v prohlížeči</button>
  <details><summary>Nedaří se instalace?</summary>
    <p><strong>Android:</strong> v Chromu otevřete nabídku ⋮ → Nainstalovat aplikaci nebo Přidat na plochu.</p>
    <p><strong>iPhone / iPad:</strong> v Safari otevřete Sdílet → Přidat na plochu → Přidat. Volbu Otevřít jako webovou aplikaci nechte zapnutou, pokud je dostupná.</p>
    <p>Odkaz z e-mailu nebo jiné aplikace nejprve otevřete v běžném prohlížeči telefonu.</p>
  </details>
</section>