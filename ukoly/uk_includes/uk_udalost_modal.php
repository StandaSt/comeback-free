<?php
/* Kompaktni editor od listopadu 2026 s vlastni pripominkou 24 hodin predem a filtrovatelnymi ucastniky. */
declare(strict_types=1);
?>
<dialog class="uk-event-dialog" data-uk-event-dialog aria-labelledby="uk-event-title">
<div class="uk-event-dialog-head"><h2 id="uk-event-title">Vložení události</h2><button type="button" data-uk-dialog-close aria-label="Zavřít">×</button></div>
<form class="uk-form" data-uk-calendar-form data-uk-event-form method="post" action="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_vytvorit.php')) ?>" data-create="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_vytvorit.php')) ?>" data-edit="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_upravit.php')) ?>" data-cancel="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_zrusit.php')) ?>">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="klient_id" value="<?= bin2hex(random_bytes(18)) ?>"><input type="hidden" name="udalost"><input type="hidden" name="verze"><input type="hidden" name="vyskyt">
<label>Název<input name="nazev" required maxlength="200" autocomplete="off"></label>
<label data-uk-scope-wrap hidden>Změnit<select name="rozsah"><option value="jeden">Pouze tento výskyt</option><option value="dalsi">Tento a následující</option><option value="vse">Celou sérii</option></select></label>
<p class="uk-muted" data-uk-exception-note hidden>Dřívější individuální úpravy v této části série budou nahrazeny novým zadáním.</p>
<div class="uk-fields"><label>Od<input type="date" name="datum_od" min="<?= h(uk_kalendar_prvni_den()) ?>" required></label><label>Do<input type="date" name="datum_do" min="<?= h(uk_kalendar_prvni_den()) ?>" required></label></div>
<div class="uk-fields" data-uk-times><label>Začátek<input type="time" name="cas_od" value="10:00" required></label><label>Konec<input type="time" name="cas_do" value="11:00" required></label></div>
<label class="uk-check"><input type="checkbox" name="celodenni" value="1"<?= !$extended?' disabled':'' ?>> Celý den</label>
<div class="uk-fields"><label>Typ<select name="opakovani"<?= !$extended?' disabled':'' ?>><option value="zadne">Jednorázová</option><option value="denne">Denně</option><option value="tydne">Týdně</option><option value="mesicne">Měsíčně</option><option value="rocne">Ročně</option></select></label><label>Upozornění<select name="upozorneni_volba" data-uk-lead-choice<?= !$extended?' disabled':'' ?>><option value="-2">Moje běžné nastavení</option><option value="-1">Bez upozornění</option><option value="0">Při začátku</option><option value="15">15 minut předem</option><option value="30">30 minut předem</option><option value="60">Hodinu předem</option><option value="1440" selected>24 hodin předem</option><option value="vlastni">Vlastní předstih</option></select></label></div>
<label data-uk-lead-custom hidden>Minut předem<input type="number" name="predstih_minut" min="-2" max="525600" value="1440"></label>
<fieldset data-uk-repeat-fields hidden><legend>Opakování</legend><div class="uk-fields"><label>Každý n-tý interval<input type="number" name="interval" min="1" max="100" value="1"></label><label>Opakovat do (prázdné = bez konce)<input type="date" name="opakovani_do" min="<?= h(uk_kalendar_prvni_den()) ?>"></label></div><div class="uk-weekdays" data-uk-weekdays><?php foreach([1=>'Po',2=>'Út',3=>'St',4=>'Čt',5=>'Pá',6=>'So',7=>'Ne'] as $num=>$label): ?><label class="uk-check"><input type="checkbox" name="dny[]" value="<?= $num ?>"> <?= $label ?></label><?php endforeach; ?></div></fieldset>
<label class="uk-check"><input type="checkbox" name="soukrome" value="1"> Soukromá – nikdo jiný neuvidí ani obsazenost</label>
<div data-uk-participants><?php require __DIR__.'/uk_udalost_ucastnici.php'; ?></div>
<details><summary>Popis a podklady</summary><label>Popis<textarea name="popis" maxlength="10000" rows="3"></textarea></label></details>
<?php if(!$extended): ?><p class="uk-muted">Opakování, celý den a vlastní upozornění budou dostupné po importu SQL kalendáře. Jednorázovou událost lze vytvořit nyní.</p><?php endif; ?>
<p data-uk-form-error class="uk-alert" role="alert" hidden></p>
<div class="uk-event-dialog-actions"><button type="button" data-uk-event-cancel hidden>Zrušit událost…</button><button type="button" data-uk-dialog-close>Zpět</button><button type="submit" data-uk-event-save>Vytvořit událost</button></div>
</form></dialog>
