<?php
declare(strict_types=1);
/* Účel: Samostatný pohled na úpravu názvů, dostupnosti a pořadí typů dokumentů HR. */
$canOrderTypes = hr_dokumenty_typy_ma_poradi($db);
// Všechny formuláře zůstávají ve správě typů i po potvrzení nebo chybě.
$typeFields = static function(int $id) use ($documentPerson): void { ?>
    <input type="hidden" name="cb_action" value="hr_dokument_typ_ulozit">
    <input type="hidden" name="id_person" value="<?= $documentPerson ?>">
    <input type="hidden" name="id_dokument_typ" value="<?= $id ?>">
<?php }; ?>
<section class="hr_panel" id="hr-employee-documents" data-hr-employee-block="documents">
    <div class="hr_panel_header">
        <h2 class="hr_panel_title">Správa typů dokumentů</h2>
        <a class="hr_panel_link" href="<?= h($documentUrl()) ?>">Zpět na dokumenty</a>
    </div>
    <div class="hr_doc_catalog">
        <form id="hr-doc-type-0" data-hr-employee-form="documents" class="hr_form hr_doc_catalog_edit" method="post" action="<?= h($typeAdminUrl) ?>">
            <?php $typeFields(0); ?>
            <label class="hr_doc_catalog_name">Nový typ <input name="nazev_typu" maxlength="120" required></label>
            <button class="hr_primary_button" type="submit">Přidat typ</button>
        </form>
        <?php if (!$canOrderTypes): ?>
            <p class="hr_muted">Ukládání pořadí bude dostupné po aktualizaci databáze.</p>
        <?php endif; ?>
        <ul class="hr_doc_list hr_doc_catalog_list">
            <?php foreach ($types as $index=>$type):
                $id = (int)$type['id_dokument_typ']; ?>
                <li class="hr_doc_catalog_row">
                    <form id="hr-doc-type-<?= $id ?>" data-hr-employee-form="documents" class="hr_form hr_doc_catalog_edit" method="post" action="<?= h($typeAdminUrl) ?>">
                        <?php $typeFields($id); ?>
                        <div class="hr_doc_catalog_name">
                            <input name="nazev_typu" aria-label="<?= h('Název typu '.$type['nazev']) ?>" maxlength="120" value="<?= h($type['nazev']) ?>" required></div>
                        <label><input type="checkbox" name="aktivni" value="1"<?= $type['aktivni'] ? ' checked' : '' ?>> V nabídce</label>
                        <button class="hr_secondary_button" type="submit">Uložit typ</button>
                    </form>
                    <div class="hr_doc_catalog_moves">
                        <?php foreach (['nahoru'=>[-1,'↑'],'dolu'=>[1,'↓']] as $direction=>[$offset,$arrow]):
                            $adjacent = (int)($types[$index+$offset]['id_dokument_typ'] ?? 0);
                            $description = 'Posunout '.$type['nazev'].($offset < 0 ? ' nahoru' : ' dolů'); ?>
                            <form method="post" action="<?= h($typeAdminUrl) ?>">
                                <?php $typeFields($id); ?>
                                <input type="hidden" name="smer_poradi" value="<?= h($direction) ?>">
                                <input type="hidden" name="sousedni_typ" value="<?= $adjacent ?>">
                                <button class="hr_secondary_button" type="submit" aria-label="<?= h($description) ?>"<?= !$canOrderTypes || !$adjacent ? ' disabled' : '' ?>><?= $arrow ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</section>
