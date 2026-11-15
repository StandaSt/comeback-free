<?php
declare(strict_types=1);
/* Účel: Vykreslí společný náhled týdne a oprávněnému plánovači nabídne konečné potvrzení zveřejnění; data ani oprávnění sám nenačítá. */
$smPreviewId='smeny-nahled-'.(int)$smPlan['id_smeny_rozpis'];
$smPreviewShortDays=['Po','Út','St','Čt','Pá','So','Ne'];
$smPreviewSpan=$smPreview['axis_end']-$smPreview['axis_start'];
?>
<dialog class="smeny_week_preview" id="<?= h($smPreviewId) ?>" data-smeny-week-preview aria-labelledby="<?= h($smPreviewId) ?>-title">
  <header class="smeny_week_preview_header">
    <div><h2 id="<?= h($smPreviewId) ?>-title" data-smeny-preview-title>Náhled týdne</h2><p><?= h($smPlanBranch['nazev'].' · '.$smPlanWeek['start']->format('j. n.').'–'.$smPlanWeek['end']->format('j. n. Y')) ?></p></div>
    <button type="button" class="smeny_week_preview_x" data-smeny-preview-close aria-label="Zavřít náhled týdne">×</button>
  </header>
  <div class="smeny_week_preview_tabs" role="tablist" aria-label="Zobrazení týdne">
    <?php foreach (['people'=>'Podle lidí','coverage'=>'Časové pokrytí'] as $smView=>$smLabel): ?>
      <button type="button" role="tab" id="<?= h($smPreviewId.'-'.$smView.'-tab') ?>" aria-controls="<?= h($smPreviewId.'-'.$smView) ?>" aria-selected="<?= $smView==='people'?'true':'false' ?>" tabindex="<?= $smView==='people'?'0':'-1' ?>" data-smeny-preview-tab="<?= h($smView) ?>"><?= h($smLabel) ?></button>
    <?php endforeach; ?>
  </div>
  <div class="smeny_week_preview_body">
    <section role="tabpanel" id="<?= h($smPreviewId) ?>-people" aria-labelledby="<?= h($smPreviewId) ?>-people-tab" data-smeny-preview-panel="people">
      <?php if ($smPreview['people']===[]): ?><p class="smeny_week_preview_empty">Týden zatím nemá naplánované směny.</p><?php else: ?>
      <div class="smeny_week_preview_scroll" tabindex="0" role="region" aria-label="Týdenní směny podle lidí">
        <table class="smeny_week_preview_people"><thead><tr><th scope="col">Jméno</th><?php foreach (array_values($smPreview['days']) as $smIndex=>$smDay): ?><th scope="col"><?= h($smPreviewShortDays[$smIndex]) ?><small><?= h((new DateTimeImmutable($smDay['date']))->format('j. n.')) ?></small></th><?php endforeach; ?></tr></thead>
          <tbody><?php foreach ($smPreview['people'] as $smPerson): ?><tr><th scope="row"><?= h($smPerson['name']) ?></th><?php foreach ($smPreview['days'] as $smDate=>$smDay): ?><td><?php if (empty($smPerson['days'][$smDate])): ?>–<?php else: ?><?php foreach ($smPerson['days'][$smDate] as $smShift): ?><span title="<?= h($smShift['role']) ?>"><?= h($smShift['time']) ?></span><?php endforeach; ?><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
        </table>
      </div><?php endif; ?>
    </section>
    <section role="tabpanel" id="<?= h($smPreviewId) ?>-coverage" aria-labelledby="<?= h($smPreviewId) ?>-coverage-tab" data-smeny-preview-panel="coverage" hidden>
      <div class="smeny_week_preview_scroll" tabindex="0" role="region" aria-label="Časové pokrytí týdne">
        <table class="smeny_week_preview_coverage" style="--preview-hours:<?= (int)($smPreviewSpan/60) ?>"><thead><tr><th scope="col">Den / pozice</th><th scope="col"><div class="smeny_week_preview_axis"><?php for ($smMinute=$smPreview['axis_start'];$smMinute<=$smPreview['axis_end'];$smMinute+=60): ?><span style="left:<?= ($smMinute-$smPreview['axis_start'])/$smPreviewSpan*100 ?>%"><?= sprintf('%02d',intdiv($smMinute,60)%24) ?></span><?php endfor; ?></div></th><th scope="col">Hodiny</th></tr></thead><tbody>
          <?php foreach ($smPreview['days'] as $smDay): ?>
          <tr class="smeny_week_preview_day"><th colspan="3" scope="rowgroup"><?= h($smDay['name'].' '.(new DateTimeImmutable($smDay['date']))->format('j. n.')) ?></th></tr>
          <?php foreach ($smDay['roles'] as $smRoleId=>$smRole): ?>
          <tr><th scope="row"><?= h($smRole['label']) ?></th><td><div class="smeny_week_preview_lanes">
            <?php if ($smRole['lanes']===[]): ?><div class="smeny_week_preview_lane"><span class="smeny_week_preview_empty">Bez směny</span></div><?php endif; ?>
            <?php foreach ($smRole['lanes'] as $smLane): ?><div class="smeny_week_preview_lane"><?php foreach ($smLane as $smShift):
              $smShiftLabel=$smShift['name'].' ('.cb_smeny_nahled_hodiny($smShift['minutes']).')'; ?>
              <span class="smeny_week_preview_shift<?= $smRoleId===2?' smeny_week_preview_shift--courier':'' ?><?= $smShift['joined']?' smeny_week_preview_shift--joined':'' ?>" title="<?= h($smShiftLabel.' · '.$smShift['time']) ?>" style="left:<?= ($smShift['from']-$smPreview['axis_start'])/$smPreviewSpan*100 ?>%;width:<?= ($smShift['to']-$smShift['from'])/$smPreviewSpan*100 ?>%"><span><?= h($smShiftLabel) ?></span></span>
            <?php endforeach; ?></div><?php endforeach; ?>
          </div></td><td class="smeny_week_preview_total"><?= h(cb_smeny_nahled_hodiny($smRole['minutes'])) ?></td></tr>
          <?php endforeach; endforeach; ?>
        </tbody></table>
      </div>
    </section>
  </div>
  <footer class="smeny_planning_actions"><button type="button" class="smeny_secondary_button" data-smeny-preview-close>Zavřít náhled</button>
    <?php if(!empty($smPlanCanPublish) && $smPlan['pracovni_verze']!==null): ?>
      <form method="post" action="<?= h($smPlanUrl) ?>" data-smeny-preview-publish-form hidden><?php $smPlanFields(); ?>
        <input type="hidden" name="potvrzeni_nahledu" value="1">
        <button type="submit" name="action" value="smeny_plan_zverejnit" class="smeny_primary_button">Zveřejnit směny</button>
      </form>
    <?php endif; ?>
  </footer>
</dialog>
