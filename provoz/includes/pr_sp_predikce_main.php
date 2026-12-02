<?php
// Zobrazuje společnou objednávku surovin. Údaje z polí se počítají jen v prohlížeči.
declare(strict_types=1);
require_once __DIR__.'/../lib/pr_sp_zobrazeni.php';
$spReference=$spMainForecast['revenue'];
$spReady=$spMainForecast['ready'];
?>
<section class="sp-card sp-main-order" aria-labelledby="sp-main-order-title"
    <?= $spReady?'data-sp-main-order data-sp-reference="'.h((string)$spReference).'"':'' ?>>
  <h2 id="sp-main-order-title">Objednávka surovin</h2>
  <p class="sp-main-delivery"><?= h($spBranches[$spFilters['branch']]['name']) ?> · Závoz <strong><?= h(pr_sp_zobraz_datum($spEvent['delivery'])) ?></strong></p>
  <div class="sp-main-revenue">
    <div>
      <small>Tržba za stejné období před týdnem</small>
      <strong><?= $spReference===null?'—':h(cb_format('p2',$spReference)) ?></strong>
      <small><?= h(pr_sp_zobraz_datum($spMainForecast['from'],true).' – '.pr_sp_zobraz_datum($spMainForecast['to'],true)) ?></small>
    </div>
    <label>Předpokládaná tržba
      <span class="sp-main-amount"><input type="number" min="0" max="<?= h((string)min(10000000,($spReference??0)*5)) ?>" step="0.01"
          inputmode="decimal" data-sp-main-revenue value="<?= $spReference===null?'':h(number_format($spReference,2,'.','')) ?>"<?= $spReady?'':' disabled' ?>> Kč</span>
    </label>
  </div>
  <?php if (!$spReady): ?><p class="sp-alert" role="status">Návrh objednávky zatím není dostupný. Pro výpočet chybí spolehlivé podklady.</p><?php endif; ?>
  <p class="sp-note">Zadejte použitelnou zásobu.</p>
  <table aria-label="Návrh objednávky">
    <thead><tr><th scope="col">Surovina</th><th scope="col">Mám na skladě</th><th scope="col">Objednat</th></tr></thead>
    <tbody>
      <?php foreach ($spMainForecast['rows'] as $row):
        $spIsDough=$row['jednotka']==='ks';
        $spStockId='sp-main-stock-'.(int)$row['id_surovina'];
        $spLabel=$spIsDough?'Těsto '.(int)$row['hmotnost_kusu_g'].' g':$row['nazev'];
      ?>
      <tr data-sp-main-resource data-sp-pack="<?= h((string)$row['mnozstvi_v_baleni']) ?>" data-sp-unit-factor="<?= $spIsDough?'1':'1000' ?>"
          data-sp-package="<?= h($row['nazev_baleni']) ?>" data-sp-days="<?= h(json_encode($row['days']??[],JSON_THROW_ON_ERROR)) ?>">
        <th scope="row"><label for="<?= h($spStockId) ?>"><?= h($spLabel) ?></label></th>
        <td><span class="sp-main-amount"><input id="<?= h($spStockId) ?>" type="number" min="0" max="100000"
            step="<?= $spIsDough?'1':'0.001' ?>" inputmode="<?= $spIsDough?'numeric':'decimal' ?>" value="<?= $spReady?'0':'' ?>"
            aria-describedby="<?= h($spStockId.'-unit') ?>"<?= $spReady?'':' disabled' ?>><span id="<?= h($spStockId.'-unit') ?>"><?= $spIsDough?'ks':'kg' ?></span></span></td>
        <td><output for="<?= h($spStockId) ?>">—</output></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>
