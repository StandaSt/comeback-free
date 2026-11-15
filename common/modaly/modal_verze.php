<?php
/* Účel: Překryv novinek nad PP; poskytuje společný vstup a CRF pro správu jednotlivých řádků. */
declare(strict_types=1);
if (empty($_SESSION['login_ok'])) return;
?>
<dialog id="cb-verze-dialog" class="cb_verze_dialog" aria-labelledby="cb-verze-title" data-verze-url="<?= h(cb_root_url('index.php?cb_verze=seznam')) ?>" data-verze-crf="<?= h(cb_crf_token()) ?>">
    <div class="cb_verze_head">
        <h2 id="cb-verze-title">Verze a novinky</h2>
        <button type="button" class="cb_verze_close" data-cb-verze-close aria-label="Zavřít přehled verzí" autofocus>×</button>
    </div>
    <div class="cb_verze_body">
        <div class="cb_verze_content" data-verze-content aria-live="polite"></div>
        <div class="cb_verze_more"><button type="button" class="head_task_btn" data-verze-more hidden>Starší změny</button></div>
    </div>
</dialog>
