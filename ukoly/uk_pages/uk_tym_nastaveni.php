<?php
/* Co-Tým: přehledná správa intervalů upozornění v hodinách se společnými barvami a ovládáním IS. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';
if(!uk_tym_spravce($db,$actor))throw new DomainException('Nemáte právo správy.');
$settings=uk_sql($db,'SELECT stagnace_hodin,predstih_hodin,opakovani_hodin FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc();
?>
<section class="uk-tym-editor uk-tym-editor-settings" aria-labelledby="uk-nastaveni-title">
<div class="uk-tym-editor-heading"><h2 id="uk-nastaveni-title">Upozornění Co-Týmu</h2><p>Nastavte, kdy má Co-Tým upozornit na termín, nečinnost nebo čekající kontrolu.</p></div>
<?php uk_tym_form('nastaveni'); ?>
<fieldset class="uk-tym-editor-panel"><legend>Intervaly upozornění</legend>
<?php foreach(['stagnace_hodin'=>'Bez zápisu o práci','predstih_hodin'=>'Před termínem','opakovani_hodin'=>'Opakování po termínu, při nečinnosti a při čekání na kontrolu'] as $key=>$label): ?>
<label class="uk-tym-setting-row"><span><?= h($label) ?></span><span class="uk-tym-setting-value"><input type="number" min="1" max="8760" name="<?= h($key) ?>" value="<?= (int)$settings[$key] ?>" required><span>hodin</span></span></label>
<?php endforeach; ?></fieldset>
<div class="uk-tym-editor-actions"><button class="uk-tym-primary">Uložit nastavení</button></div></form>
</section>
