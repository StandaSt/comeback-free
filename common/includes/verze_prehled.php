<?php
/* Účel: Seskupí změny podle dne a vypíše typ, modul a text bez interních údajů o zadání. */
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
                <div class="cb_verze_radek">
                    <span class="cb_verze_typ"><?= h($typy[(int)$radek['typ']] ?? '') ?></span>
                    <strong class="cb_verze_modul"><?= h($radek['id_modul'] === null ? 'IS' : (string)($radek['modul'] ?? '')) ?></strong>
                    <span class="cb_verze_text"><?= h((string)$radek['obsah']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>
