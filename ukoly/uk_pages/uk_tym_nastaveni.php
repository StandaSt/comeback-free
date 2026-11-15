<?php
/* Co-Tym: kompaktní sprava intervalu stagnace a terminovych upozorneni. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';
if(!uk_tym_spravce($db,$actor))throw new DomainException('Nemáte právo správy.');
$settings=uk_sql($db,'SELECT stagnace_hodin,predstih_hodin,opakovani_hodin FROM uk_nastaveni WHERE id=1')->get_result()->fetch_assoc();
?>
<h2>Upozornění Co-Týmu</h2><?php uk_tym_form('nastaveni'); ?><div class="uk-tym-fields"><?php foreach(['stagnace_hodin'=>'Bez zápisu o práci (hodin)','predstih_hodin'=>'Před termínem (hodin)','opakovani_hodin'=>'Opakování po termínu a při stagnaci (hodin)'] as $key=>$label): ?><label><?= h($label) ?><input type="number" min="1" max="8760" name="<?= h($key) ?>" value="<?= (int)$settings[$key] ?>" required></label><?php endforeach; ?></div><button>Uložit nastavení</button></form>
