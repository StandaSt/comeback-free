<?php
/* Co-Tým: samostatný formulář změny zadání a termínu. */
declare(strict_types=1);
?>
<?php if($manager): ?><details class="uk-tym-panel"><summary>Upravit zadání a termín</summary><?php uk_tym_form('upravit',$t); ?><label>Název<input name="nazev" value="<?= h($t['nazev']) ?>" maxlength="200" required></label><label>Zadání<textarea name="popis" rows="3" maxlength="20000"><?= h($t['popis']) ?></textarea></label><label>Termín<input type="datetime-local" name="termin" value="<?= h($t['termin']?substr(str_replace(' ','T',$t['termin']),0,16):'') ?>"<?= $t['typ']==='projekt'?' required':'' ?>></label><label>Důvod změny<input name="obsah" required maxlength="4000"></label><button>Uložit zadání</button></form></details><?php endif; ?>
