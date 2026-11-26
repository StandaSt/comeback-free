<?php
declare(strict_types=1);
/* Účel: Zobrazuje výběr souboru, společný řádek názvu a uložení a samostatný filtrovaný seznam. */
$documentUser = hr_current_user_id();
$canReadDocuments = cb_pravo_ma(301);
$documentReady = $canReadDocuments && hr_dokumenty_sprava_pripravena($db);
$canEditDocuments = $documentReady && cb_pravo_ma(307);
$canManageTypes = $documentReady && hr_dokumenty_ciselnik_ma_pravo();
$manageTypes = $canManageTypes && ($_GET['sprava_typu'] ?? '') === '1';
$includeRemoved = $canEditDocuments && ($_GET['odstranene'] ?? '') === '1';
$activeYear = isset($_GET['rok']) && is_scalar($_GET['rok']) ? (int)$_GET['rok'] : null;
$activeType = max(0, (int)($_GET['typ_dokumentu'] ?? 0));
$documentPerson = (int)$employee['id_person'];
$baseParams = ['m'=>'hr','page'=>'zamestnanec','id'=>$documentPerson,'sekce'=>'dokumenty'];
$documentUrl = static fn(array $params=[]): string => cb_root_url('index.php?'.http_build_query($baseParams + $params));
$types = $canReadDocuments ? hr_dokumenty_typy($db) : [];
$typeAdminUrl = $documentUrl(['sprava_typu'=>1]);
if ($manageTypes) {
    require __DIR__.'/hr_dokumenty_ciselnik.php';
    return;
}
$yearTabs = $documentReady ? hr_dokumenty_roky($db, $documentUser, $documentPerson, $includeRemoved) : [];
if (!$documentReady || ($activeYear !== null && !in_array($activeYear, $yearTabs, true))) $activeYear = null;
$employeeDocuments = $canReadDocuments ? hr_fetch_employee_documents($db, $documentUser, $documentPerson, 5000,
    ['year'=>$activeYear,'type'=>$activeType,'removed'=>$includeRemoved]) : [];
$filterParams = array_filter(['typ_dokumentu'=>$activeType,'odstranene'=>$includeRemoved ? 1 : null]);
$today = new DateTimeImmutable('today');
$warningDate = $today->modify('+30 days')->format('Y-m-d');
$yearsForInput = range((int)$today->format('Y'), 2017);

// Pole sdílí formulář vložení i úpravy, aby se stejné dokumentové údaje popisovaly shodně.
$renderDocumentFields = static function(array $row) use ($types, $yearsForInput): void { ?>
    <label>Typ dokumentu <select name="id_dokument_typ" required>
        <option value="">Vyberte typ</option>
        <?php foreach ($types as $type):
            $selected = (int)($row['id_dokument_typ'] ?? 0) === (int)$type['id_dokument_typ'];
            if (!$selected && !(int)$type['aktivni']) continue; ?>
            <option value="<?= (int)$type['id_dokument_typ'] ?>"<?= $selected ? ' selected' : '' ?>><?= h($type['nazev']) ?></option>
        <?php endforeach; ?>
    </select></label>
    <label>Rok <select name="rok_dokumentu" required>
        <option value="">Vyberte rok</option>
        <?php foreach ($yearsForInput as $year): ?>
            <option value="<?= $year ?>"<?= (int)($row['rok_dokumentu'] ?? 0)===$year ? ' selected' : '' ?>><?= $year ?></option>
        <?php endforeach; ?>
    </select></label>
    <?php foreach (['datum_podpisu'=>'Datum podpisu','platnost_od'=>'Platí od','platnost_do'=>'Platí do'] as $column=>$label): ?>
        <label><?= h($label) ?> <input type="date" name="<?= h($column) ?>" value="<?= h(substr((string)($row[$column] ?? ''),0,10)) ?>"></label>
    <?php endforeach; ?>
<?php }; ?>
<?php // Koncovka je součástí popisku pole a neposílá se jako údaj formuláře.
$renderDocumentName = static function(string $name, string $suffix, bool $isNew = false): void { ?>
    <label class="hr_doc_name"<?= $isNew ? ' data-hr-document-name' : '' ?>>
        <span>Název dokumentu</span>
        <span class="hr_doc_name_parts">
            <input name="nazev_bez_koncovky" maxlength="<?= 200 - strlen($suffix) ?>" required value="<?= h($name) ?>"<?= $isNew ? ' disabled' : '' ?>>
            <span class="hr_doc_suffix"<?= $isNew ? ' data-hr-document-suffix' : '' ?>><?= h($suffix) ?></span>
        </span>
    </label>
<?php }; ?>
<?php // Společný obal obnoví seznam po uložení a současně zachová ostatní rozepsané formuláře. ?>
<div class="hr_doc_panels" id="hr-employee-documents" data-hr-employee-block="documents">
    <?php if ($canEditDocuments): ?>
        <section class="hr_panel" id="hr-doc-upload" aria-labelledby="hr-doc-upload-title">
            <div class="hr_panel_header">
                <h2 class="hr_panel_title" id="hr-doc-upload-title">Přidání dokumentu</h2>
            </div>
            <form id="hr-documents-form" data-hr-employee-form="documents" class="hr_form hr_doc_fields" method="post" enctype="multipart/form-data"
                action="<?= h($documentUrl()) ?>">
                <input type="hidden" name="cb_action" value="hr_zamestnanec_dokumenty_pridat">
                <input type="hidden" name="id_person" value="<?= $documentPerson ?>">
                <div class="hr_doc_metadata"><?php $renderDocumentFields(['rok_dokumentu'=>(int)$today->format('Y')]); ?></div>
                <div class="hr_doc_file">
                    <span class="hr_doc_file_label">Soubor</span>
                    <div class="hr_doc_file_selection">
                        <button type="button" class="hr_secondary_button" data-hr-document-choose
                            aria-describedby="hr-doc-file-error">Vybrat soubor</button>
                        <span class="hr_doc_file_original" data-hr-document-original hidden></span>
                        <button type="button" class="hr_secondary_button" data-hr-document-clear hidden>Zrušit výběr</button>
                    </div>
                    <input type="file" name="dokumenty[]" data-hr-document-files data-hr-document-picker
                        data-max-file="<?= $documentLimits['file'] ?>" required accept=".pdf,.jpg,.jpeg,.png" hidden>
                    <p class="hr_doc_file_error" id="hr-doc-file-error" role="alert"></p>
                </div>
                <div class="hr_doc_name_row" hidden><?php $renderDocumentName('', '', true); ?></div>
                <div class="hr_doc_save_cell" hidden>
                    <button type="submit" class="hr_primary_button" data-hr-document-save hidden>Uložit dokument</button>
                </div>
            </form>
        </section>
    <?php endif; ?>
    <section class="hr_panel" id="hr-doc-saved" aria-labelledby="hr-doc-saved-title">
        <div class="hr_panel_header hr_doc_saved_header">
            <h2 class="hr_panel_title" id="hr-doc-saved-title">Uložené dokumenty</h2>
            <?php if ($canReadDocuments): ?>
                <div class="hr_doc_actions">
                    <a class="hr_secondary_button" href="<?= h(cb_root_url('index.php?m=hr&page=dokumenty&konci=1')) ?>">Dokumenty před koncem platnosti</a>
                    <?php if ($canManageTypes): ?><a class="hr_secondary_button" href="<?= h($typeAdminUrl) ?>">Spravovat typy dokumentů</a><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if (!$canReadDocuments): ?>
            <p class="hr_empty_state">Nemáte oprávnění zobrazit dokumenty zaměstnance.</p>
        <?php elseif (!$documentReady): ?>
            <p class="hr_empty_state">Úprava dokumentů čeká na aktualizaci databáze. Uložené dokumenty lze otevřít.</p>
        <?php endif; ?>
        <?php if ($documentReady): ?>
            <form method="get" action="<?= h(cb_root_url('index.php')) ?>" class="hr_doc_actions hr_doc_filters" data-cb-module-filter="1" data-hr-document-filter>
                <?php foreach ($baseParams + ($activeYear !== null ? ['rok'=>$activeYear] : []) as $field=>$value): ?>
                    <input type="hidden" name="<?= h($field) ?>" value="<?= h((string)$value) ?>">
                <?php endforeach; ?>
                <label>Typ <select name="typ_dokumentu"><option value="0">Všechny typy</option>
                    <?php foreach ($types as $type): ?><option value="<?= (int)$type['id_dokument_typ'] ?>"<?= $activeType===(int)$type['id_dokument_typ'] ? ' selected' : '' ?>><?= h($type['nazev']) ?></option><?php endforeach; ?>
                </select></label>
                <?php if ($canEditDocuments): ?>
                    <label class="hr_doc_removed_filter">
                        <input type="checkbox" name="odstranene" value="1"<?= $includeRemoved ? ' checked' : '' ?>>
                        <span>Zobrazit i odstraněné</span>
                    </label>
                <?php endif; ?>
                <nav aria-label="Rok dokumentu" class="hr_doc_actions hr_doc_years" data-cb-preserve-page="1">
                    <?php foreach ([null, ...$yearTabs] as $year):
                        $query = $filterParams + ($year !== null ? ['rok'=>$year] : []); ?>
                        <a href="<?= h($documentUrl($query)) ?>" class="hr_secondary_button"<?= $activeYear === $year ? ' aria-current="page"' : '' ?>><?= $year === null ? 'Všechny roky' : ($year ?: 'Bez roku') ?></a>
                    <?php endforeach; ?>
                </nav>
            </form>
        <?php endif; ?>
        <?php if ($canReadDocuments && !$employeeDocuments): ?>
            <p class="hr_employee_empty_block">Pro tento výběr nejsou žádné dokumenty.</p>
        <?php endif; ?>
        <ul class="hr_doc_list">
            <?php foreach ($employeeDocuments as $document):
                $removed = $document['zruseno'] !== null;
                $openUrl = $employeeDocumentOpenUrl($document);
                $key = (int)$document['id_dokument'].'-'.(int)$document['verze'];
                $documentHidden = static function(string $action) use ($document, $documentPerson): void { ?>
                    <input type="hidden" name="cb_action" value="<?= h($action) ?>">
                    <input type="hidden" name="id_person" value="<?= $documentPerson ?>">
                    <input type="hidden" name="id_dokument" value="<?= (int)$document['id_dokument'] ?>">
                    <input type="hidden" name="verze" value="<?= (int)$document['verze'] ?>">
                    <input type="hidden" name="dokument_revize" value="<?= h(hr_dokumenty_revize($document)) ?>">
                <?php };
                $expiry = $document['platnost_do'];
                $expiryStatus = $expiry && $expiry < $today->format('Y-m-d') ? 'Platnost skončila' :
                    ($expiry && $expiry <= $warningDate ? 'Brzy končí' : '');
                ?>
                <li class="hr_doc_row">
                    <div class="hr_doc_identity">
                        <?php if ($removed): ?><strong><?= h($document['nazev']) ?></strong>
                        <?php else: ?><a class="hr_table_link" href="<?= h($openUrl) ?>" target="_blank" rel="noopener"><strong><?= h($document['nazev']) ?></strong></a><?php endif; ?>
                        <small><?= h($document['typ']) ?> · <?= $document['rok_dokumentu'] ?? 'Bez roku' ?> · Vloženo <?= h(hr_format_date($document['vytvoreno'])) ?>
                            <?php if ($document['datum_podpisu']): ?> · Podpis <?= h(hr_format_date($document['datum_podpisu'])) ?><?php endif; ?>
                            <?php if ($document['platnost_od']): ?> · Platí od <?= h(hr_format_date($document['platnost_od'])) ?><?php endif; ?>
                            <?php if ($expiry): ?> · Platí do <?= h(hr_format_date($expiry)) ?><?php endif; ?>
                        </small>
                        <?php if ($removed): ?><small class="hr_doc_red">Odstraněno <?= h(hr_format_date($document['zruseno'])) ?>, uživatel č. <?= (int)$document['id_user_odstranil'] ?></small>
                        <?php elseif ($expiryStatus !== ''): ?><small class="hr_doc_red"><?= h($expiryStatus) ?></small><?php endif; ?>
                        <details><summary>Podrobnosti</summary>
                            <p>Původní jméno souboru <?= h($document['puvodni_nazev'] ?: 'není uvedeno') ?></p>
                            <?php if (!$removed) hr_document_import_detail($document, $openUrl, false); ?>
                        </details>
                    </div>
                    <div class="hr_doc_actions">
                        <?php if (!$removed): ?>
                            <a class="hr_secondary_button" href="<?= h($openUrl.'&stahnout=1') ?>">Stáhnout</a>
                            <?php require __DIR__.'/hr_dokument_predat.php'; ?>
                        <?php endif; ?>
                        <?php if ($canEditDocuments): ?>
                            <?php if (!$removed): ?>
                                <details class="hr_doc_edit"><summary>Upravit</summary>
                                    <form id="hr-doc-edit-<?= $key ?>" data-hr-employee-form="documents" method="post" action="<?= h($documentUrl()) ?>" class="hr_form hr_doc_fields">
                                        <?php $documentHidden('hr_zamestnanec_dokument_upravit'); ?>
                                        <?php $suffix = hr_dokumenty_koncovka($document['ulozeny_nazev']);
                                        $renderDocumentName(hr_dokumenty_nazev_bez_koncovky($document['nazev'], $suffix), $suffix); ?>
                                        <?php $renderDocumentFields($document); ?>
                                        <button class="hr_primary_button" type="submit">Uložit změny</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <form method="post" action="<?= h($documentUrl()) ?>">
                                <?php $documentHidden($removed ? 'hr_zamestnanec_dokument_obnovit' : 'hr_zamestnanec_dokument_odstranit'); ?>
                                <button class="hr_secondary_button<?= $removed ? '' : ' hr_doc_red' ?>" type="submit"
                                    aria-label="<?= h(($removed ? 'Obnovit ' : 'Odstranit ').$document['nazev']) ?>"><?= $removed ? 'Obnovit' : '×' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>
