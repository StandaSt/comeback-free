<?php
/* Formular zadani; soukromy ukol nabizi podle schopnosti kalendare ve Sprave ukolu. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_adresar.php';
$people=uk_adresar($db,$user);$saved=$_SESSION['uk_formular']??[];unset($_SESSION['uk_formular']);
uk_form_start('uk_vytvorit');
?>
<input type="hidden" name="klient_id" value="<?= h($saved['klient_id']??bin2hex(random_bytes(18))) ?>">
<div class="uk-fields"><label>Typ<select name="typ">
<?php foreach(['ukol'=>[501,'Úkol'],'pozadavek'=>[505,'Požadavek'],'osobni'=>[null,'Vlastní soukromý úkol']] as $key=>[$right,$label]):if(!($key==='osobni'?uk_muze_kalendar($db,$user):uk_ma_pravo($db,$user,$right)))continue; ?>
<option value="<?= h($key) ?>"<?= ($saved['typ']??'')===$key?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
<label>Termín dokončení<input type="datetime-local" name="termin" value="<?= h($saved['termin']??'') ?>"></label></div>
<label>Název<input name="nazev" required maxlength="200" value="<?= h($saved['nazev']??'') ?>"></label>
<label>Zadání a podklady<textarea name="popis" rows="5" maxlength="20000"><?= h($saved['popis']??'') ?></textarea></label>
<label>Příjemci — více vybraných lidí vytvoří samostatné úkoly<select name="prijemci[]" multiple size="7"><?php foreach($people as $p): ?><option value="<?= (int)$p['id_user'] ?>"<?= in_array((int)$p['id_user'],array_map('intval',(array)($saved['prijemci']??[])),true)?' selected':'' ?>><?= h($p['jmeno']) ?></option><?php endforeach; ?></select></label>
<label class="uk-check"><input type="checkbox" name="vedeni" value="1"> Poslat požadavek společně vedení místo vybraným příjemcům</label>
<?php require __DIR__.'/../uk_includes/uk_vyber_skupin.php'; ?>
<p class="uk-muted">Přílohy lze přidat po vytvoření. Příjemce a povolený vztah levelů se ověřují při odeslání.</p><button type="submit">Vytvořit zadání</button></form>
