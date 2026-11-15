<?php
/* Tri matice spravy s tichym automatickym ukladanim; prostor pro hlaseni se zobrazi pouze pri chybe. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_sprava.php';
if(!uk_ma_pravo($db,$user,507)){echo '<p class="uk-alert">Nemáte právo Správa úkolů.</p>';return;}
$levels=uk_sql($db,'SELECT * FROM uk_level ORDER BY poradi')->get_result()->fetch_all(MYSQLI_ASSOC);
$roles=uk_sql($db,'SELECT id_role,role FROM cis_role WHERE aktivni=1 ORDER BY id_role')->get_result()->fetch_all(MYSQLI_ASSOC);
$assigned=uk_sql($db,'SELECT * FROM uk_level_role')->get_result()->fetch_all(MYSQLI_ASSOC);
$rules=uk_sql($db,'SELECT * FROM uk_pravidlo')->get_result()->fetch_all(MYSQLI_ASSOC);
$settingsRows=uk_sql($db,'SELECT * FROM uk_nastaveni')->get_result()->fetch_all(MYSQLI_ASSOC);$settings=$settingsRows[0];
$abilities=uk_sql($db,'SELECT * FROM uk_level_schopnost')->get_result()->fetch_all(MYSQLI_ASSOC);$abilitySet=[];foreach($abilities as $r)$abilitySet[$r['level_id'].':'.$r['akce']]=true;
$structureHash=hash('sha256',json_encode(array_map(static fn($l)=>['id'=>$l['id'],'poradi'=>$l['poradi']],$levels),JSON_THROW_ON_ERROR));
$ruleSet=[];foreach($rules as $r)$ruleSet[$r['zdroj'].':'.$r['cil'].':'.$r['akce']]=true;
$roleSet=[];foreach($assigned as $r)$roleSet[$r['level_id'].':'.$r['role_id']]=true;
?>
<form class="uk-form uk-config" data-uk-settings data-uk-layout data-uk-viewer="<?= (int)$user ?>" data-endpoint="<?= h(cb_root_url('ukoly/uk_ajax/uk_sprava_polozka.php')) ?>" data-return-url="<?= h(uk_url('sprava')) ?>" data-structure="<?= h($structureHash) ?>">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
<p class="uk-autosave-status" data-uk-save-status role="alert" hidden></p>
<label class="uk-config-mobile-overview">Zobrazený level<select data-uk-overview-select aria-label="Zobrazený level"><?php foreach($levels as $l): ?><option value="<?= (int)$l['id'] ?>" data-uk-level-name="<?= (int)$l['id'] ?>"><?= h($l['nazev']) ?></option><?php endforeach; ?></select></label>
<?php
// Stejny komponent zajistuje totozne sloupce a jednu instanci kazdeho checkboxu.
$abilityRows=[];foreach(uk_schopnosti_akce() as $action=>$label)$abilityRows[]=['akce'=>$action,'label'=>$label];
foreach(['role'=>$roles,'schopnost'=>$abilityRows] as $matrixType=>$matrixRows)require __DIR__.'/../uk_includes/uk_sprava_matice.php';
?>
<section class="uk-config-matrix"><h3>Vztahy mezi levely</h3><div class="uk-config-toolbar"><label>Zdrojový level<select data-uk-source-level aria-label="Zdrojový level"><?php foreach($levels as $l): ?><option value="<?= (int)$l['id'] ?>" data-uk-level-name="<?= (int)$l['id'] ?>"><?= h($l['nazev']) ?></option><?php endforeach; ?></select></label></div>
<?php foreach($levels as $index=>$l):$id=(int)$l['id']; ?>
<div class="uk-level-pane" data-uk-level-pane="<?= $id ?>"<?= $index>0?' hidden':'' ?> aria-label="Vztahy zdrojového levelu <?= (int)$l['poradi'] ?>">
<label class="uk-config-mobile-target">Cílový level<select data-uk-target-level aria-label="Cílový level"><?php foreach($levels as $target): ?><option value="<?= (int)$target['id'] ?>" data-uk-level-name="<?= (int)$target['id'] ?>"<?= (int)$target['id']===$id?' selected':'' ?>><?= h($target['nazev']) ?></option><?php endforeach; ?></select></label>
<div class="uk-config-table-wrap"><table class="uk-relations"><caption class="uk-visually-hidden">Oprávnění vybraného levelu vůči cílovým levelům</caption><thead><tr><th scope="col">Akce vůči →</th><?php foreach($levels as $target): ?><th scope="col" data-uk-target="<?= (int)$target['id'] ?>" class="<?= (int)$target['id']===$id?'is-mobile-target is-own-level':'' ?>"><span data-uk-level-name="<?= (int)$target['id'] ?>"><?= h($target['nazev']) ?></span><?php if((int)$target['id']===$id): ?><small>vlastní</small><?php endif; ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach(uk_pravidla_akce() as $action=>$label): ?><tr><th scope="row"><?= h($label) ?></th><?php foreach($levels as $target):$key=$id.':'.$target['id'].':'.$action; ?><td data-uk-target="<?= (int)$target['id'] ?>" class="<?= (int)$target['id']===$id?'is-mobile-target is-own-level':'' ?>"><label class="uk-matrix-check"><input type="checkbox" name="pravidlo[<?= h($key) ?>]" value="1" aria-label="<?= h($l['nazev'].' → '.$target['nazev'].': '.$label) ?>"<?= isset($ruleSet[$key])?' checked':'' ?>></label></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div>
</div>
<?php endforeach; ?>
</section>
<details class="uk-config-common"><summary>Společné nastavení a názvy levelů</summary><div class="uk-fields"><label>Limit nepřevzetí v hodinách<input type="number" name="limit_hodin" min="1" max="8760" required value="<?= (int)$settings['limit_hodin'] ?>"></label><label>Požadavky „vedení“<select name="vedeni_level"><?php foreach($levels as $l): ?><option value="<?= (int)$l['id'] ?>" data-uk-level-name="<?= (int)$l['id'] ?>"<?= (int)$settings['vedeni_level']===(int)$l['id']?' selected':'' ?>><?= h($l['nazev']) ?></option><?php endforeach; ?></select></label></div><div class="uk-config-names"><?php foreach($levels as $l): ?><label>Název levelu — pořadí <?= (int)$l['poradi'] ?><input name="nazev[<?= (int)$l['id'] ?>]" value="<?= h($l['nazev']) ?>" maxlength="80" required></label><?php endforeach; ?></div></details>
<details class="uk-config-common"><summary>Přidat level</summary><fieldset data-uk-new-level><legend>Nový level</legend><div class="uk-fields"><label>Název nového levelu<input name="novy_level" maxlength="80" placeholder="Název nového levelu"></label><label>Vložit na pořadí<input name="nove_poradi" type="number" min="1" max="<?= count($levels)+1 ?>" value="<?= count($levels)+1 ?>" required></label></div><p class="uk-muted">Level se vloží po vyplnění a opuštění těchto polí.</p></fieldset></details>
</form>
