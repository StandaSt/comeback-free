<?php
declare(strict_types=1);
/* Účel: Nabídne založení zprávy nebo úkolu se zvolenou přílohou bez automatického odesílání. */
$reference = ['hr_dokument'=>(int)$document['id_dokument'],'hr_verze'=>(int)$document['verze']];
$destinations = [];
if (cb_pravo_ma(800)) $destinations['E-mail'] = cb_root_url('index.php?'.http_build_query(['m'=>'email'] + $reference));
if (cb_pravo_ma(700)) $destinations['Co-Link'] = cb_root_url('co_link/?'.http_build_query($reference));
if (cb_pravo_ma(500) && (cb_pravo_ma(501) || (isset($_SESSION['prava_stav'][510]) && cb_pravo_ma(510)))) {
    $destinations['Připojit k novému úkolu'] = cb_root_url('index.php?'.http_build_query(['m'=>'ukoly','page'=>'nove'] + $reference));
}
?>
<?php if ($destinations): ?>
    <details class="hr_doc_send"><summary>Odeslat / připojit</summary>
        <?php foreach ($destinations as $label=>$target): ?>
            <a class="hr_table_link" href="<?= h($target) ?>" target="_blank" rel="noopener"><?= h($label) ?></a>
        <?php endforeach; ?>
    </details>
<?php endif; ?>
