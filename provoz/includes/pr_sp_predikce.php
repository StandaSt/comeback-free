<?php
// Zobrazuje formulář scénáře, zásoby a návrh závozu včetně českých termínů a vysvětlení nedostupnosti.
declare(strict_types=1);
require_once __DIR__.'/../lib/pr_sp_zobrazeni.php';
$spStockRows=$_GET['sp_zasoby']??[];
if (!is_array($spStockRows) || $spStockRows===[]) {
    $spStockRows=[]; foreach ($spResources as $id=>$r) { $spStockRows[]=['resource'=>$id,'qty'=>0,'date'=>$spToday,'expiry'=>'']; }
}
$spQuantity=static fn(float $amount,array $r):string=>cb_format($r['jednotka']==='ks' && abs($amount-round($amount))<0.000001?'i':'n',$r['jednotka']==='g'?$amount/1000:$amount).' '.($r['jednotka']==='g'?'kg':'ks');
?>
<div class="sp-summary sp-forecast-summary"><div><small>Objednávka</small><strong><?= h(pr_sp_zobraz_datum($spOrder)) ?></strong></div><div><small>Závoz</small><strong><?= h(pr_sp_zobraz_datum($spEvent['delivery'])) ?></strong></div><div><small>Následující závoz</small><strong><?= h(pr_sp_zobraz_datum($spEvent['next_delivery'])) ?></strong></div><div><small>Plán od dneška do</small><strong><?= h(pr_sp_zobraz_datum((new DateTimeImmutable($spEvent['until']))->modify('-1 day'))) ?></strong></div></div>
<div class="sp-prediction">
<div class="sp-proposal">
<?php if (!$spForecast['ready']): ?>
<p class="sp-alert" role="alert" data-sp-unavailable><strong>Návrh objednávky zatím není dostupný.</strong> Chybějící podklady jsou uvedené níže.</p>
<?php endif; ?>
<?php foreach ($spForecast['warnings'] as $warning): ?><p class="sp-alert"><?= h($warning) ?></p><?php endforeach; ?>
<?php if ($spForecast['ready']): ?>
<?php
$spProposalLabels = [
    'need'=>'Potřeba včetně rezervy', 'stock_used'=>'Ze zadané zásoby', 'order'=>'Doplnit závozem',
    'packs'=>'Celá balení', 'excess'=>'Navíc balením', 'uncovered'=>'Nepokrytý deficit',
];
// Tabulka i karty zobrazují stejné hodnoty návrhu a stejný interval použitelnosti.
$spProposalRows = [];
foreach ($spPlan['resources'] as $id=>$row) {
    $resource = $spResources[$id];
    $dates = 'Nové použitelné od '.pr_sp_zobraz_datum($row['ready'])
        .($row['expiry'] ? ' do '.pr_sp_zobraz_datum($row['expiry']) : '');
    $values = [];
    foreach ($spProposalLabels as $key=>$label) {
        $values[$key] = $key==='packs'
            ? $row['packs'].' × '.$resource['nazev_baleni']
            : $spQuantity($row[$key], $resource);
    }
    $spProposalRows[] = ['name'=>$resource['nazev'], 'dates'=>$dates, 'values'=>$values, 'gap'=>$row['uncovered']>0];
}
$spProposalTitle = $spForecast['warnings']===[] ? 'Návrh pro vybraný závoz' : 'Orientační návrh závozu';
?>
<section class="sp-card">
  <h2><?= h($spProposalTitle) ?></h2>
  <?php if (empty($spLots)): ?><p class="sp-note">Návrh počítá s nulovou zásobou. <a href="#sp-zasoby">Zadat skutečné zásoby</a></p><?php endif; ?>
  <div class="sp-scroll sp-table-only">
    <table aria-label="<?= h($spProposalTitle) ?>">
      <thead><tr><th>Surovina</th><?php foreach ($spProposalLabels as $label): ?><th><?= h($label) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($spProposalRows as $row): ?>
        <tr><th scope="row"><?= h($row['name']) ?><small><?= h($row['dates']) ?></small></th>
          <?php foreach ($row['values'] as $key=>$value): ?>
            <td<?= $key==='uncovered' && $row['gap']?' class="sp-danger"':'' ?>>
              <?php if ($key==='packs'): ?><strong><?= h($value) ?></strong><?php else: ?><?= h($value) ?><?php endif; ?>
            </td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="sp-cards-only sp-period-cards">
    <?php foreach ($spProposalRows as $row): ?>
      <article class="sp-period-card">
        <header><h3><?= h($row['name']) ?></h3><span><?= h($row['values']['packs']) ?></span></header>
        <p class="sp-note"><?= h($row['dates']) ?></p>
        <dl class="sp-period-numbers">
          <?php foreach ($row['values'] as $key=>$value): if ($key==='packs') { continue; } ?>
            <div><dt><?= h($spProposalLabels[$key]) ?></dt><dd<?= $key==='uncovered' && $row['gap']?' class="sp-danger"':'' ?>><?= h($value) ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<p class="sp-note">Nepokrytý deficit vzniká před použitelností nové dodávky nebo po jejím konci použitelnosti. Vyšší objednávka stejného závozu jej nevyřeší. Zaokrouhlení balení je součástí tohoto návrhu; pro další objednávku zadej skutečný zbývající stav.</p>
<?php endif; ?>
</div>
<form method="get" action="<?= h(cb_root_url('index.php')) ?>" class="sp-card" id="sp-zasoby" data-sp-plan>
<h2>Zásoby a nastavení návrhu</h2>
<?php foreach (['m'=>'provoz','page'=>'spotreba_surovin','sp_pob'=>$spFilters['branch'],'sp_rezim'=>'predikce','sp_obdobi'=>$spFilters['period'],'sp_datum'=>$spFilters['anchor']] as $name=>$value): ?><input type="hidden" name="<?= h($name) ?>" value="<?= h((string)$value) ?>"><?php endforeach; ?>
<?php if (!empty($spSelectedGroup)): ?><input type="hidden" name="sp_seskupit" value="<?= h($spSelectedGroup) ?>"><?php endif; ?>
<div class="sp-filters">
<label>Den objednání<input type="date" name="sp_objednat" value="<?= h($spOrder) ?>" min="<?= h($spToday) ?>" required></label>
<label>Rezerva %<input type="number" name="sp_rezerva" min="0" max="50" step="1" value="<?= h((string)$spReserve) ?>" required></label>
<label>Bedna sýra kg<input type="number" name="sp_bedna" min="0.1" max="100" step="0.01" value="<?= h((string)$spBox) ?>" required></label>
<label>Očekávaná tržba Kč<input type="number" name="sp_trzba" min="0" step="0.01" placeholder="Podle historie" value="<?= $spTarget===null?'':h((string)$spTarget) ?>"></label>
</div>
<p class="sp-note">Tržba je za celé uvedené plánované období, od dneška do konce plánu. Historický odhad: <?= $spForecast['ready']?h(cb_format('p2',$spForecast['base_revenue'])):'zatím není dostupný' ?>. Scénář tržby zachovává historickou skladbu a ceny; změny slev ani zdražení neumí sám rozpoznat.</p>
<label class="sp-check"><input type="checkbox" name="sp_mlade" value="1"<?= $spYoung?' checked':'' ?>>Povolit použití těsta již D+1. Standardně se plánuje zralé od D+2.</label>
<h3>Aktuální zásoby a již potvrzené dodávky</h3>
<p class="sp-note">Těsto zadávej v kusech, sýr v kg. U těsta rozliš datum závozu; u sýra zadej i poslední použitelný den. Nulová zásoba se nepoužije. Potvrzenou dodávku neuváděj znovu jako návrh, který právě počítáš.</p>
<div class="sp-scroll"><table><thead><tr><th>Surovina</th><th>Množství</th><th>Datum závozu</th><th>Poslední použitelný den</th><th></th></tr></thead><tbody data-sp-lots>
<?php foreach ($spStockRows as $i=>$lot): ?><tr data-sp-lot><td><select name="sp_zasoby[<?= (int)$i ?>][resource]"><?php foreach ($spResources as $id=>$r): ?><option value="<?= $id ?>"<?= (int)($lot['resource']??0)===$id?' selected':'' ?>><?= h($r['nazev'].' ('.($r['jednotka']==='g'?'kg':'ks').')') ?></option><?php endforeach; ?></select></td><td><input aria-label="Množství zásoby" type="number" min="0" max="100000" step="0.001" name="sp_zasoby[<?= (int)$i ?>][qty]" value="<?= h((string)($lot['qty']??0)) ?>"></td><td><input aria-label="Datum závozu zásoby" type="date" name="sp_zasoby[<?= (int)$i ?>][date]" value="<?= h((string)($lot['date']??'')) ?>"></td><td><input aria-label="Poslední použitelný den zásoby" type="date" name="sp_zasoby[<?= (int)$i ?>][expiry]" value="<?= h((string)($lot['expiry']??'')) ?>"></td><td><button type="button" data-sp-remove aria-label="Odebrat šarži">×</button></td></tr><?php endforeach; ?>
</tbody></table></div><button type="button" data-sp-add>Přidat šarži</button> <button type="submit">Přepočítat návrh</button>
<p class="sp-note">Zadané zásoby ani odhad se neukládají do databáze. Rezerva <?= h((string)$spReserve) ?> % je nastavení scénáře, nikoli automaticky ověřená optimální zásoba.</p>
</form>
<?php if ($spForecast['ready']): ?>
<div class="sp-details">
<details class="sp-card sp-stock-details"><summary>Modelový zůstatek zadaných zásob na konci plánu</summary><div class="sp-scroll"><table><thead><tr><th>Surovina</th><th>Zadaná zásoba, která zůstane</th><th>Z toho již po použitelnosti</th></tr></thead><tbody>
<?php foreach ($spPlan['resources'] as $id=>$row): ?><tr><th><?= h($spResources[$id]['nazev']) ?></th><td><?= h($spQuantity($row['remaining_stock'],$spResources[$id])) ?></td><td class="<?= $row['expiring_stock']>0?'sp-danger':'' ?>"><?= h($spQuantity($row['expiring_stock'],$spResources[$id])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><p class="sp-note">Tady jsou pouze zůstatky zadaných šarží. Přebytek nové objednávky způsobený celým balením je zvlášť ve sloupci „Navíc balením“.</p></details>
<details class="sp-card sp-daily-details"><summary>Rozpad návrhu po dnech</summary><div class="sp-scroll"><table><thead><tr><th>Den</th><th>Vzorků</th><?php foreach ($spResources as $r): ?><th><?= h($r['nazev']) ?> · potřeba / deficit</th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($spPlan['daily'] as $date=>$rows): ?><tr><th><?= h(pr_sp_zobraz_datum($date)) ?></th><td><?= $spForecast['days'][$date]['samples'] ?></td><?php foreach ($spResources as $id=>$r): $row=$rows[$id]; ?><td><?= h($spQuantity($row['need'],$r).' / '.$spQuantity($row['gap'],$r)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
</div>
<?php endif; ?>
</div>
