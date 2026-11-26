<?php
/* Co-Tým: pozvání a přehled externistů vlastní firmy s rozbalovací správou práv ve vzhledu IS. */
declare(strict_types=1);
uk_tym_vyzaduj_pravo($actor,'zve_lidi');
$externs=uk_sql($db,'SELECT * FROM uk_externista WHERE firma_id=? ORDER BY jmeno LIMIT 200',[$actor['firma_id']])->get_result()->fetch_all(MYSQLI_ASSOC);
$labels=['zaklada_projekty'=>'Zakládá projekty','zaklada_ukoly'=>'Zakládá úkoly','predava_ukoly'=>'Předává úkoly','resi_projekty'=>'Řeší projekty','resi_ukoly'=>'Řeší úkoly','zve_lidi'=>'Zve lidi'];
?>
<section class="uk-tym-editor" aria-labelledby="uk-lide-title">
<div class="uk-tym-editor-heading"><h2 id="uk-lide-title">Lidé ve vaší firmě</h2><p>Pozvání externistů a jejich oprávnění v Co-Týmu.</p></div>
<details class="uk-tym-editor-panel uk-tym-invite" open><summary>Pozvat externistu</summary>
<?php uk_tym_form('pozvat'); ?>
<div class="uk-tym-invite-fields"><label>E-mail<input type="email" name="email" required maxlength="150"></label><button class="uk-tym-primary">Poslat pozvánku</button></div>
<small>Po registraci bude moci řešit úkoly. Dokud mu práci nepřidělíte, bude mít prázdnou nástěnku.</small></form></details>
<div class="uk-tym-people-heading"><h3>Externisté</h3><span>Zobrazeno: <?= count($externs) ?></span></div>
<div class="uk-tym-people-list">
<?php foreach($externs as $person): ?>
<details class="uk-tym-person"><summary><span class="uk-tym-person-info"><strong><?= h($person['jmeno']) ?></strong><span><?= h($person['email']) ?></span></span><span class="uk-tym-person-state"><?= $person['aktivni']?'Aktivní':'Neaktivní' ?></span></summary>
<?php uk_tym_form('prava'); ?><input type="hidden" name="externista" value="<?= (int)$person['id'] ?>">
<fieldset class="uk-tym-permissions"><legend>Oprávnění</legend><div class="uk-tym-checks">
<?php foreach($labels as $key=>$label): ?><label><input type="checkbox" name="<?= h($key) ?>" value="1"<?= $person[$key]?' checked':'' ?><?= empty($actor['prava'][$key])?' disabled':'' ?>><?= h($label) ?></label><?php endforeach; ?>
</div></fieldset>
<div class="uk-tym-person-account"><label><input type="checkbox" name="aktivni" value="1"<?= $person['aktivni']?' checked':'' ?>>Aktivní účet</label><button class="uk-tym-primary">Uložit práva</button></div>
</form></details>
<?php endforeach; ?>
<?php if(!$externs): ?><p class="uk-tym-editor-empty">Zatím zde nejsou žádní externisté. Nového člověka pozvete e-mailem výše.</p><?php endif; ?>
</div></section>
