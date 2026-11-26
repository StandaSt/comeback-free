<?php
/* Co-Tým: formulář zadání a řešitelů s volitelnou přílohou HR; podúkol ctí termín projektu. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
uk_tym_vyzaduj_pravo($actor,'zaklada_ukoly');
$people=uk_tym_adresar($db,$actor);$saved=$_SESSION['uk_tym_form']??[];unset($_SESSION['uk_tym_form']);
$project=(int)($_GET['projekt']??$saved['projekt_id']??0);$parent=null;
if($project){$context=uk_tym_kontext($db,$project,$actor);$parent=$context['zadani'];if($parent['typ']!=='projekt'||in_array($parent['stav'],['hotovo','uzavreno'],true)||(!uk_tym_autor($actor,$parent)&&!$context['pristup']['resi']))throw new DomainException('Projekt nemůžete rozdělovat.');}
$hrId=(int)($_GET['hr_dokument']??$saved['hr_dokument']??0);
$hrVersion=(int)($_GET['hr_verze']??$saved['hr_verze']??0);
$hrDocument=null;
$hrError=null;
if ($hrId>0) {
    require_once __DIR__.'/../uk_lib/uk_tym_hr_dokument.php';
    try { $hrDocument=uk_tym_hr_dokument($db,$actor,$hrId,$hrVersion); }
    catch (DomainException $error) { $hrError=$error->getMessage(); }
}
?>
<section class="uk-tym-editor uk-tym-editor-new" aria-labelledby="uk-nove-title">
<div class="uk-tym-editor-heading"><h2 id="uk-nove-title"><?= $parent?'Nový úkol · '.h($parent['nazev']):'Nové zadání' ?></h2><p>Popište práci a vyberte, kdo ji bude řešit.</p></div>
<?php uk_tym_form('vytvorit'); ?>
<input type="hidden" name="klient_id" value="<?= h($saved['klient_id']??bin2hex(random_bytes(18))) ?>"><input type="hidden" name="projekt_id" value="<?= $project ?>">
<div class="uk-tym-editor-columns">
<fieldset class="uk-tym-editor-panel"><legend>Zadání</legend>
<div class="uk-tym-fields"><label>Typ<select name="typ" data-uk-tym-type><option value="ukol">Úkol</option><?php if(!$parent&&!empty($actor['prava']['zaklada_projekty'])): ?><option value="projekt"<?= ($saved['typ']??'')==='projekt'?' selected':'' ?>>Projekt</option><?php endif; ?></select></label><label>Termín<input type="datetime-local" name="termin" value="<?= h($saved['termin']??($parent?substr(str_replace(' ','T',$parent['termin']),0,16):'')) ?>"<?= $parent?' max="'.h(substr(str_replace(' ','T',$parent['termin']),0,16)).'" required':'' ?>></label></div>
<label>Název<input name="nazev" required maxlength="200" value="<?= h($saved['nazev']??'') ?>" autofocus></label><label>Zadání<textarea name="popis" rows="4" maxlength="20000"><?= h($saved['popis']??'') ?></textarea></label>
<?php if ($hrDocument): ?>
<input type="hidden" name="hr_dokument" value="<?= $hrId ?>"><input type="hidden" name="hr_verze" value="<?= $hrVersion ?>">
<label><span><input type="checkbox" name="pripojit_hr" value="1"<?= !isset($saved['hr_dokument']) || !empty($saved['pripojit_hr']) ? ' checked' : '' ?>>
Přiložit dokument HR <?= h($hrDocument['nazev']) ?> (<?= h($hrDocument['download_name']) ?>)</span></label>
<?php elseif ($hrError): ?><p role="alert"><?= h($hrError) ?></p><?php endif; ?>
</fieldset>
<fieldset class="uk-tym-editor-panel"><legend>Přidělení práce</legend>
<?php uk_tym_vyber_lidi($people,true,(array)($saved['prijemci']??[])); ?>
<small>Projekt přebírá jeden člověk. U úkolu můžete vybrat více řešitelů.</small>
</fieldset></div>
<div class="uk-tym-editor-actions"><button class="uk-tym-primary">Zadat k řešení</button></div></form>
</section>
