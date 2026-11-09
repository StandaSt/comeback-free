<?php
// Vykresluje denni report vcetne oddelenych castek Foodory a DJ cash, prestavek, COL a povinnych duvodu storen.
declare(strict_types=1);

$zrEditableDisabledAttr = !empty($isReadOnlyForm) ? ' disabled' : '';
$zrEditableReadonlyAttr = !empty($isReadOnlyForm) ? ' readonly' : '';
$zrReadonlyInfoText = trim((string)($readonlyInfoText ?? ''));
$zrUsesDraftMode = !empty($usesDraftPersistence) ? '1' : '0';
$zrFinalFullMode = !empty($isEditingFinalReport) ? '1' : '0';
$zrRozvozSazba = max(0, (int)($zrRozvozSazba ?? 0));
$zrCanUnlockFinalReport = !empty($canUnlockFinalReport);
$zrIsEditingFinalReport = !empty($isEditingFinalReport);
$zrIsArchiveView = !empty($isArchiveView);
$zrIsCreatingMissingFinalReport = !empty($isCreatingMissingFinalReport);
$zrManualDifferenceRows = (array)($zrManualDifferenceRows ?? []);
$zrManualDifferenceDates = (array)($zrManualDifferenceDates ?? []);
$zrHasManualDifferences = $zrManualDifferenceRows !== [];
$zrKuryrUnmatchedNames = (array)($kuryrUnmatchedNames ?? []);
$zrOwnDeliveryCount = max(0, (int)($restiaSummary['own_deliveries'] ?? 0));
$zrOwnDeliveryWithoutConfirmationCount = max(0, (int)($restiaSummary['own_deliveries_without_confirmation'] ?? 0));
$zrDeliveryWithoutCourierCount = max(0, (int)($restiaSummary['delivery_orders_without_courier'] ?? 0));
$zrDeliveryIssues = (array)($restiaSummary['delivery_issues'] ?? []);
$zrDeliveryWarningAtTs = max(0, (int)($deliveryWarningAtTs ?? 0));
$zrDeliveryWarningEligible = !empty($usesDraftPersistence) || $zrIsCreatingMissingFinalReport;
$zrDeliveryWarningReady = $zrIsCreatingMissingFinalReport
    || ($zrDeliveryWarningAtTs > 0 && time() >= $zrDeliveryWarningAtTs);
$zrShowOwnDeliveryNotice = $zrDeliveryWarningEligible
    && $zrDeliveryWarningReady
    && ($zrOwnDeliveryWithoutConfirmationCount > 0 || $zrDeliveryWithoutCourierCount > 0 || $zrDeliveryIssues !== []);
$zrMissingFinalReportDate = trim((string)($reportDateDisplay ?? $reportDate ?? ''));
$zrSubmitReadyText = $zrIsCreatingMissingFinalReport
    ? 'Uložit report pro den ' . $zrMissingFinalReportDate
    : ($zrIsEditingFinalReport ? 'Chci uložit opravený report' : 'Report je zkontrolovaný, uložit');
$zrSubmitLockedText = $zrIsCreatingMissingFinalReport
    ? 'Uložit report pro den ' . $zrMissingFinalReportDate
    : ($zrIsEditingFinalReport ? 'Chci uložit opravený report' : 'Report bude možné uložit za');
$zrRemoveButtonHtml = !empty($isReadOnlyForm)
    ? ''
    : '<button type="button" class="zr_row_remove" data-zr-remove-row title="Odebrat" aria-label="Odebrat">×</button>';

$zrDifferenceFormat = static function ($value, string $format): string {
    if ($value === null || $value === '') {
        return '—';
    }
    if ($format === 'text') {
        return (string)$value;
    }
    $formatTypes = ['money' => 'p', 'percent' => 'pr', 'minutes' => 'm', 'hours' => 'h', 'integer' => 'i', 'number' => 'n'];
    return cb_format($formatTypes[$format] ?? 'n', $value);
};

$renderUserSelectOptions = static function (array $options, int $selectedId, string $placeholder, array $excludeIds = []): string {
    $html = '<option value="">' . h($placeholder) . '</option>';
    $exclude = array_fill_keys(array_map('intval', $excludeIds), true);
    foreach ($options as $option) {
        $idUser = (int)($option['id_user'] ?? 0);
        $name = trim((string)($option['name'] ?? ''));
        $restiaName = trim((string)($option['restia_name'] ?? ''));
        if ($idUser <= 0 || $name === '' || isset($exclude[$idUser])) {
            continue;
        }
        $restiaAttr = $restiaName !== '' ? ' data-zr-restia-name="' . h($restiaName) . '"' : '';
        $html .= '<option value="' . h((string)$idUser) . '"' . $restiaAttr . ($idUser === $selectedId ? ' selected' : '') . '>' . h($name) . '</option>';
    }
    return $html;
};

$renderTimeInput = static function (string $name, string $selected, string $dataAttr, string $extraAttr = ''): string {
    $attrName = trim($name) !== '' ? ' name="' . h($name) . '"' : '';
    $attrExtra = trim($extraAttr) !== '' ? ' ' . trim($extraAttr) : '';

    return '<input class="zr_time_input" type="text" inputmode="numeric"' . $attrName . ' value="' . h($selected) . '" style="width:100%;text-align:center;" ' . $dataAttr . $attrExtra . '>';
};

// Jedna dvojice casu; historickou delku bez casu ukazuje oddelene a zachovava pri oprave.
$renderPauseInput = static function (string $type, array $row) use ($renderTimeInput, $zrEditableDisabledAttr, $zrEditableReadonlyAttr): string {
    $from = (string)($row['break_start'] ?? '');
    $to = (string)($row['break_end'] ?? '');
    $legacy = $from === '' && $to === '' ? (string)($row['break'] ?? '0') : '0';
    $attrs = trim($zrEditableDisabledAttr . ' ' . $zrEditableReadonlyAttr);
    $html = '<input type="hidden" name="' . h($type) . '_pauza_hod[]" value="' . h($legacy) . '" data-zr-break data-zr-legacy-break="' . h($legacy) . '">';
    $html .= '<span class="zr_pause_pair">'
        . $renderTimeInput($type . '_pauza_od[]', $from, 'data-zr-break-start aria-label="Pauza od"', $attrs)
        . $renderTimeInput($type . '_pauza_do[]', $to, 'data-zr-break-end aria-label="Pauza do"', $attrs) . '</span>';
    if ((float)$legacy > 0) {
        $html .= '<small data-zr-legacy-label>Historicky ' . h($legacy) . ' h, cas neznamy</small>';
    }
    return $html;
};

$renderInstorSavedRow = static function (array $row, callable $renderTimeInput) use ($zrEditableDisabledAttr, $zrEditableReadonlyAttr, $zrRemoveButtonHtml, $renderPauseInput): string {
    $idDrOsoby = (int)($row['id_dr_osoby'] ?? 0);
    $idUser = (int)($row['id_user'] ?? 0);
    $name = trim((string)($row['name'] ?? ''));
    $start = trim((string)($row['start'] ?? ''));
    $end = trim((string)($row['end'] ?? ''));
    $break = trim((string)($row['break'] ?? '0'));
    $hours = trim((string)($row['hours'] ?? '0'));

    return ''
        . '<tr data-zr-person-row="instor" data-zr-id-user="' . h((string)$idUser) . '" data-zr-id-dr-osoby="' . h((string)$idDrOsoby) . '">'
        . '<td style="width:220px;">' . $zrRemoveButtonHtml . '<strong class="zr_saved_value">' . h($name) . '</strong>'
        . '<input type="hidden" name="instor_jmeno[]" value="' . h($name) . '">'
        . '<input type="hidden" name="instor_id_user[]" value="' . h((string)$idUser) . '">'
        . '</td>'
        . '<td style="width:58px;">' . $renderTimeInput('instor_zacatek[]', $start, 'data-zr-start', trim($zrEditableDisabledAttr . ' ' . $zrEditableReadonlyAttr)) . '</td>'
        . '<td style="width:58px;">' . $renderTimeInput('instor_konec[]', $end, 'data-zr-end', trim($zrEditableDisabledAttr . ' ' . $zrEditableReadonlyAttr)) . '</td>'
        . '<td class="zr_person_cell_break" style="width:126px;">' . $renderPauseInput('instor', $row) . '</td>'
        . '<td style="width:70px;"><strong class="zr_saved_value" data-zr-hours>' . h($hours) . ' hod.</strong><input type="hidden" name="instor_hodiny[]" value="' . h($hours) . '" data-zr-hours-hidden></td>'
        . '<td></td>'
        . '</tr>';
};

$renderKuryrSavedRow = static function (array $row, callable $renderTimeInput) use ($zrEditableDisabledAttr, $zrEditableReadonlyAttr, $zrRemoveButtonHtml, $renderPauseInput): string {
    $idDrOsoby = (int)($row['id_dr_osoby'] ?? 0);
    $idUser = (int)($row['id_user'] ?? 0);
    $name = trim((string)($row['name'] ?? ''));
    $restiaName = trim((string)($row['restia_name'] ?? ''));
    $start = trim((string)($row['start'] ?? ''));
    $end = trim((string)($row['end'] ?? ''));
    $break = trim((string)($row['break'] ?? '0'));
    $hours = trim((string)($row['hours'] ?? '0'));
    $deliveryRestia = (int)($row['delivery_restia'] ?? 0);
    $deliveryManual = (int)($row['delivery_manual'] ?? 0);
    $deliveryTotal = (int)($row['delivery_total'] ?? ($deliveryRestia + $deliveryManual));
    $car = (int)($row['car'] ?? 0);
    $phm = (float)($row['phm'] ?? 0);

    return ''
        . '<tr data-zr-person-row="kuryr" data-zr-id-user="' . h((string)$idUser) . '" data-zr-id-dr-osoby="' . h((string)$idDrOsoby) . '"' . ($restiaName !== '' ? ' data-zr-restia-name="' . h($restiaName) . '"' : '') . '>'
        . '<td style="width:220px;">' . $zrRemoveButtonHtml . '<strong class="zr_saved_value">' . h($name) . '</strong>'
        . '<input type="hidden" name="kuryr_jmeno[]" value="' . h($name) . '">'
        . '<input type="hidden" name="kuryr_id_user[]" value="' . h((string)$idUser) . '">'
        . '</td>'
        . '<td style="width:58px;">' . $renderTimeInput('kuryr_zacatek[]', $start, 'data-zr-start', trim($zrEditableDisabledAttr . ' ' . $zrEditableReadonlyAttr)) . '</td>'
        . '<td style="width:58px;">' . $renderTimeInput('kuryr_konec[]', $end, 'data-zr-end', trim($zrEditableDisabledAttr . ' ' . $zrEditableReadonlyAttr)) . '</td>'
        . '<td class="zr_person_cell_break" style="width:126px;">' . $renderPauseInput('kuryr', $row) . '</td>'
        . '<td style="width:70px;"><strong class="zr_saved_value" data-zr-hours>' . h($hours) . ' hod.</strong><input type="hidden" name="kuryr_hodiny[]" value="' . h($hours) . '" data-zr-hours-hidden></td>'
        . '<td class="txt_c" style="width:48px;"><strong class="zr_saved_value" data-zr-delivery-restia-value>' . h((string)$deliveryRestia) . '</strong><input type="hidden" name="kuryr_pocet_rozvozu_restia[]" value="' . h((string)$deliveryRestia) . '" data-zr-editor-field="delivery_restia"></td>'
        . '<td class="txt_c" style="width:48px;"><input class="zr_delivery_input txt_c" type="text" inputmode="numeric" name="kuryr_pocet_rozvozu_manual[]" value="' . h((string)$deliveryManual) . '" style="width:100%;" data-zr-editor-field="delivery_manual" data-zr-int-short' . $zrEditableReadonlyAttr . $zrEditableDisabledAttr . '>'
        . '<input type="hidden" name="kuryr_pocet_rozvozu[]" value="' . h((string)$deliveryTotal) . '" data-zr-delivery-total>'
        . '</td>'
        . '<td class="txt_c" style="width:34px;"><span class="zr_chk txt_c zr_person_cell_car zr_person_cell_car_inline"><input type="checkbox" value="1"' . ($car === 1 ? ' checked' : '') . ' data-zr-editor-field="car" data-zr-car-check' . $zrEditableDisabledAttr . '></span><input type="hidden" name="kuryr_vlastni_vuz[]" value="' . h((string)$car) . '" data-zr-car-hidden></td>'
        . '<td><strong class="zr_saved_value" data-zr-phm-value>' . h(cb_format('p', $phm)) . '</strong><input type="hidden" name="kuryr_vyplatit_phm[]" value="' . h(number_format($phm, 2, '.', '')) . '" data-zr-phm-hidden></td>'
        . '</tr>';
};

?>
<?php if (!empty($missingHistoryReport)): ?>
  <div class="zr_missing_report_bar"><?= h((string)($missingHistoryReportText ?? 'Tento report není zadán')) ?></div>
<?php endif; ?>
<?php if ($zrReadonlyInfoText !== ''): ?>
  <div class="zr_readonly_info">
    <?= h($zrReadonlyInfoText) ?>
  </div>
<?php endif; ?>
<form class="zr_form gap_14" autocomplete="off" method="post" action="<?= h(cb_root_url('index.php')) ?>" data-zr-form data-zr-draft-mode="<?= h($zrUsesDraftMode) ?>" data-zr-final-full="<?= h($zrFinalFullMode) ?>" data-zr-form-mode="<?= h((string)($formMode ?? 'workday')) ?>" data-zr-readonly="<?= !empty($isReadOnlyForm) ? '1' : '0' ?>" data-zr-rozvoz-sazba="<?= h((string)$zrRozvozSazba) ?>" data-cb-max-form="1" style="position:relative;">
  <?php // Skryty zdroj dovoli JS zobrazit metadata u titulku i po AJAX zmene reportu. ?>
  <span hidden data-zr-final-saved-source data-zr-saved-at="<?= h((string)($finalSavedAtLabel ?? '')) ?>" data-zr-saved-by="<?= h((string)($finalSavedByName ?? '')) ?>"></span>
  <input type="hidden" name="dr_id" value="<?= h((string)$idDr) ?>" data-zr-dr-id>
  <input type="hidden" name="zr_edit_final" value="<?= $zrIsEditingFinalReport ? '1' : '0' ?>" data-zr-edit-final>
  <div class="zr_layout gap_14">
    <div class="zr_main gap_14">
      <section class="zr_top gap_14">
        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_intro_section">
          <table class="zr_table">
            <tbody>
              <tr>
                <th class="zr_intro_label txt_l">Pobočka</th>
                <td>
                  <?php if ($singleAllowedBranchName !== ''): ?>
                    <span class="text_tucny text_14"><?= h($singleAllowedBranchName) ?></span>
                    <input type="hidden" name="zr_id_pob" value="<?= h((string)$reportBranchId) ?>">
                  <?php else: ?>
                    <select class="zr_intro_select" name="zr_id_pob" data-zr-reload-pp="1"<?= $zrIsArchiveView ? ' disabled' : '' ?>>
                      <option value=""><?= h('Vyber pobočku') ?></option>
                      <?php foreach ($allowedBranches as $branchId => $allowedBranchName): ?>
                        <option value="<?= h((string)$branchId) ?>"<?= (int)$branchId === $reportBranchId ? ' selected' : '' ?>><?= h((string)$allowedBranchName) ?></option>
                      <?php endforeach; ?>
                    </select>
                  <?php endif; ?>
                  <input type="hidden" name="id_pob" value="<?= h((string)$reportBranchId) ?>">
                </td>
              </tr>
              <tr>
                <th class="zr_intro_label zr_req_label txt_l" data-zr-required-label="datum">Datum</th>
                <td>
                  <select class="zr_intro_select" name="datum_reportu" data-zr-date data-zr-required="datum" data-zr-reload-pp="1"<?= $zrIsArchiveView ? ' disabled' : '' ?>>
                    <?php foreach (($workdayOptions ?? []) as $dayOption): ?>
                      <?php $zrDayValue = (string)($dayOption['value'] ?? ''); ?>
                      <?php $zrDayHasDifference = !empty($zrManualDifferenceDates[$zrDayValue]); ?>
                      <option value="<?= h($zrDayValue) ?>"<?= $zrDayValue === (string)$reportDate ? ' selected' : '' ?><?= !empty($dayOption['missing']) || $zrDayHasDifference ? ' style="color:#c62828;"' : '' ?>><?= h((string)$dayOption['label']) ?><?= $zrDayHasDifference ? ' · rozdíl' : '' ?></option>
                    <?php endforeach; ?>
                  </select>
                </td>
              </tr>
              <tr>
                <th class="zr_intro_label zr_req_label txt_l" data-zr-required-label="oteviral">Otevíral</th>
                <td>
                  <select class="zr_intro_select" name="oteviral" data-zr-field="oteviral" data-zr-required="oteviral" required<?= $zrEditableDisabledAttr ?>>
                    <?= $renderUserSelectOptions($openingInstorOptions, $openingId, 'Doplň') ?>
                  </select>
                </td>
              </tr>
              <tr>
                <th class="zr_intro_label zr_req_label txt_l" data-zr-required-label="zaviral">Zavíral</th>
                <td>
                  <select class="zr_intro_select" name="zaviral" data-zr-field="zaviral" data-zr-required="zaviral" required<?= $zrEditableDisabledAttr ?>>
                    <?= $renderUserSelectOptions($closingInstorOptions, $closingId, 'Doplň') ?>
                  </select>
                </td>
              </tr>
            </tbody>
          </table>
        </section>

        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_cash_section">
          <h4 class="card_section_title txt_seda">Pokladna a výdaje</h4>
          <table class="zr_table zr_cash_table">
            <tbody>
              <tr>
                <th class="zr_req_label txt_l" data-zr-required-label="pokladna_hotovost">Hotovost</th>
                <th class="zr_req_label txt_l" data-zr-required-label="pokladna_terminal">Terminál</th>
                <th class="zr_req_label txt_l" data-zr-required-label="pokladna_stravenky">Stravenky</th>
                <th class="txt_l">Suroviny</th>
              </tr>
              <tr>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="pokladna_hotovost" value="<?= h($cashData['hotovost']) ?>" data-zr-field="pokladna_hotovost" data-zr-money="int" data-zr-required="pokladna_hotovost"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="decimal" name="pokladna_terminal" value="<?= h($cashData['terminal']) ?>" data-zr-field="pokladna_terminal" data-zr-money="decimal" data-zr-required="pokladna_terminal"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="pokladna_stravenky" value="<?= h($cashData['stravenky']) ?>" data-zr-field="pokladna_stravenky" data-zr-money="int" data-zr-required="pokladna_stravenky"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="vydaje_suroviny" value="<?= h($cashData['vydaje_suroviny']) ?>" data-zr-field="vydaje_suroviny" data-zr-money="int" data-zr-required="vydaje_suroviny"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
              </tr>
              <tr>
                <th class="txt_l">PHM firemní auta</th>
                <th class="txt_l">PHM výroba</th>
                <th class="txt_l">PHM soukromé</th>
                <th class="txt_l">Ostatní</th>
              </tr>
              <tr>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="vydaje_benzin" value="<?= h($cashData['vydaje_benzin']) ?>" data-zr-field="vydaje_benzin" data-zr-money="int" data-zr-required="vydaje_benzin"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="vydaje_auta" value="<?= h($cashData['vydaje_auta']) ?>" data-zr-field="vydaje_auta" data-zr-money="int" data-zr-required="vydaje_auta"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="vydaje_phm_soukrome" value="<?= h($cashData['vydaje_phm_soukrome']) ?>" data-zr-field="vydaje_phm_soukrome" data-zr-money="int" data-zr-required="vydaje_phm_soukrome" readonly<?= $zrEditableDisabledAttr ?>></td>
                <td><input class="zr_money_input" type="text" inputmode="numeric" name="vydaje_ostatni" value="<?= h($cashData['vydaje_ostatni']) ?>" data-zr-field="vydaje_ostatni" data-zr-money="int" data-zr-required="vydaje_ostatni"<?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>></td>
              </tr>
            </tbody>
          </table>
        </section>
      </section>

      <div class="zr_left gap_14">
        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_instor_section">
          <h4 class="card_section_title txt_seda"><?= h($slotLabels[1] ?? 'Slot 1') ?></h4>
          <div style="width:220px;margin-bottom:3px;">
            <select data-zr-add-person="instor"<?= $zrEditableDisabledAttr ?>>
              <?= $renderUserSelectOptions($instorOptions, 0, 'Vyber zaměstnance', $usedInstorIds) ?>
            </select>
          </div>
          <table class="zr_table zr_person_table" style="width:100%;" data-zr-people-list="instor">
            <thead>
              <tr>
                <th class="zr_req_label txt_l" style="width:220px;white-space:nowrap;" data-zr-required-label="instor_jmeno"><?= h($slotLabels[1] ?? 'Slot 1') ?></th>
                <th class="zr_req_label txt_l" style="width:58px;white-space:nowrap;" data-zr-required-label="instor_zacatek"><span class="zr_time_label">Směna od</span></th>
                <th class="zr_req_label txt_l" style="width:58px;white-space:nowrap;" data-zr-required-label="instor_konec"><span class="zr_time_label">Směna do</span></th>
                <th class="zr_pause_heading"><span class="zr_pause_pair"><span>Pauza od</span><span>Pauza do</span></span></th>
                <th class="txt_l" style="width:70px;white-space:nowrap;">Odprac.</th>
                <th class="txt_l" style="white-space:nowrap;"></th>
              </tr>
            </thead>
            <tbody data-zr-saved-list="instor">
              <?php foreach ($instorRows as $row): ?>
                <?= $renderInstorSavedRow($row, $renderTimeInput) ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </section>

        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_control_section">
          <strong class="zr_control_label zr_control_label_rozdil">Rozdíl pokladna</strong>
          <div class="zr_control_metric">
            <strong class="zr_control_value" data-zr-report-rozdil><?= h($reportDifferenceLabel) ?></strong>
            <input type="hidden" name="rozdil" value="<?= h($reportDifferenceValue) ?>" data-zr-report-rozdil-value>
          </div>
          <div class="zr_control_metric zr_control_metric_col">
            <?php // Vysvetleni odlisnych nakladu a sazeb pomaha porovnat COL s Google reportem. ?>
            <strong class="zr_control_label zr_control_label_col">COL <span class="zr_col_calculation" tabindex="0" data-cb-tooltip-multiline="1" title="COL = náklady / tržba bez DPH (tržba / 1,12) × 100 %.&#10;&#10;IS: denní náklady všech lidí s fixní mzdou na hlavní pobočce i bez směny + hodinové náklady podle odpracovaných hodin + PHM firemních i soukromých aut + náklady Wolt Drive. Mzdové sazby se berou z HR IS.&#10;&#10;Google: hodinové náklady podle směn + denní náklady všech manažerů hlavní pobočky i bez směny + PHM soukromých aut + náklady Wolt Drive. PHM firemních aut nezahrnuje.&#10;&#10;Rozdíl může způsobit také jiná sazba zaměstnance v HR IS a v Googlu.">Výpočet</span></strong>
            <strong class="zr_control_value zr_control_value_col" data-zr-report-col><?= h($reportColLabel) ?></strong>
            <input type="hidden" name="col_pomer" value="<?= h($reportColValue) ?>" data-zr-report-col-value>
          </div>
        </section>

        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_kuryr_section">
          <h4 class="card_section_title txt_seda"><?= h($slotLabels[2] ?? 'Slot 2') ?></h4>
          <?php if ($zrDeliveryWarningEligible): ?>
            <div
              data-zr-delivery-warning-host
              data-zr-delivery-warning-at="<?= h((string)$zrDeliveryWarningAtTs) ?>"
              data-zr-delivery-warning-ready="<?= $zrDeliveryWarningReady ? '1' : '0' ?>"
              <?= $zrShowOwnDeliveryNotice ? '' : 'hidden' ?>
            >
            <?php if ($zrShowOwnDeliveryNotice): ?>
            <div class="zr_delivery_status_info">
              <div class="zr_delivery_status_summary">
                Započteno <?= h(cb_format('i', $zrOwnDeliveryCount)) ?> rozvozů.
                <?php if ($zrOwnDeliveryWithoutConfirmationCount > 0): ?>
                  Bez potvrzeného doručení v Restii: <?= h(cb_format('i', $zrOwnDeliveryWithoutConfirmationCount)) ?>.
                <?php endif; ?>
                <?php if ($zrDeliveryWithoutCourierCount > 0): ?>
                  <strong>Bez přiřazeného kurýra v Restii: <?= h(cb_format('i', $zrDeliveryWithoutCourierCount)) ?>.</strong>
                <?php endif; ?>
              </div>
              <?php if ($zrDeliveryIssues !== []): ?>
                <div class="zr_delivery_issue_list">
                  <?php foreach ($zrDeliveryIssues as $zrDeliveryIssue): ?>
                    <?php
                    $zrIssueCouriers = array_values(array_filter(array_map('trim', (array)($zrDeliveryIssue['couriers'] ?? []))));
                    $zrIssueCourierLabel = !empty($zrDeliveryIssue['without_courier'])
                        ? 'kurýr nepřiřazen'
                        : ($zrIssueCouriers !== [] ? implode(' / ', $zrIssueCouriers) : 'kurýr neuveden');
                    $zrIssueStatusLabel = trim((string)($zrDeliveryIssue['status_label'] ?? 'Neznámý stav'));
                    $zrIssueMinutes = $zrDeliveryIssue['minutes_in_status'] ?? null;
                    $zrIssueFlags = [];
                    if (!empty($zrDeliveryIssue['multiple_couriers'])) {
                        $zrIssueFlags[] = 'více kurýrů';
                    }
                    if (!empty($zrDeliveryIssue['without_delivery_confirmation'])) {
                        $zrIssueFlags[] = 'dosud nedoručeno';
                    }
                    ?>
                    <div class="zr_delivery_issue_row">
                      <strong>Obj. <?= h((string)($zrDeliveryIssue['order_number'] ?? '')) ?></strong>
                      <span>· <?= h($zrIssueCourierLabel) ?></span>
                      <span>· <?= h($zrIssueStatusLabel) ?><?= is_int($zrIssueMinutes) ? ' ' . h(cb_format('i', $zrIssueMinutes)) . ' min' : '' ?></span>
                      <?php if ($zrIssueFlags !== []): ?><span>· <?= h(implode(', ', $zrIssueFlags)) ?></span><?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            </div>
          <?php endif; ?>
          <div style="width:220px;margin-bottom:3px;">
            <select data-zr-add-person="kuryr"<?= $zrEditableDisabledAttr ?>>
              <?= $renderUserSelectOptions($kuryrOptions, 0, 'Vyber kurýra', $usedKuryrIds) ?>
            </select>
          </div>
          <table class="zr_table zr_person_table" style="width:100%;" data-zr-people-list="kuryr" data-zr-delivery-counts="<?= h($kuryrDeliveryCountsJson) ?>">
            <thead>
              <tr>
                <th class="txt_l" style="width:220px;white-space:nowrap;"><?= h($slotLabels[2] ?? 'Slot 2') ?></th>
                <th class="txt_l" style="width:58px;white-space:nowrap;"><span class="zr_time_label">Směna od</span></th>
                <th class="txt_l" style="width:58px;white-space:nowrap;"><span class="zr_time_label">Směna do</span></th>
                <th class="zr_pause_heading"><span class="zr_pause_pair"><span>Pauza od</span><span>Pauza do</span></span></th>
                <th class="txt_l" style="width:70px;white-space:nowrap;">Odprac.</th>
                <th class="txt_l" style="width:48px;white-space:nowrap;">Rozvozů</th>
                <th class="txt_l" style="width:48px;white-space:nowrap;">Ručně</th>
                <th class="txt_l" style="width:34px;white-space:nowrap;">Vl. vůz</th>
                <th class="txt_l" style="white-space:nowrap;">PHM</th>
              </tr>
            </thead>
            <tbody data-zr-saved-list="kuryr">
              <?php foreach ($kuryrRows as $row): ?>
                <?= $renderKuryrSavedRow($row, $renderTimeInput) ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </section>
        <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_note_section">
          <?php if ($previousNote !== ''): ?>
            <div style="margin-bottom:8px;">
              <div class="txt_seda text_12">Včerejší vzkaz</div>
              <div class="text_14"><?= h($previousNote) ?></div>
            </div>
          <?php endif; ?>
          <label class="txt_seda text_12" for="zr_note">Vzkaz pro další směnu nebo managera</label>
          <input
            id="zr_note"
            type="text"
            name="poznamka"
            value="<?= h($draftNote) ?>"
            data-zr-note
            <?= $zrEditableReadonlyAttr . $zrEditableDisabledAttr ?>
            style="width:100%;margin-top:4px;"
          >
        </section>
        <?php if ($zrKuryrUnmatchedNames !== []): ?>
          <section class="zr_restia_name_mismatches" aria-label="Nespárovaná jména kurýrů">
            <strong>Nespárovaná jména kurýrů v Restii:</strong>
            <table class="zr_restia_name_table">
              <tbody>
                <?php foreach ($zrKuryrUnmatchedNames as $zrUnmatchedName): ?>
                  <tr>
                    <td class="zr_restia_name_label">Restia:</td>
                    <td><?= h((string)($zrUnmatchedName['restia'] ?? '')) ?></td>
                    <td class="zr_restia_name_vs">—</td>
                    <td><?= (string)($zrUnmatchedName['reason'] ?? '') === 'nejednoznačný' ? 'více možných uživatelů' : 'uživatel nenalezen' ?></td>
                    <td>(<?= h(cb_format('i', (int)($zrUnmatchedName['count'] ?? 0))) ?> rozvozů)</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </section>
        <?php endif; ?>
      </div>
    </div>

    <aside class="zr_side gap_14">
      <div class="is-hidden" data-zr-card-subtitle-side="<?= h('Aktualizace v ' . (string)$lastRestiaUpdateLabel) ?>"></div>
      <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_restia_section">
        <div class="zr_restia_head">
          <h4 class="card_section_title txt_seda">Aktuální data z Restie</h4>
          <button
            type="button"
            class="zr_restia_refresh_btn"
            disabled
            data-zr-restia-refresh
            data-zr-restia-refresh-at="<?= h((string)$reportRefreshAtTs) ?>"
            title="Aktualizovat Restii"
            aria-label="Aktualizovat Restii"
          >↻</button>
        </div>
        <div class="zr_restia_total gap_4">
          <span class="zr_metric_label">Tržba</span>
          <strong class="zr_metric_value" data-zr-restia-trzba data-zr-value="<?= h(number_format((float)$restiaSummary['trzba'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['trzba'])) ?></strong>
        </div>
        <table class="zr_table zr_restia_table">
          <thead>
            <tr>
              <th class="zr_restia_key">Položka</th>
              <th class="zr_restia_value txt_r">Obj.</th>
              <th class="zr_restia_value txt_r">Kč</th>
            </tr>
          </thead>
          <tbody>
            <tr><td class="zr_restia_key">Wolt</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['wolt_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-wolt data-zr-value="<?= h(number_format((float)$restiaSummary['wolt'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['wolt'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Bolt</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['bolt_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-bolt data-zr-value="<?= h(number_format((float)$restiaSummary['bolt'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['bolt'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Foodora</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['dj_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-dj data-zr-value="<?= h(number_format((float)$restiaSummary['dj'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['dj'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Web</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['web_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-web data-zr-value="<?= h(number_format((float)$restiaSummary['web'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['web'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Wolt drive cash</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['wolt_cash_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-wolt-cash data-zr-value="<?= h(number_format((float)$restiaSummary['wolt_cash'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['wolt_cash'])) ?></strong></td></tr>
            <?php // Hotovostní Foodora má vlastní částku i datový atribut, nezávisle na online platbách. ?>
            <tr><td class="zr_restia_key">DJ cash</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['dj_cash_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong data-zr-restia-dj-cash data-zr-value="<?= h(number_format((float)$restiaSummary['dj_cash'], 2, '.', '')) ?>"><?= h(cb_format('p', $restiaSummary['dj_cash'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Ostatní</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['other_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong><?= h(cb_format('p', $restiaSummary['other'] ?? 0)) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Kontrola</td><td class="zr_restia_value txt_r"><?= h(cb_format('i', $restiaSummary['control_count'] ?? 0)) ?></td><td class="zr_restia_value txt_r"><strong><?= h(cb_format('p', $restiaSummary['control_amount'] ?? 0)) ?></strong></td></tr>
          </tbody>
        </table>
      </section>

      <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_ops_section">
        <h4 class="card_section_title txt_seda">Operativa a kontrola</h4>
        <table class="zr_table zr_restia_table">
          <tbody>
            <tr><td class="zr_restia_key">Zrušené obj. ks</td><td class="zr_restia_value txt_r"><strong data-zr-cancel-count><?= h(cb_format('i', $restiaSummary['cancel_count'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Zrušené obj. Kč</td><td class="zr_restia_value txt_r"><strong data-zr-cancel-value><?= h(cb_format('p', $restiaSummary['cancel_value'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Zpožděné rozvozy +5 min</td><td class="zr_restia_value txt_r"><strong data-zr-delay-count><?= h(cb_format('i', $restiaSummary['delay_count'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Průměrný make time</td><td class="zr_restia_value txt_r"><strong data-zr-make-time><?= h($makeTimeLabel) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Výdajové doklady</td><td class="zr_restia_value txt_r"><strong data-zr-docs-count><?= h(cb_format('i', $restiaSummary['docs_count'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Nezrušené celkem</td><td class="zr_restia_value txt_r"><strong data-zr-orders-total><?= h(cb_format('i', $restiaSummary['orders_total'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Naše rozvozy</td><td class="zr_restia_value txt_r"><strong data-zr-own-deliveries><?= h(cb_format('i', $restiaSummary['own_deliveries'])) ?></strong></td></tr>
            <tr><td class="zr_restia_key">Pozdě WoltDrive 5+</td><td class="zr_restia_value txt_r"><strong data-zr-woltdrive-late><?= h(cb_format('i', $restiaSummary['woltdrive_late'])) ?></strong></td></tr>
          </tbody>
        </table>
      </section>
    </aside>
    <section class="card_section bg_bila zaobleni_10 odstup_vnitrni_10 zr_section zr_storno_section">
    <h4 class="card_section_title txt_seda">Stornované objednávky</h4>
    <?php if ((array)($stornoRows ?? []) === []): ?>
      <div class="txt_seda text_12">Žádné stornované objednávky.</div>
    <?php else: ?>
      <table class="zr_table zr_storno_table">
        <thead>
          <tr>
            <th class="txt_r zr_storno_col_order">Č. obj.</th>
            <th class="txt_r zr_storno_col_customer">Zákazník</th>
            <th class="txt_r zr_storno_col_time">Vytvořena</th>
            <th class="txt_r zr_storno_col_time">Vyrobena</th>
            <th class="txt_r zr_storno_col_time">Stornována</th>
            <th class="txt_r zr_storno_col_price">Cena</th>
            <th class="txt_l">Důvod stornování</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ((array)$stornoRows as $stornoRow): ?>
            <?php
              // id_obj je technický klíč pro poznámku a rozbalení; uživateli se ukazuje
              // pouze společně připravené číslo objednávky.
              $zrStornoIdObj = (int)($stornoRow['id_obj'] ?? 0);
              $zrStornoCislo = cb_objednavka_cislo($stornoRow);
              $zrStornoSleva = abs((float)($stornoRow['sleva'] ?? 0));
              $zrStornoDetailId = 'zr_storno_detail_' . $zrStornoIdObj;
              $zrStornoCasDokonc = cb_format('t', $stornoRow['cas_dokonc'] ?? null);
            ?>
            <tr>
              <td class="txt_r"<?= $zrStornoCislo['tooltip'] !== '' ? ' title="' . h($zrStornoCislo['tooltip']) . '"' : '' ?>>
                <button type="button" class="zr_storno_toggle" data-zr-storno-toggle aria-expanded="false" aria-controls="<?= h($zrStornoDetailId) ?>"><?= h($zrStornoCislo['zkracene']) ?></button>
              </td>
              <td class="txt_r"><?= h((string)($stornoRow['zakaznik_jmeno'] ?? '')) ?></td>
              <td class="txt_r"><?= h(cb_format('t', $stornoRow['cas_vytvor'] ?? null)) ?></td>
              <td class="txt_r"><?= h($zrStornoCasDokonc !== '' ? $zrStornoCasDokonc : '–') ?></td>
              <td class="txt_r"><?= h(cb_format('t', $stornoRow['cas_storna'] ?? null)) ?></td>
              <td class="txt_r"><?= h(cb_format('p', $stornoRow['cena_celk'] ?? 0)) ?></td>
              <td>
                <input
                  type="text"
                  name="storno_poznamka[<?= h((string)$zrStornoIdObj) ?>]"
                  maxlength="255"
                  value="<?= h((string)($stornoRow['poznamka'] ?? '')) ?>"
                  data-zr-storno-note
                  required
                  data-id-obj="<?= h((string)$zrStornoIdObj) ?>"
                  data-zr-storno-saved-value="<?= h((string)($stornoRow['poznamka'] ?? '')) ?>"
                  <?= $zrEditableReadonlyAttr ?>
                >
                <span class="txt_seda text_11" data-zr-storno-status aria-live="polite" hidden></span>
              </td>
            </tr>
            <tr id="<?= h($zrStornoDetailId) ?>" data-zr-storno-detail hidden>
              <td colspan="7" class="zr_storno_detail_cell">
                <?php if ((array)($stornoRow['polozky'] ?? []) === []): ?>
                  <span class="txt_seda">Položky objednávky nejsou dostupné.</span>
                <?php else: ?>
                  <div class="zr_storno_items_title">Položky v objednávce: <?= h($zrStornoCislo['cele']) ?></div>
                  <table class="zr_storno_items">
                    <tbody>
                      <?php foreach ((array)$stornoRow['polozky'] as $stornoItem): ?>
                        <tr>
                          <td class="zr_storno_item_qty"><?= h((string)($stornoItem['mnozstvi'] ?? 0)) ?>×</td>
                          <td><?= h((string)($stornoItem['nazev'] ?? 'Položka')) ?><?= trim((string)($stornoItem['poznamka'] ?? '')) !== '' ? ' — ' . h((string)$stornoItem['poznamka']) : '' ?></td>
                          <td class="txt_r"><?= h(cb_format('p', $stornoItem['cena_celk'] ?? 0)) ?></td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if ($zrStornoSleva > 0): ?>
                        <tr>
                          <td></td>
                          <td>Sleva</td>
                          <td class="txt_r zr_storno_item_discount_value">−<?= h(cb_format('p', $zrStornoSleva)) ?></td>
                        </tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </section>
    <?php if ($zrCanUnlockFinalReport && !$zrIsEditingFinalReport && ($formMode ?? '') === 'final_readonly' && $reportBranchId > 0): ?>
      <button
        type="button"
        class="zr_submit"
        data-zr-edit-final-button
        style="background:#c62828;border-color:#b71c1c;color:#fff;cursor:pointer;opacity:1;"
      >Editovat tento report</button>
    <?php elseif (!empty($canEditReport) && $reportBranchId > 0): ?>
      <button
        type="button"
        class="zr_submit"
        disabled
        data-zr-submit
        data-zr-submit-locked-text="<?= h($zrSubmitLockedText) ?>"
        data-zr-submit-ready-text="<?= h($zrSubmitReadyText) ?>"
        data-zr-submit-missing-text="Vyplň všechna povinná data reportu"
        data-zr-submit-at="<?= h((string)($zrIsEditingFinalReport ? 0 : $reportSaveAtTs)) ?>"
        <?php if ($zrIsEditingFinalReport): ?>style="background:#2e7d32;border-color:#1b5e20;color:#fff;cursor:pointer;opacity:1;"<?php else: ?>style="background:#d9dee8;border-color:#c1c9d6;color:#5f6b7a;cursor:not-allowed;opacity:1;"<?php endif; ?>
      ><?= h($zrIsEditingFinalReport ? $zrSubmitReadyText : 'Report bude možné uložit za 0:00:00') ?></button>
    <?php endif; ?>
  </div>
  <?php if ($zrHasManualDifferences): ?>
    <section class="zr_manual_differences" aria-label="Informace o rozdílech oproti Google reportu">
      <strong>Informace o rozdílech</strong>
      <div class="zr_manual_differences_rows">
        <?php foreach ($zrManualDifferenceRows as $zrDifferenceRow): ?>
          <?php $zrDifferenceFormatType = (string)($zrDifferenceRow['format'] ?? 'number'); ?>
          <span><b><?= h((string)($zrDifferenceRow['item'] ?? '')) ?></b>: IS <?= h($zrDifferenceFormat($zrDifferenceRow['is'] ?? null, $zrDifferenceFormatType)) ?> · Google <?= h($zrDifferenceFormat($zrDifferenceRow['google'] ?? null, $zrDifferenceFormatType)) ?></span>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
</form>
