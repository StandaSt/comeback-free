<?php
/* Co-Tým: dostupné akce odevzdání a kontroly po jednotlivých přiděleních. */
declare(strict_types=1);
$operations = [];
$canComplete = $t['typ'] !== 'projekt' || !array_filter($c['ukoly'], static fn($child) => $child['projekt_id'] && $child['stav'] !== 'uzavreno');
$solveRight = $t['typ'] === 'projekt' ? 'resi_projekty' : 'resi_ukoly';
foreach ($branches as $id=>$branch) {
    $label = uk_tym_prideleni_popis($branch, $branch['clenove'], $names);
    if ($canComplete && !empty($actor['prava'][$solveRight]) && isset($access['resi'][$id]) && uk_tym_vetev_k_odevzdani($branches, $id)) {
        $operations[] = [$id, 'odevzdat', 'Odevzdat ke kontrole', $label];
    }
    if (uk_tym_kontroluje_vetev($actor, $c, $branch)) {
        if ($branch['stav'] === 'hotovo' && $branch['nadrazene_id']) $operations[] = [$id, 'potvrdit_vetev', 'Potvrdit předanou práci', $label];
        if (uk_tym_vetev_vratitelna($branches, $id)) $operations[] = [$id, 'vratit', 'Vrátit k dopracování', $label];
    }
}
if ($manager && $canComplete) {
    if ($t['stav'] === 'hotovo' && uk_tym_cely_odevzdan($branches)) $operations[] = [0,'uzavrit','Potvrdit a uzavřít','Celé zadání'];
    $operations[] = [0,'zrusit','Uzavřít bez dokončení','Celé zadání'];
}
?>
<?php if ($operations): ?>
<section class="uk-tym-completion">
<h2>Odevzdání a kontrola</h2>
<?php foreach ($operations as [$branchId,$decision,$label,$who]):
    $restore = ($draft['akce'] ?? '') === 'dokoncit' && $draft['prideleni'] === $branchId && $draft['rozhodnuti'] === $decision;
    $completionDraftRestored = $completionDraftRestored || $restore;
?>
<details class="uk-tym-panel"<?= $restore ? ' open' : '' ?>>
<summary><?= h($label) ?> · <?= h($who) ?></summary>
<?php uk_tym_form('dokoncit', $t); ?>
<input type="hidden" name="prideleni" value="<?= $branchId ?>">
<input type="hidden" name="rozhodnuti" value="<?= h($decision) ?>">
<label>Vyjádření<textarea name="obsah" rows="2" required maxlength="4000"><?= h($restore ? $draft['obsah'] : '') ?></textarea></label>
<?php if ($decision === 'vratit' && $t['stav'] === 'hotovo'): ?>
<label>Postup po vrácení v %<input name="procenta" type="number" min="0" max="100" step="1" required value="<?= h($restore ? $draft['procenta'] : '') ?>"></label>
<?php endif; ?>
<button<?= $decision === 'odevzdat' ? ' class="uk-tym-primary"' : '' ?>><?= h($label) ?></button>
</form>
</details>
<?php endforeach; ?>
</section>
<?php endif; ?>
