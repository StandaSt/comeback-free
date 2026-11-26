<?php
// Nastaveni Provozu s prepocitavacem MT pouze pro roli 1; spusteni i prubeh zajistuje samostatne API bez presmerovani stranky.
declare(strict_types=1);

require_once __DIR__ . '/../lib/nastaveni_prava.php';
if (!cb_provoz_nastaveni_ma_pravo()) {
    return;
}
require_once __DIR__ . '/../../common/lib/ochrana_crf.php';
require_once __DIR__ . '/../lib/make_time_prepocet.php';
?>
<div class="provoz_settings_hub">
    <a class="provoz_settings_tile" href="<?= h(cb_root_url('index.php?m=provoz&page=nastaveni_pobocky')) ?>">
        <strong>Pobočky</strong>
        <span>Názvy, adresy, kontakty a zavírací doba</span>
    </a>
    <?php if (cb_mt_prepocet_ma_pravo()): ?>
    <div class="provoz_settings_tile" data-mt-prepocet>
        <strong>Přepočet make time</strong>
        <span>Všechny platné reporty zadané v IS mimo Výrobu. Změní se pouze make time.</span>
        <form method="post" action="<?= h(cb_module_asset_url('api/make_time_prepocet.php','provoz')) ?>">
            <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
            <button type="button" class="head_task_btn" data-mt-start>Přepočítat make time</button>
        </form>
        <progress data-mt-progress hidden style="width:100%"></progress>
        <div data-mt-status role="status" aria-live="polite">Přepočet není spuštěný.</div>
    </div>
    <?php endif; ?>
</div>
