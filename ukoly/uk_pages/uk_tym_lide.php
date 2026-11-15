<?php
/* Co-Tym: pozvani a prava externistu vlastni firmy bez vypisu lidi z ostatnich fransiz. */
declare(strict_types=1);
uk_tym_vyzaduj_pravo($actor,'zve_lidi');
$externs=uk_sql($db,'SELECT * FROM uk_externista WHERE firma_id=? ORDER BY jmeno LIMIT 200',[$actor['firma_id']])->get_result()->fetch_all(MYSQLI_ASSOC);
$labels=['zaklada_projekty'=>'Zakládá projekty','zaklada_ukoly'=>'Zakládá úkoly','predava_ukoly'=>'Předává úkoly','resi_projekty'=>'Řeší projekty','resi_ukoly'=>'Řeší úkoly','zve_lidi'=>'Zve lidi'];
?>
<h2>Lidé ve vaší firmě</h2><details class="uk-tym-panel" open><summary>Pozvat externistu</summary><?php uk_tym_form('pozvat'); ?><div class="uk-tym-fields"><label>E-mail<input type="email" name="email" required maxlength="150"></label><button>Poslat pozvánku</button></div><small>Po registraci bude moci řešit úkoly. Dokud mu práci nepřidělíte, bude mít prázdnou nástěnku.</small></form></details>
<?php foreach($externs as $person): ?><details class="uk-tym-panel"><summary><?= h($person['jmeno']) ?> · <?= h($person['email']) ?></summary><?php uk_tym_form('prava'); ?><input type="hidden" name="externista" value="<?= (int)$person['id'] ?>"><div class="uk-tym-checks"><?php foreach($labels as $key=>$label): ?><label><input type="checkbox" name="<?= h($key) ?>" value="1"<?= $person[$key]?' checked':'' ?><?= empty($actor['prava'][$key])?' disabled':'' ?>><?= h($label) ?></label><?php endforeach; ?><label><input type="checkbox" name="aktivni" value="1"<?= $person['aktivni']?' checked':'' ?>>Aktivní účet</label></div><button>Uložit práva</button></form></details><?php endforeach; ?>
