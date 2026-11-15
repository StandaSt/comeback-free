<?php
/* Co-Tym: ucastnik vidi rozdeleni projektu a jmena, prubeh cizich ukolu se zde nevykresluje. */
declare(strict_types=1);
?>
<section class="uk-tym-panel"><div class="uk-tym-section-head"><h2>Úkoly projektu</h2><?php if($t['stav']!=='uzavreno'&&!empty($actor['prava']['zaklada_ukoly'])&&($manager||$access['resi'])): ?><a href="<?= h(uk_tym_url(['page'=>'nove','projekt'=>(int)$t['id']])) ?>">+ Přidat úkol</a><?php endif; ?></div>
<?php foreach($c['ukoly'] as $child):if(!$child['projekt_id'])continue;
$childAccess=uk_tym_opravneni($actor,$child,$c['projekt'],$c['prideleni'],$c['ucastnici']);$solvers=[];$childBranches=[];
foreach($c['prideleni'] as $p)if((int)$p['zadani']===(int)$child['id'])$childBranches[(int)$p['id']]=true;
foreach($c['ucastnici'] as $m)if($m['odebran']===null&&isset($childBranches[(int)$m['prideleni']]))$solvers[]=$names[$m['uzivatel_typ'].':'.$m['uzivatel']]??'Účet';
?><div class="uk-tym-task-row"><span><?php if($childAccess['vidi']): ?><a href="<?= h(uk_tym_url(['id'=>(int)$child['id']])) ?>"><?= h($child['nazev']) ?></a><?php else:echo h($child['nazev']);endif; ?><small><?= h(implode(', ',array_unique($solvers))) ?></small></span><?php if($manager): ?><b><?= (int)$child['procenta'] ?> %</b><small><?= h(uk_tym_cas($child['termin'])) ?></small><?php endif; ?></div><?php endforeach; ?></section>
