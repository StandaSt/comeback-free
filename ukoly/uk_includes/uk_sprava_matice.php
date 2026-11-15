<?php
/* Matice pracovnich skupin HR a schopnosti; zachovava ulozene vazby i identitu autosave poli. */
declare(strict_types=1);
$matrixTitle=$matrixType==='role'?'Pracovní skupiny HR a levely':'Schopnosti a levely';
?>
<section class="uk-config-matrix"><h3><?= h($matrixTitle) ?></h3><div class="uk-config-table-wrap"><table class="uk-relations uk-level-matrix"><caption class="uk-visually-hidden"><?= h($matrixTitle) ?></caption>
<thead><tr><th scope="col"><?= $matrixType==='role'?'Pracovní skupina HR':'Schopnost' ?></th><?php foreach($levels as $l): ?><th scope="col" data-uk-level-column="<?= (int)$l['id'] ?>" class="<?= (int)$l['id']===(int)$levels[0]['id']?'is-mobile-level':'' ?>"><span data-uk-level-name="<?= (int)$l['id'] ?>"><?= h($l['nazev']) ?></span></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach($matrixRows as $row):$rowId=$matrixType==='role'?$row['id_role']:$row['akce'];$rowLabel=$matrixType==='role'?$row['role']:$row['label']; ?>
<tr><th scope="row"><?= h($rowLabel) ?></th><?php foreach($levels as $l):$key=$l['id'].':'.$rowId;$checked=$matrixType==='role'?isset($roleSet[$key]):isset($abilitySet[$key]); ?>
<td data-uk-level-column="<?= (int)$l['id'] ?>" class="<?= (int)$l['id']===(int)$levels[0]['id']?'is-mobile-level':'' ?>"><label class="uk-matrix-check"><input type="checkbox" name="<?= h($matrixType==='role'?'role['.$l['id'].'][]':'schopnost['.$key.']') ?>" value="<?= $matrixType==='role'?(int)$rowId:1 ?>" aria-label="<?= h($rowLabel.' → '.$l['nazev']) ?>"<?= $checked?' checked':'' ?>></label></td>
<?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></section>
