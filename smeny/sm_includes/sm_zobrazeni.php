<?php
declare(strict_types=1);
/* Účel: Společné tlačítko přepíná uložené zobrazení pouze u editorů, které nabízejí dvě varianty. */
?>
<form method="post" action="<?= h(cb_root_url('index.php?m=smeny&page='.$smPage)) ?>" class="smeny_view_switch" data-smeny-style-form>
  <input type="hidden" name="action" value="smeny_styl_ulozit">
  <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
  <input type="hidden" name="smeny_styl" value="<?= $smStyl===1?2:1 ?>">
  <button type="submit" class="smeny_secondary_button" data-smeny-style-toggle>Zobrazení <?= (int)$smStyl ?></button>
  <span role="status" aria-live="polite" data-smeny-style-status></span>
</form>
