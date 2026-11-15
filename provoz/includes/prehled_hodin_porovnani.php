<?php
declare(strict_types=1);
/* Účel: Vykreslí čtecí porovnání hodin v kompaktní tabulce s horními filtry, červeným označením chybějících záznamů a detailem dolů se součty rozdílných dnů. */
$psComparisonPeople = $psComparisonError === '' ? $psComparison['people'] : [];
// Počet zaměstnanců respektuje aktuální filtry a nesčítá opakovaně různé pozice stejné osoby.
$psComparisonEmployeeCount = count(array_unique(array_column($psComparisonPeople, 'identity')));
$psComparisonResetUrl = $psBuildUrl(['ps_google' => '1', 'ps_f' => [
    'mesic' => (string)$psSelectedMonth, 'rok' => (string)$psSelectedYear,
]]);
?>
<div class="filter-summary">
  <p>Porovnání hodnot zadaných do IS a zadaných do Google reportů.</p>
  <?php if ($psComparisonError === ''): ?>
    <p>IS: <strong><?= h(ps_num($psComparison['is'])) ?> h</strong> · Google: <strong><?= h(ps_num($psComparison['google'])) ?> h</strong> · Rozdíl IS − Google: <strong><?= h(ps_num($psComparison['is'] - $psComparison['google'])) ?> h</strong> · Celkem rozdílů u <strong><?= $psComparisonEmployeeCount ?></strong> zaměstnanců</p>
    <?php if ($psComparison['google_rows'] === 0): ?><p>Pro vybraný měsíc a přístupný rozsah nejsou uložené žádné Google záznamy. Nejde o potvrzení nulových hodin.</p><?php endif; ?>
  <?php endif; ?>
</div>
<div class="table-wrap ps-google-comparison">
  <table class="card-max-table is-compact">
    <thead>
      <tr class="card-max-filter filter-row">
        <th><select class="filter-input" name="ps_f[mesic]" aria-label="Měsíc">
          <?php for ($month = 1; $month <= 12; $month++): ?><option value="<?= $month ?>"<?= $month === $psSelectedMonth ? ' selected' : '' ?>><?= $month ?></option><?php endfor; ?>
        </select></th>
        <th><input class="filter-input" type="text" inputmode="numeric" name="ps_f[rok]" value="<?= $psSelectedYear ?>" aria-label="Rok"></th>
        <th><input class="filter-input" type="text" name="ps_f[cele_jmeno]" value="<?= h($psFilters['cele_jmeno']) ?>" placeholder="celé jméno" aria-label="Celé jméno"></th>
        <th><select class="filter-input" name="ps_f[slot]" aria-label="Pozice"><option value="">Všechny pozice</option>
          <?php foreach ($psSlotLabels as $slotId => $slotName): ?>
            <option value="<?= (int)$slotId ?>"<?= $psFilters['slot'] !== '' && (int)$psFilters['slot'] === (int)$slotId ? ' selected' : '' ?>><?= h($slotName) ?></option>
          <?php endforeach; ?>
        </select></th>
        <th></th><th></th><th></th>
        <th><a href="<?= h($psComparisonResetUrl) ?>" title="Zrušit filtr" aria-label="Zrušit filtr">×</a></th>
      </tr>
      <tr><th>měsíc</th><th>rok</th><th>celé jméno</th><th>pozice</th><th class="txt_r">IS (h)</th><th class="txt_r">Google (h)</th><th class="txt_r">rozdíl</th><th>detail</th></tr>
    </thead>
    <tbody>
      <?php if ($psComparisonError !== ''): ?>
        <tr><td colspan="8" role="alert"><?= h($psComparisonError) ?></td></tr>
      <?php elseif ($psComparisonPeople === []): ?>
        <tr><td colspan="8">V zobrazených datech nebyly nalezeny rozdíly.</td></tr>
      <?php else: ?>
        <?php foreach ($psComparisonPeople as $personIndex => $person): ?>
          <?php // Detail používá společnou obsluhu řádků stejně jako běžný Přehled hodin. ?>
          <?php $comparisonDetailId = 'ps-google-detail-' . $personIndex; ?>
          <tr>
            <td><?= $psSelectedMonth ?></td><td><?= $psSelectedYear ?></td>
            <td><?= h($person['name']) ?><?= $person['unmatched'] ? ' · Nespárovaná osoba' : '' ?></td>
            <td><?= h(ps_slot_label($person['slot'], $psSlotLabels)) ?></td>
            <td class="txt_r"><?= h(ps_num($person['is'])) ?></td><td class="txt_r"><?= h(ps_num($person['google'])) ?></td>
            <td class="txt_r"><?= h(ps_num($person['is'] - $person['google'])) ?></td>
            <td><button type="button" class="card_btn head_task_btn ps-hours-btn" data-row-detail-toggle="<?= h($comparisonDetailId) ?>" data-row-detail-direction="down" aria-expanded="false">detail</button></td>
          </tr>
          <tr data-row-detail="<?= h($comparisonDetailId) ?>" hidden><td colspan="8" style="background:<?= h($psDetailBg) ?>">
            <strong>Rozdílné dny — <?= h($person['name']) ?></strong>
            <table class="card-max-table is-compact ps-google-detail-table">
              <thead><tr><th>Datum</th><th>Pobočka</th><th>IS: směna / přestávka / hodiny</th><th>Google: směna / přestávka / hodiny</th><th>Rozdíl</th><th>Nesrovnalost</th></tr></thead>
              <tbody><?php foreach ($person['differences'] as $item): ?>
                <tr><td><?= h(cb_format('d', $item['date'])) ?></td><td><?= h($item['branch']) ?></td>
                  <?php foreach (['is', 'google'] as $source): ?><td>
                    <?php if ($item[$source] === []): ?><span class="ps-google-missing">Chybí záznam</span><?php else: ?>
                      <?php foreach ($item[$source] as $shift): ?>
                        <div><?= h(substr((string)$shift['smena_od'], 0, 5)) ?>–<?= h(substr((string)$shift['smena_do'], 0, 5)) ?> / <?= h(ps_num((float)$shift['pauza'])) ?> h / <strong><?= h(ps_num((float)$shift['odpracovano'])) ?> h</strong></div>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </td><?php endforeach; ?>
                  <td class="txt_r"><?= h(ps_num($item['difference'])) ?> h</td><td><?= h($item['reason']) ?></td></tr>
              <?php endforeach; ?></tbody>
              <tfoot><tr><th colspan="2">Součet zobrazených dnů</th><td class="txt_r"><strong><?= h(ps_num($person['detail_is_hours'])) ?> h</strong></td><td class="txt_r"><strong><?= h(ps_num($person['detail_google_hours'])) ?> h</strong></td><td class="txt_r"><strong><?= h(ps_num($person['detail_difference'])) ?> h</strong></td><td></td></tr></tfoot>
            </table>
          </td></tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<div class="card-max-pagination list-bottom">
  <span>Osob / pozic s nesrovnalostí: <strong><?= count($psComparisonPeople) ?></strong><?php if ($psComparisonError === ''): ?> · Rozdílných položek (den / pobočka / pozice): <strong><?= (int)$psComparison['different_items'] ?></strong><?php endif; ?></span>
</div>
