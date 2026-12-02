<?php
// Vykresluje denní historii vždy jako kompaktní tabulku, souhrny také jako karty a graf.
declare(strict_types=1);
require_once __DIR__.'/../lib/pr_sp_zobrazeni.php';
require_once __DIR__.'/../lib/format_datum_cas.php';

$spGroups = ['den'=>'Po dnech', 'tyden'=>'Po týdnech', 'mesic'=>'Po měsících', 'den_tydne'=>'Průměr podle dne v týdnu'];
$spGroup = $_GET['sp_seskupit'] ?? ($spFilters['period']==='rok' ? 'mesic' : 'den');
if (!is_string($spGroup) || !isset($spGroups[$spGroup])) { $spGroup = 'den'; }
$spRows = pr_sp_historie($spData, $spGroup);
$spTotals = ['resources'=>[], 'products'=>[], 'categories'=>[], 'trzba'=>0.0, 'objednavky'=>0, 'sleva'=>0.0, 'poplatky'=>0.0];
foreach ($spRows as $row) {
    foreach (['resources', 'products', 'categories'] as $field) {
        foreach ($row[$field] as $id=>$v) { $spTotals[$field][$id] = ($spTotals[$field][$id] ?? 0) + $v; }
    }
    foreach (['trzba','objednavky','sleva','poplatky'] as $field) { $spTotals[$field] += $row[$field]; }
}
$spFmt = static fn(float $v, array $r):string=>cb_format($r['jednotka']==='ks' && abs($v-round($v))<0.000001 ? 'i' : 'n',
    $r['jednotka']==='g' ? $v/1000 : $v).' '.($r['jednotka']==='g' ? 'kg' : 'ks');

// Report objednávky v Restii používá hranici v 8:00. Shodný klíč zvýrazní průběžná data ve všech zobrazeních.
$spWorkday = new DateTimeImmutable($spHistoryToday ?? cb_dt_workday_date(null, 8));
$spLiveDate = $spWorkday->format('Y-m-d');
$spLiveInRange = $spLiveDate >= $spFilters['from'] && $spLiveDate < $spFilters['to'];
$spLiveKey = !$spLiveInRange ? null : match ($spGroup) {
    'mesic' => $spWorkday->format('Y-m'),
    'tyden' => $spWorkday->modify('monday this week')->format('Y-m-d'),
    'den_tydne' => isset($spData['days'][$spLiveDate]) ? $spWorkday->format('N') : null,
    default => $spLiveDate,
};
$spWeekdays = ['1'=>'Pondělí', '2'=>'Úterý', '3'=>'Středa', '4'=>'Čtvrtek', '5'=>'Pátek', '6'=>'Sobota', '7'=>'Neděle'];
$spShortDays = ['1'=>'po', '2'=>'út', '3'=>'st', '4'=>'čt', '5'=>'pá', '6'=>'so', '7'=>'ne'];
$spBreakTitle = match ($spGroup) {
    'tyden' => 'Spotřeba po týdnech', 'mesic' => 'Spotřeba po měsících',
    'den_tydne' => 'Průměr podle dne v týdnu', default => 'Spotřeba po dnech',
};
$spChartDescription = match ($spGroup) {
    'tyden' => 'Každý sloupec ukazuje součet spotřeby v daném týdnu.',
    'mesic' => 'Každý sloupec ukazuje součet spotřeby v daném měsíci.',
    'den_tydne' => 'Každý sloupec ukazuje průměr na jeden den s daty, například průměr zaznamenaných pondělků.',
    default => 'Každý sloupec ukazuje spotřebu podle receptur za jeden provozní den.',
};
$spLiveLabel = match ($spGroup) {
    'den' => 'Průběžný den', 'den_tydne' => 'Průměr zahrnuje průběžný den', default => 'Průběžné období',
};

// Tabulka, karty i graf používají jeden připravený řádek, včetně stejného průměru a příznaku průběžnosti.
$spDisplayRows = [];
$spChart = [];
foreach ($spRows as $key=>$row) {
    $divisor = $spGroup==='den_tydne' ? max(1, $row['days']) : 1;
    [$label, $axis] = match ($spGroup) {
        'den_tydne' => [$spWeekdays[$key], $spShortDays[$key]],
        'mesic' => array_fill(0, 2, (new DateTimeImmutable($key.'-01'))->format('n/Y')),
        'tyden' => ['Od '.cb_format('d', $key), (new DateTimeImmutable($key))->format('j. n.')],
        default => [pr_sp_zobraz_datum($key), pr_sp_zobraz_datum($key, true)],
    };
    $live = $spLiveKey !== null && (string)$key === $spLiveKey;
    $values = $amounts = [];
    foreach ($spResources as $id=>$resource) {
        $amount = (float)($row['resources'][$id] ?? 0) / $divisor;
        $amounts[$id] = $spFmt($amount, $resource);
        $values[$id] = $resource['jednotka']==='g' ? $amount/1000 : $amount;
    }
    $spDisplayRows[$key] = ['label'=>$label, 'live'=>$live, 'days'=>$row['days'], 'amounts'=>$amounts,
        'revenue'=>cb_format('p2', $row['trzba']/$divisor)];
    $spChart[] = ['label'=>$label, 'axis'=>$axis, 'live'=>$live, 'values'=>$values];
}
$spHasLiveBar = in_array(true, array_column($spChart, 'live'), true);
$spPackages = [];
foreach ($spResources as $id=>$resource) {
    $value = (float)($spTotals['resources'][$id] ?? 0);
    $packs = (int)ceil($value/(float)$resource['mnozstvi_v_baleni']-0.0000001);
    $spPackages[$id] = ['amount'=>$spFmt($value, $resource), 'packs'=>$packs.' × '.$resource['nazev_baleni']];
}
$spChecks = [];
foreach ($spData['days'] as $date=>$day) {
    $report = $spData['reports'][$date] ?? null;
    if ($report===null || (int)$report['pocet']!==1 || abs((float)$report['trzba']-(float)$day['trzba'])>0.02 || $day['unknown']>0) {
        $spChecks[] = ['date'=>$date, 'turnover'=>$day['trzba'], 'report'=>$report['trzba']??null, 'unknown'=>$day['unknown']];
    }
}
$spFrom = new DateTimeImmutable($spFilters['from']);
$spTo = new DateTimeImmutable($spFilters['to']);
$spPeriodDays = $spFrom->diff($spTo)->days;
$spRangeDate = static fn(DateTimeImmutable $day):string=>$spPeriodDays <= 7 ? pr_sp_zobraz_datum($day) : cb_format('d', $day);

// V týdenní tabulce patří každému dni jeden řádek. Pomlčka zachová rozdíl mezi chybějícími daty a nulou.
if ($spGroup==='den' && $spFilters['period']==='tyden') {
    $spMissingAmounts = array_fill_keys(array_keys($spResources), '—');
    for ($day=$spFrom; $day<$spTo; $day=$day->modify('+1 day')) {
        $key = $day->format('Y-m-d');
        $spDisplayRows[$key] ??= ['label'=>pr_sp_zobraz_datum($day), 'live'=>$key===$spLiveDate,
            'days'=>0, 'amounts'=>$spMissingAmounts, 'revenue'=>'—'];
    }
    ksort($spDisplayRows);
}
$spDailyHeading = static fn(array $resource):string=>$resource['jednotka']==='ks' && !empty($resource['hmotnost_kusu_g'])
    ? 'Těsto '.cb_format('i', $resource['hmotnost_kusu_g']).' g'
    : $resource['nazev'];
?>
<div class="sp-history-overview">
  <dl class="sp-summary sp-history-summary">
    <div><dt>Provozní období</dt><dd><?= h($spRangeDate($spFrom).' – '.$spRangeDate($spTo->modify('-1 day'))) ?></dd></div>
    <div><dt>Data za</dt><dd><?= count($spData['days']) ?> z <?= $spPeriodDays ?> dnů</dd></div>
    <div><dt>Tržba Restia</dt><dd><?= h(cb_format('p2', $spTotals['trzba'])) ?></dd></div>
    <div><dt>Objednávky</dt><dd><?= h(cb_format('i', $spTotals['objednavky'])) ?></dd></div>
  </dl>
</div>
<?php if ($spData['days']===[]): ?><p class="sp-alert">Pro zvolené období nejsou dostupné objednávky ani potvrzené nulové dny.</p><?php endif; ?>
<form method="get" action="<?= h(cb_root_url('index.php')) ?>" class="sp-filters sp-history-filter">
  <?php foreach (['m'=>'provoz','page'=>'spotreba_surovin','sp_pob'=>$spFilters['branch'],'sp_rezim'=>'historie','sp_obdobi'=>$spFilters['period'],'sp_datum'=>$spFilters['anchor']] as $name=>$value): ?>
    <input type="hidden" name="<?= h($name) ?>" value="<?= h((string)$value) ?>">
  <?php endforeach; ?>
  <label>Členění historie<select name="sp_seskupit" data-sp-submit-group><?php foreach ($spGroups as $key=>$name): ?><option value="<?= h($key) ?>"<?= $key===$spGroup?' selected':'' ?>><?= h($name) ?></option><?php endforeach; ?></select></label>
  <noscript><button type="submit">Změnit členění</button></noscript>
</form>
<div class="sp-history">
  <section class="sp-card sp-packages">
    <h2>Spotřeba a balení za období</h2>
    <div class="sp-scroll sp-table-only">
      <table aria-label="Spotřeba a balení za období">
        <thead><tr><th>Surovina</th><th>Spotřeba</th><th>Celá balení</th></tr></thead>
        <tbody>
        <?php foreach ($spResources as $id=>$resource): ?>
          <tr><th scope="row"><?= h($resource['nazev']) ?></th><td><?= h($spPackages[$id]['amount']) ?></td><td><?= h($spPackages[$id]['packs']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <dl class="sp-cards-only sp-resource-cards">
      <?php foreach ($spResources as $id=>$resource): ?>
        <div><dt><?= h($resource['nazev']) ?></dt><dd><?= h($spPackages[$id]['amount']) ?><small><?= h($spPackages[$id]['packs']) ?></small></dd></div>
      <?php endforeach; ?>
    </dl>
    <p class="sp-note">Balení jsou přepočet spotřeby. Návrh závozu zohledňuje použitelné zásoby a termíny.</p>
  </section>
  <section class="sp-card sp-breakdown">
    <h2><?= h($spBreakTitle) ?></h2>
    <?php if ($spGroup==='den_tydne'): ?><p class="sp-note">Množství a tržba jsou průměry na jeden provozní den s daty.</p><?php endif; ?>
    <?php if ($spDisplayRows===[]): ?><p class="sp-note">Za toto období není k dispozici žádný rozpad.</p><?php else: ?>
      <div class="sp-scroll<?= $spGroup==='den'?'':' sp-table-only' ?>">
        <table aria-label="<?= h($spBreakTitle) ?>">
          <thead><tr>
            <th scope="col"><?= $spGroup==='den'?'Datum':'Období' ?></th>
            <?php if ($spGroup!=='den'): ?><th scope="col">Dnů</th><?php endif; ?>
            <?php foreach ($spResources as $resource): ?><th scope="col"><?= h($spGroup==='den'?$spDailyHeading($resource):$resource['nazev']) ?></th><?php endforeach; ?>
            <th scope="col">Tržba</th>
          </tr></thead>
          <tbody>
          <?php foreach ($spDisplayRows as $row): ?>
            <tr<?= $row['live']?' class="sp-live-row"':'' ?>><th scope="row"><?= h($row['live'] && $spGroup==='den'?'Dnešek':$row['label']) ?><?php if ($row['live'] && $spGroup!=='den'): ?><small><?= h($spLiveLabel) ?></small><?php endif; ?></th>
            <?php if ($spGroup!=='den'): ?><td><?= $row['days'] ?></td><?php endif; ?>
            <?php foreach ($row['amounts'] as $amount): ?><td><?= h($amount) ?></td><?php endforeach; ?>
            <td><?= h($row['revenue']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($spGroup!=='den'): ?><div class="sp-cards-only sp-period-cards">
        <?php foreach ($spDisplayRows as $row): ?>
          <article class="sp-period-card<?= $row['live']?' sp-live-row':'' ?>">
            <header><h3><?= h($row['label']) ?></h3><?php if ($row['live']): ?><span class="sp-status"><?= h($spLiveLabel) ?></span><?php endif; ?></header>
            <dl class="sp-period-numbers">
              <?php foreach ($row['amounts'] as $id=>$amount): ?><div><dt><?= h($spResources[$id]['nazev']) ?></dt><dd><?= h($amount) ?></dd></div><?php endforeach; ?>
              <div><dt>Tržba</dt><dd><?= h($row['revenue']) ?></dd></div>
              <div><dt>Dny s daty</dt><dd><?= $row['days'] ?></dd></div>
            </dl>
          </article>
        <?php endforeach; ?>
      </div><?php endif; ?>
    <?php endif; ?>
  </section>
  <section class="sp-card sp-graph">
    <div class="sp-graph-head">
      <div><h2>Graf spotřeby</h2><p class="sp-note" id="sp-chart-description"><?= h($spChartDescription) ?></p></div>
      <?php if ($spChart!==[]): ?>
        <div class="sp-graph-metrics" role="group" aria-label="Surovina v grafu">
          <?php foreach ($spResources as $id=>$resource):
            $spMetricLabel = $resource['jednotka']==='g' ? 'sýr' : cb_format('i', $resource['hmotnost_kusu_g']).'g'; ?>
            <button type="button" data-sp-metric="<?= (int)$id ?>" data-unit="<?= $resource['jednotka']==='g'?'kg':'ks' ?>"
              aria-pressed="<?= $id===array_key_first($spResources)?'true':'false' ?>"><?= h($spMetricLabel) ?></button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php if ($spChart===[]): ?>
      <p class="sp-note">Pro graf zatím nejsou žádná data.</p>
    <?php else: ?>
      <svg class="sp-chart" data-sp-chart role="img" aria-label="Sloupcový graf množství vybrané suroviny" aria-describedby="sp-chart-description"></svg>
      <script type="application/json" data-sp-chart-data><?= json_encode($spChart, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
      <?php if ($spHasLiveBar): ?><p class="sp-chart-legend"><span class="sp-status"><?= h($spLiveLabel) ?></span> Světlejší sloupec se ještě může změnit.</p><?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<div class="sp-details" aria-label="Podrobnosti historie">
<details class="sp-card sp-product-details"><summary>Výrobky a kontrola sýra podle receptur</summary><div class="sp-scroll"><table><thead><tr><th>Výrobek včetně menu</th><th>Počet pizz / porcí / kusů</th></tr></thead><tbody>
<?php foreach ($spProducts as $id=>$product): ?><tr><th><?= h($product['nazev']) ?></th><td><?= h(pr_sp_zobraz_pocet($spTotals['products'][$id]??0)) ?></td></tr><?php endforeach; ?></tbody></table></div>
<p class="sp-note">Sýr se počítá ze stejných výrobků jako těsta. Porovnání se skutečným úbytkem sýra vyžaduje skladová data, která tento přehled nezapisuje ani neeviduje.</p></details>
<details class="sp-card sp-revenue-details"><summary>Složení tržby, slevy a poplatky</summary><div class="sp-scroll"><table><thead><tr><th>Kategorie</th><th>Kč</th><th>Podíl konečné tržby</th></tr></thead><tbody>
<?php foreach ($spTotals['categories'] as $cat=>$amount): ?><tr><th><?= h(pr_sp_kategorie_nazev($cat)) ?></th><td><?= h(cb_format('p2',$amount)) ?></td><td><?= $spTotals['trzba']>0?h(cb_format('n',100*$amount/$spTotals['trzba'])).' %':'—' ?></td></tr><?php endforeach; ?>
<?php foreach (['Další poplatky objednávky'=>$spTotals['poplatky'],'Slevy objednávek'=>-$spTotals['sleva']] as $name=>$amount): ?><tr><th><?= h($name) ?></th><td><?= h(cb_format('p2',$amount)) ?></td><td><?= $spTotals['trzba']>0?h(cb_format('n',100*$amount/$spTotals['trzba'])).' %':'—' ?></td></tr><?php endforeach; ?></tbody></table></div><p class="sp-note">Podíly před slevou mohou v součtu přesáhnout 100 %. Menu má vlastní cenu, jeho nulové komponenty se ale započítávají do spotřeby.</p></details>
<details class="sp-card sp-data-checks"<?= $spChecks!==[] || $spData['unknown']!==[]?' open':'' ?>><summary>Kontrola podkladů · <?= count($spChecks) ?> dnů k ověření · <?= count($spData['unknown']) ?> nezařazených kódů</summary>
<?php if ($spChecks===[] && $spData['unknown']===[]): ?><p>Součty položek, komponenty menu a uložené reporty souhlasí u dostupných dnů.</p><?php endif; ?>
<?php if ($spChecks!==[]): ?><div class="sp-scroll"><table><thead><tr><th>Den</th><th>Objednávky Kč</th><th>Report Kč</th><th>Kontrola položek/menu</th></tr></thead><tbody><?php foreach ($spChecks as $row): ?><tr><th><?= h(pr_sp_zobraz_datum($row['date'])) ?></th><td><?= h(cb_format('p2',$row['turnover'])) ?></td><td><?= $row['report']===null?'Chybí':h(cb_format('p2',$row['report'])) ?></td><td><?= $row['unknown']>0?'Vyžaduje ověření':'Souhlasí' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php foreach (array_slice($spData['unknown'],0,40) as $row): ?><p><?= h($row['code'].' · '.$row['name']) ?> — <?= h(cb_format('n',$row['qty'])) ?> položek</p><?php endforeach; ?>
<p class="sp-note">Den bez objednávek i bez nulového reportu je neznámý, nikoli automaticky zavřený. Nezařazené položky mohou podhodnotit spotřebu.</p></details>
</div>
