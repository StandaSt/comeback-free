<?php
/* Detail osobnich hodin s nezavislymi sloupci planu a platneho IS reportu.
 * Report bez planu i chybejici report zustanou viditelne, nula neni chybejici udaj.
 */
$smShortDays=[1=>'Po','Út','St','Čt','Pá','So','Ne'];
?>
<div class="smeny_dashboard_comparison">
<?php if ($smHours['porovnani']===[]): ?><p class="smeny_dashboard_empty">V tomto období zatím nejsou směny ani reporty z IS.</p><?php else: ?>
  <div class="smeny_dashboard_comparison_scroll" tabindex="0" role="region" aria-label="Porovnání směn a reportů">
    <table><thead><tr><th>Den</th><th>Pobočka</th><th>Slot</th><th>Od–do</th><th>Hod. směny</th><th>Report</th></tr></thead><tbody>
    <?php foreach ($smHours['porovnani'] as $smCompare): ?>
      <?php $smCompareDate=new DateTimeImmutable($smCompare['datum']); ?>
      <tr>
        <td><?= h($smShortDays[(int)$smCompareDate->format('N')].' '.$smCompareDate->format('j. n.')) ?></td>
        <td><?= h($smCompare['pobocka']) ?></td><td><?= h($smCompare['slot']) ?></td>
        <td><?php if ($smCompare['casy']===[]): ?>—<?php else: ?><?php foreach ($smCompare['casy'] as $smTime): ?><span class="smeny_dashboard_interval"><?= h($smTime) ?></span><?php endforeach; ?><?php endif; ?></td>
        <td><?= $smCompare['plan_min']===null?'—':h(cb_format('h',$smCompare['plan_min']/60)) ?></td>
        <td class="<?= $smCompare['shoda']?'is-match':($smCompare['report_min']!==null?'is-different':'is-pending') ?>">
          <?php if ($smCompare['shoda']): ?>OK<?php elseif ($smCompare['report_min']!==null): ?><?= h(cb_format('h',$smCompare['report_min']/60)) ?><?php else: ?><?= $smCompare['otevreny_den']?'Zatím bez reportu':'Chybí report' ?><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
  </div>
<?php endif; ?>
</div>
