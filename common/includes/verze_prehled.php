<?php
/* Účel: Seskupí novinky podle dne; správci s právem 112 nabídne viditelnost a editaci jednotlivých řádků. */
declare(strict_types=1);
$typy = cb_verze_typy();
// Jedno datum nadepisuje všechny řádky daného dne v pořadí dodaném dotazem.
$dny = [];
foreach ($radky as $radek) $dny[(string)$radek['datum']][] = $radek;
?>
<?php if ($radky === []): ?><p>Zatím nejsou zadané žádné změny.</p><?php endif; ?>
<?php foreach ($dny as $datum => $zmeny): ?>
    <section class="cb_verze_den" data-verze-datum="<?= h($datum) ?>">
        <h3 class="cb_verze_datum"><time datetime="<?= h($datum) ?>"><?= h(cb_format('d', $datum)) ?></time></h3>
        <div class="cb_verze_radky">
            <?php foreach ($zmeny as $radek): ?>
                <div class="cb_verze_radek<?= $sprava ? ' cb_verze_radek_sprava' : '' ?><?= (int)$radek['zobrazit'] === 0 ? ' cb_verze_skryta' : '' ?>"<?php if ($sprava): ?> data-verze-id="<?= (int)$radek['id'] ?>" data-verze-revize="<?= h(cb_verze_revize($radek)) ?>" data-verze-zobrazit="<?= (int)$radek['zobrazit'] ?>"<?php endif; ?>>
                    <?php if ($sprava): ?>
                        <div class="cb_verze_akce">
                            <button type="button" class="cb_verze_ikona" data-verze-toggle aria-label="<?= (int)$radek['zobrazit'] === 1 ? 'Zveřejněno – skrýt novinku' : 'Skryto – zveřejnit novinku' ?>" title="<?= (int)$radek['zobrazit'] === 1 ? 'Zveřejněno – skrýt novinku' : 'Skryto – zveřejnit novinku' ?>">
                                <svg class="cb_verze_oko" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg><span class="cb_verze_krizek" aria-hidden="true">×</span>
                            </button>
                            <button type="button" class="cb_verze_ikona" data-verze-edit aria-label="Upravit novinku" title="Upravit novinku"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5 4 4M4 20l5-1L21 7a2.8 2.8 0 0 0-4-4L5 15l-1 5Z"/></svg></button>
                        </div>
                    <?php endif; ?>
                    <span class="cb_verze_typ"><?= h($typy[(int)$radek['typ']] ?? '') ?></span>
                    <strong class="cb_verze_modul"><?= h($radek['id_modul'] === null ? 'IS' : (string)($radek['modul'] ?? '')) ?></strong>
                    <span class="cb_verze_text"><?= h((string)$radek['obsah']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>
