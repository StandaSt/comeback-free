<?php
/* Vykresli jednotny formular noveho nebo vybraneho pracovniho vztahu.
 * Blok noveho vztahu je videt vzdy, ale zadavat lze az po volbe Upravit zamestnance.
 * Zanik predchoziho HPP vyzaduje samostatny souhlas.
 */
// Pridani i uprava sdileji rezim karty a pravo personalisty; prazdny vztah neni vyjimkou.
$relationCanEdit = $isEdit && cb_pravo_ma(307);
$relationFormId = $relationIsNew ? 'hr-work-relation-add-form' : 'hr-work-relation-form';
$relationSaved = $workRelation;
if ($relationIsNew) $workRelation = ['id_pracovni_vztah'=>0,'datum_nastupu'=>'','id_pracovni_vztah_typ'=>0,
    'uvazek'=>null,'hodin_tydne'=>null,'id_mzda_typ'=>null,'mzda_castka'=>null];
$relationHpp = array_values(array_filter($workRelations, static fn(array $v): bool => (int)$v['id_pracovni_vztah_typ']===1
    && ($relationIsNew || (int)$v['id_pracovni_vztah']!==(int)($workRelation['id_pracovni_vztah']??0))));
?>
        <section class="hr_panel" data-hr-employee-block="<?= $relationIsNew ? 'relation-add' : 'relation' ?>">
            <div class="hr_panel_header"><h2 class="hr_panel_title"><?= $relationIsNew ? 'Přidat pracovní vztah' : 'Pracovní poměr' ?></h2><?php if ($relationCanEdit && ($relationIsNew || $workRelation !== null)): ?><button class="hr_primary_button" type="submit" form="<?= h($relationFormId) ?>" data-hr-employee-save><?= $relationIsNew ? 'Přidat vztah' : 'Uložit změny' ?></button><?php endif; ?></div>
            <?php if (!$relationIsNew && $workRelation === null): ?>
                <p class="hr_empty_state">Aktuální pracovní poměr není evidován.</p>
            <?php else: ?>
                <?php
                $workStart = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$workRelation['datum_nastupu']);
                $workStartValue = $workStart === false ? '' : $workStart->format('d.m.Y');
                $workTypeId = (int)$workRelation['id_pracovni_vztah_typ'];
                $workTypeIsSet = in_array($workTypeId, [1, 2, 3, 5], true);
                $workloadCode = $workTypeId === 3
                    ? 0
                    : ($workRelation['uvazek'] === null ? null : (int)$workRelation['uvazek']);
                $workHours = $workRelation['hodin_tydne'] === null ? '' : rtrim(rtrim(number_format((float)$workRelation['hodin_tydne'], 1, '.', ''), '0'), '.');
                $salaryTypeId = $workRelation['id_mzda_typ'] === null ? null : (int)$workRelation['id_mzda_typ'];
                $salaryAmount = $workRelation['mzda_castka'] === null ? '' : (string)$workRelation['mzda_castka'];
                $selectedBenefitIds = $relationIsNew ? [] : hr_fetch_employee_work_benefit_ids($db, (int)$workRelation['id_pracovni_vztah'],$workDay);
                ?>
                <?php // Aktualni pracovni pomer pouziva stejna pole v obou rezimech; citaci rezim je pouze uzamkne. ?>
                <form id="<?= h($relationFormId) ?>" data-hr-employee-form="<?= $relationIsNew ? 'relation-add' : 'relation' ?>" class="hr_form<?= $relationCanEdit ? '' : ' hr_employee_read_mode' ?>" data-hr-work-relation-form data-hr-relation-end="<?= h($relationIsNew ? '' : (string)($workRelation['datum_ukonceni']??'')) ?>" data-hr-hpp-relations="<?= h(json_encode($relationHpp, JSON_THROW_ON_ERROR)) ?>" data-hr-work-type-hpp="1" data-hr-work-type-dpp="2" data-hr-work-type-dpc="3"<?= $relationCanEdit ? ' method="post" action="' . h(cb_root_url('index.php?m=hr&page=zamestnanec&id=' . rawurlencode((string)$employee['id_person']) . '&sekce=pracovni_pomer&upravit=1')) . '"' : '' ?>>
                    <?php if ($relationCanEdit): ?><input type="hidden" name="id_pracovni_vztah" value="<?= (int)$workRelation['id_pracovni_vztah'] ?>"><input type="hidden" name="cb_action" value="<?= $relationIsNew ? 'hr_pracovni_pomer_pridat' : 'hr_pracovni_pomer_upravit' ?>"><input type="hidden" name="id_person" value="<?= h((string)$employee['id_person']) ?>"><?php endif; ?>
                    <fieldset class="hr_employee_mode_fields"<?= $relationCanEdit ? '' : ' disabled' ?>>
                    <div class="hr_work_relation_fields">
                        <label class="hr_form_label" ><span class="hr_form_label_text">Typ vztahu</span><select required name="id_pracovni_vztah_typ" data-hr-work-relation-type><option value=""<?= !$workTypeIsSet ? ' selected' : '' ?>>Zvolte typ prac. vztahu</option><?php foreach ($workTypes as $workType): ?><?php if (!$relationIsNew && (int)$workType['id']!==$workTypeId) continue; ?><option value="<?= h((string)$workType['id']) ?>"<?= $workTypeId === (int)$workType['id'] ? ' selected' : '' ?>><?= h($workType['label']) ?></option><?php endforeach; ?></select></label>
                        <label class="hr_form_label" ><span class="hr_form_label_text">Datum nástupu</span><input required name="datum_nastupu" data-cb-date value="<?= h($workStartValue) ?>"></label>
                        <label class="hr_form_label" data-hr-workload-kind-cell ><span class="hr_form_label_text">Úvazek</span><select name="uvazek" data-hr-workload-kind><option value=""<?= $workloadCode === null ? ' selected' : '' ?>>Nezadáno</option><option value="1"<?= $workloadCode === 1 ? ' selected' : '' ?>>Plný</option><option value="2"<?= $workloadCode === 2 ? ' selected' : '' ?>>Poloviční</option><option value="4"<?= $workloadCode === 4 ? ' selected' : '' ?>>Čtvrtinový</option><option value="0"<?= $workloadCode === 0 ? ' selected' : '' ?>>Vlastní</option></select></label>
                        <label class="hr_form_label" data-hr-workload-hours-cell ><span class="hr_form_label_text">Hodin týdně</span><input type="text" inputmode="decimal" name="hodin_tydne" data-hr-workload-hours maxlength="4" value="<?= h($workHours) ?>"></label>
                        <label class="hr_form_label" data-hr-workload-dpp-cell hidden  ><span class="hr_form_label_text">DPP</span>Max. limit je 300 hod. za rok</label>
                        <label class="hr_form_label" ><span class="hr_form_label_text">Typ mzdy</span><select name="id_mzda_typ" data-hr-salary-type><option value=""<?= $salaryTypeId === null ? ' selected' : '' ?>>Nezadáno</option><?php foreach ($salaryTypes as $salaryType): ?><option value="<?= h((string)$salaryType['id']) ?>"<?= $salaryTypeId === (int)$salaryType['id'] ? ' selected' : '' ?>><?= h($salaryType['label']) ?></option><?php endforeach; ?></select></label>
                        <label class="hr_form_label" ><span class="hr_form_label_text" data-hr-salary-label>Částka Kč / hodinu</span><input type="text" inputmode="numeric" pattern="[0-9]*" name="mzda_castka" data-hr-salary-amount required maxlength="10" value="<?= h($salaryAmount) ?>"></label>
                        <label class="hr_form_label"><span class="hr_form_label_text">Platí od</span><input name="platnost_od" data-cb-date required value="<?= h($relationCanEdit ? (new DateTimeImmutable($workDay))->format('d.m.Y') : hr_format_date($workDay)) ?>"></label>
                    </div>
                    <?php if ($relationCanEdit): ?>
                    <label data-hr-hpp-confirm hidden class="hr_form_label_text"><input type="checkbox" name="potvrdit_hpp" value="1"> <span data-hr-hpp-warning></span></label>
                    <input type="hidden" name="potvrzene_hpp" value="" data-hr-hpp-ids>
                    <?php endif; ?>
                    <fieldset class="hr_work_benefits_fieldset">
                        <legend class="hr_form_label_text">Benefity</legend>
                        <div class="hr_work_benefits">
                            <?php foreach ($activeBenefits as $benefit): ?>
                                <label class="hr_form_label_text" style="white-space:nowrap"><input type="checkbox" name="benefity[]" value="<?= h((string)$benefit['id']) ?>"<?= in_array((int)$benefit['id'], $selectedBenefitIds, true) ? ' checked' : '' ?>> <?= h($benefit['label']) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    </fieldset>
                </form>
            <?php endif; ?>
        </section>
<?php $workRelation = $relationSaved; ?>
