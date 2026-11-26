<?php
declare(strict_types=1);
/* Bezpečný návrat staré rozpracované session; registraci nyní otevírá výhradně vlastní e-mailový odkaz. */
?>
<div class="modal-overlay" role="dialog" aria-modal="true"><div class="modal">
<p>Registrace telefonu nyní pokračuje samostatným odkazem z emailu.</p>
<p>Vraťte se k přihlášení, zadejte email a heslo a zvolte registraci telefonu nebo přihlášení přes email.</p>

<a class="modal-btn" href="<?= h(cb_root_url('?zavrit_telefon=1')) ?>">Zpět k přihlášení</a>
</div></div>
