<?php
/* Co-Tým: rozdělení projektu se společným indexem členů a odkazů na dostupné úkoly. */
declare(strict_types=1);
$visibleBranches = $manager ? [] : uk_tym_vetve($actor, $c['prideleni'], $c['ucastnici']);
$taskOfBranch = $linked = $solverNames = [];
foreach ($c['prideleni'] as $branch) {
    $id = (int)$branch['id'];
    $childId = (int)$branch['zadani'];
    $taskOfBranch[$id] = $childId;
    if (isset($visibleBranches[$id])) $linked[$childId] = true;
}
foreach ($c['ucastnici'] as $member) {
    $childId = $taskOfBranch[(int)$member['prideleni']] ?? null;
    if ($childId !== null && $member['odebran'] === null) {
        $solverNames[$childId][$names[$member['uzivatel_typ'].':'.$member['uzivatel']] ?? 'Účet'] = true;
    }
}
?>
<section class="uk-tym-panel"><div class="uk-tym-section-head"><h2>Úkoly projektu</h2><?php if(!in_array($t['stav'],['hotovo','uzavreno'],true)&&!empty($actor['prava']['zaklada_ukoly'])&&(uk_tym_autor($actor,$t)||$access['resi'])): ?><a href="<?= h(uk_tym_url(['page'=>'nove','projekt'=>(int)$t['id']])) ?>">+ Přidat úkol</a><?php endif; ?></div>
<?php foreach($c['ukoly'] as $child):if(!$child['projekt_id'])continue;
$canOpen=$manager||isset($linked[(int)$child['id']])||uk_tym_autor($actor,$child);
$solvers=array_keys($solverNames[(int)$child['id']]??[]);
?><div class="uk-tym-task-row"><span><?php if($canOpen): ?><a href="<?= h(uk_tym_url(['id'=>(int)$child['id']])) ?>"><?= h($child['nazev']) ?></a><?php else:echo h($child['nazev']);endif; ?><small><?= h(implode(', ',$solvers)) ?></small></span><?php if($manager): ?><b><?= (int)$child['procenta'] ?> %</b><small><?= h(uk_tym_cas($child['termin'])) ?></small><?php endif; ?></div><?php endforeach; ?></section>
