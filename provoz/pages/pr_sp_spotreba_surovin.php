<?php
// Společná výchozí predikce objednávky a historie. Výběr pobočky a editor receptur vyžadují právo 224.
// Chyba kalendare vede opravnenou osobu primo do editoru se zachovanim vybrane pobocky.
// Filtry zustavaji dostupne i pri chybe podkladu, aby slo prepnout na jinou povolenou pobocku.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../lib/pr_sp_pristup.php';
require_once __DIR__.'/../db/pr_sp_pristup.php';
require_once __DIR__.'/../lib/pr_sp_filtry.php';
require_once __DIR__.'/../db/pr_sp_konfigurace.php';
require_once __DIR__.'/../db/pr_sp_objednavky.php';
require_once __DIR__.'/../lib/pr_sp_spotreba.php';
require_once __DIR__.'/../lib/pr_sp_historie.php';
require_once __DIR__.'/../lib/pr_sp_predikce_main.php';
require_once __DIR__.'/../lib/pr_sp_receptury.php';
if (!empty($_SESSION['login_ok']) && !cb_session_validate_after_login()) { cb_session_forget_auth(); }
if (empty($_SESSION['login_ok']) || !pr_sp_ma_pravo()) { http_response_code(403); echo '<p>Přístup odepřen.</p>'; return; }
$spCalendarError = false;
try {
    $spDb=db();
    $spAccess=pr_sp_pristup_pro_stranku($spDb,(int)($_SESSION['cb_user']['id_user']??0));
    $spBranches=$spAccess['branches'];
    if ($spBranches===[]) { echo '<p>Nemáte přiřazenou dostupnou pobočku.</p>'; return; }
    $spCanChooseBranch=$spAccess['can_choose_branch'];
    // Bez přepínače použijeme dosavadní výchozí MAIN z pořadí poboček a ověříme ji i při přímé URL.
    if (!$spCanChooseBranch) { $spBranches=array_slice($spBranches,0,1,true); }
    $spBranchPicker=$spCanChooseBranch && count($spBranches)>1;
    $spFilters=pr_sp_filtry($_GET,$spBranches);
    $spHistoryView=$spFilters['mode']==='historie';
    $spConfig=pr_sp_konfigurace($spDb,$spFilters['branch']);
    $spError=null;
    if ($spConfig!==null) {
        $spResources=pr_sp_index($spConfig['suroviny'],'id_surovina');
        $spProducts=pr_sp_index($spConfig['vyrobky'],'id_vyrobek');
        if ($spResources===[] || $spProducts===[] || $spConfig['receptury']===[]) { throw new RuntimeException('Konfigurace není naplněná. Spusťte také datovou část připraveného SQL.'); }
        if ($spHistoryView) {
            $spData=pr_sp_spotreba(pr_sp_objednavky($spDb,$spFilters['branch'],$spFilters['from'],$spFilters['to']),$spConfig);
        } else {
            $spToday=date('Y-m-d');
            // Jednoduchá obrazovka vždy řeší nejbližší objednací den pobočky.
            $spCalendarError=true;
            $spOrder=pr_sp_dalsi_objednavka($spConfig,$spToday);
            $spEvent=pr_sp_termin($spConfig,$spOrder);
            $spCalendarError=false;
            $spData=pr_sp_spotreba(pr_sp_objednavky($spDb,$spFilters['branch'],(new DateTimeImmutable($spToday))->modify('-56 days')->format('Y-m-d'),$spToday),$spConfig);
            $spMainForecast=pr_sp_predikce_main($spData,$spConfig,$spResources,$spToday,$spEvent);
        }
    }
} catch (InvalidArgumentException $e) { $spError=$e->getMessage(); }
catch (Throwable $e) {
    if ($e instanceof mysqli_sql_exception) { error_log('Spotřeba surovin: selhalo čtení konfigurace nebo objednávek.'); }
    $spError=$e instanceof mysqli_sql_exception?'Podklady se nepodařilo načíst. Ostatní části IS můžete používat dál.':$e->getMessage();
}
$spAsset=static fn(string $path): string=>cb_module_asset_url($path,'provoz').'?v='.filemtime(__DIR__.'/../'.$path);
$spPageUrl=cb_root_url('index.php');
$spSelectedGroup=$_GET['sp_seskupit']??null;
if (!in_array($spSelectedGroup,['den','tyden','mesic','den_tydne'],true)) { $spSelectedGroup=null; }
?>
<link rel="stylesheet" href="<?= h($spAsset('style/pr_sp_spotreba.css')) ?>">
<section class="pr-sp" data-pr-sp data-sp-layout="1" data-sp-mode="<?= h($spFilters['mode']??'') ?>">
<?php if (isset($spFilters)):
  // Přechod mezi režimy zachová pobočku a volby historie. Scénář se vždy otevře pro nejbližší objednávku.
  $spViewParams=['m'=>'provoz','page'=>'spotreba_surovin','sp_pob'=>$spFilters['branch'],
      'sp_obdobi'=>$spFilters['period'],'sp_datum'=>$spFilters['anchor'],'sp_seskupit'=>$spSelectedGroup];
?>
  <div class="sp-toolbar">
    <nav class="sp-view-nav" aria-label="Spotřeba surovin">
      <?php foreach (['predikce'=>'Predikce objednávky','historie'=>'Historie'] as $mode=>$text): ?>
        <a href="<?= h($spPageUrl.'?'.http_build_query($spViewParams+['sp_rezim'=>$mode])) ?>"<?= $spFilters['mode']===$mode?' aria-current="page"':'' ?>><?= h($text) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php if (empty($spError) && $spConfig!==null && $spHistoryView): ?>
      <button type="button" class="sp-layout-toggle" data-sp-layout-toggle hidden>
        Volba zobrazení <span data-sp-layout-label aria-live="polite">1/3 · Tabulka</span>
      </button>
    <?php endif; ?>
  </div>
<?php endif; ?>
  <?php if (isset($spFilters) && ($spHistoryView || $spBranchPicker)): ?>
  <form method="get" action="<?= h($spPageUrl) ?>" class="sp-filters sp-page-filter">
    <input type="hidden" name="m" value="provoz"><input type="hidden" name="page" value="spotreba_surovin">
    <input type="hidden" name="sp_rezim" value="<?= h($spFilters['mode']) ?>">
    <?php if ($spSelectedGroup!==null): ?><input type="hidden" name="sp_seskupit" value="<?= h($spSelectedGroup) ?>"><?php endif; ?>
    <?php if ($spBranchPicker): ?>
      <label>Pobočka<select name="sp_pob" aria-label="Pobočka"<?= $spHistoryView?'':' data-sp-submit-branch' ?>>
        <?php foreach ($spBranches as $id=>$branch): ?><option value="<?= (int)$id ?>"<?= $id===$spFilters['branch']?' selected':'' ?>><?= h($branch['name']) ?></option><?php endforeach; ?>
      </select></label>
    <?php else: ?>
      <input type="hidden" name="sp_pob" value="<?= $spFilters['branch'] ?>"><strong><?= h($spBranches[$spFilters['branch']]['name']) ?></strong>
    <?php endif; ?>
    <?php if ($spHistoryView): ?>
    <label>Období<select name="sp_obdobi"><?php foreach (['tyden'=>'Týden','mesic'=>'Měsíc','rok'=>'Rok'] as $key=>$name): ?><option value="<?= h($key) ?>"<?= $spFilters['period']===$key?' selected':'' ?>><?= h($name) ?></option><?php endforeach; ?></select></label>
    <label>Datum v období<input type="date" name="sp_datum" value="<?= h($spFilters['anchor']) ?>" required></label>
    <button type="submit">Zobrazit</button>
    <?php else: ?>
      <input type="hidden" name="sp_obdobi" value="<?= h($spFilters['period']) ?>">
      <input type="hidden" name="sp_datum" value="<?= h($spFilters['anchor']) ?>">
      <noscript><button type="submit">Zobrazit</button></noscript>
    <?php endif; ?>
  </form>
  <?php endif; ?>
<?php if (!empty($spError)): ?>
  <p class="sp-alert" role="alert"><?= h($spError) ?></p>
  <?php if ($spCalendarError && isset($spFilters) && pr_sp_muze_editovat()): ?>
    <nav class="sp-view-nav"><a href="<?= h(cb_root_url('index.php').'?m=provoz&page=pr_sp_zavozy&sp_pob='.$spFilters['branch']) ?>">Nastavit závozový kalendář</a></nav>
  <?php endif; ?>
  <a href="<?= h(cb_root_url('index.php').'?m=provoz&page=spotreba_surovin') ?>">Obnovit výběr</a>
<?php else: ?>
  <?php if ($spConfig===null): ?>
    <p class="sp-alert">Spotřeba surovin čeká na ruční spuštění SQL <strong>pr_sp_spotreba_surovin_20261201.sql</strong>. Tabulky se automaticky nezakládají.</p>
  <?php else: ?>
    <?php if ($spHistoryView): ?>
      <p class="sp-note sp-method">Spotřeba podle receptur z objednávek včetně menu a připravených storen. Nezahrnuje odpad ani sýr navíc bez zadané gramáže. Výchozí normy platí i pro starší objednávky.</p>
      <?php require __DIR__.'/../includes/pr_sp_historie.php'; ?>
      <?php if ($spCanChooseBranch) { require __DIR__.'/../includes/pr_sp_receptury.php'; } ?>
    <?php else: ?>
      <?php require __DIR__.'/../includes/pr_sp_predikce_main.php'; ?>
    <?php endif; ?>
    <?php if (pr_sp_muze_editovat()): ?>
      <nav class="sp-view-nav"><a href="<?= h(cb_root_url('index.php').'?m=provoz&page=pr_sp_zavozy&sp_pob='.$spFilters['branch']) ?>">Nastavit závozový kalendář</a></nav>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
</section>
