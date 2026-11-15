<?php
/* Co-Tym: kompaktní formular projektu nebo ukolu; podukol zachova vazbu a mezni termin projektu. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
uk_tym_vyzaduj_pravo($actor,'zaklada_ukoly');
$people=uk_tym_adresar($db,$actor);$saved=$_SESSION['uk_tym_form']??[];unset($_SESSION['uk_tym_form']);
$project=(int)($_GET['projekt']??$saved['projekt_id']??0);$parent=null;
if($project){$context=uk_tym_kontext($db,$project,$actor);$parent=$context['zadani'];if($parent['typ']!=='projekt'||(!$context['pristup']['plny']&&!$context['pristup']['resi']))throw new DomainException('Projekt nemůžete rozdělovat.');}
?>
<h2><?= $parent?'Nový úkol · '.h($parent['nazev']):'Nové zadání' ?></h2>
<?php uk_tym_form('vytvorit'); ?>
<input type="hidden" name="klient_id" value="<?= h($saved['klient_id']??bin2hex(random_bytes(18))) ?>"><input type="hidden" name="projekt_id" value="<?= $project ?>">
<div class="uk-tym-fields"><label>Typ<select name="typ" data-uk-tym-type><option value="ukol">Úkol</option><?php if(!$parent&&!empty($actor['prava']['zaklada_projekty'])): ?><option value="projekt"<?= ($saved['typ']??'')==='projekt'?' selected':'' ?>>Projekt</option><?php endif; ?></select></label><label>Termín<input type="datetime-local" name="termin" value="<?= h($saved['termin']??($parent?substr(str_replace(' ','T',$parent['termin']),0,16):'')) ?>"<?= $parent?' max="'.h(substr(str_replace(' ','T',$parent['termin']),0,16)).'" required':'' ?>></label></div>
<label>Název<input name="nazev" required maxlength="200" value="<?= h($saved['nazev']??'') ?>" autofocus></label><label>Zadání<textarea name="popis" rows="4" maxlength="20000"><?= h($saved['popis']??'') ?></textarea></label>
<?php uk_tym_vyber_lidi($people,true,(array)($saved['prijemci']??[])); ?>
<small>Projekt přebírá jeden člověk. U úkolu můžete vybrat více řešitelů.</small><button class="uk-tym-primary">Zadat k řešení</button></form>
