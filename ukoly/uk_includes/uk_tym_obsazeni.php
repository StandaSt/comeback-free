<?php
/* Co-Tým: výpis aktivních řešitelů a načtení adresáře jen pro upravovanou větev. */
declare(strict_types=1);
$selectedBranch = (int)($_GET['obsazeni'] ?? 0);
$staffing = [];
if (!empty($actor['prava']['predava_ukoly']) && $t['stav'] !== 'hotovo') {
    foreach ($visible as $id=>$branch) {
        if (!in_array($branch['stav'], ['nabidnuto','resi'], true)) continue;
        $manage = uk_tym_kontroluje_vetev($actor, $c, $branch);
        $delegate = $t['typ'] !== 'projekt' && $branch['clenove'] && ($manage || isset($working[$id]));
        if ($manage || $delegate) $staffing[$id] = [$branch, $manage, $delegate];
    }
}
?>
<?php if ($staffing): ?>
<details id="uk-tym-staffing" class="uk-tym-panel"<?= isset($staffing[$selectedBranch]) ? ' open' : '' ?>>
<summary>Řešitelé a předání</summary>
<?php foreach ($staffing as $id=>[$branch,$manage,$delegate]): ?>
<div class="uk-tym-assignment">
<b><?= h(uk_tym_prideleni_popis($branch,$branch['clenove'],$names)) ?></b>
<ul>
<?php foreach ($branch['clenove'] as $member): ?>
<li><?= h($names[$member['uzivatel_typ'].':'.$member['uzivatel']]??'Účet') ?> · <?= $member['prijato'] ? 'Přijato' : 'Čeká na přijetí' ?></li>
<?php endforeach; ?>
</ul>
<?php if ($id !== $selectedBranch): ?>
<a href="<?= h(uk_tym_url(['id'=>(int)$t['id'],'obsazeni'=>$id]).'#uk-tym-staffing') ?>">Upravit obsazení</a>
<?php else: ?>
<?php if ($manage && $t['typ'] !== 'projekt' && ($branch['nadrazene_id'] || count($branch['clenove']) > 1)): ?>
<?php uk_tym_form('predat',$t); ?>
<input type="hidden" name="prideleni" value="<?= $id ?>">
<input type="hidden" name="zpusob" value="odebrat">
<label>Odebrat řešitele<select name="ucastnik">
<?php foreach ($branch['clenove'] as $member): ?>
<option value="<?= (int)$member['id'] ?>"><?= h($names[$member['uzivatel_typ'].':'.$member['uzivatel']]??'Účet') ?></option>
<?php endforeach; ?>
</select></label>
<label>Důvod odebrání<input name="obsah" required maxlength="4000"></label>
<button>Odebrat přístup</button>
</form>
<?php endif; ?>
<?php uk_tym_form('predat',$t); ?>
<input type="hidden" name="prideleni" value="<?= $id ?>">
<label>Způsob<select name="zpusob">
<?php if ($delegate): ?><option value="predat">Předat řešení dál</option><?php endif; ?>
<?php if ($manage): ?>
<option value="nahradit">Vyměnit řešitele</option>
<?php if ($t['typ'] !== 'projekt' && $branch['clenove']): ?><option value="pridat">Přidat spoluřešitele</option><?php endif; ?>
<?php endif; ?>
</select></label>
<?php uk_tym_vyber_lidi(uk_tym_adresar($db,$actor),$t['typ']!=='projekt'); ?>
<label>Vysvětlení<textarea name="obsah" rows="2" required maxlength="4000"></textarea></label>
<button>Uložit obsazení</button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
</details>
<?php endif; ?>
