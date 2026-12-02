<?php
// Editor a přehled platnosti pobočkových receptur. Uložení má vlastní autorizovaný endpoint.
declare(strict_types=1);
require_once __DIR__.'/../lib/pr_sp_zobrazeni.php';
?>
    <?php if (pr_sp_muze_editovat()):
      $_SESSION['pr_sp_token']??=bin2hex(random_bytes(24)); $spTomorrow=date('Y-m-d',strtotime('+1 day'));
    ?>
    <div class="sp-recipes">
    <details class="sp-card sp-recipe-details"><summary>Úprava receptur (velikosti těst a množství sýra)</summary>
      <p>Změna platí pouze pro vybranou pobočku od budoucího dne. Minulé spotřeby zachovají původní recepturu.</p>
      <form class="sp-recipe sp-filters" data-sp-recipe action="<?= h(cb_module_asset_url('api/pr_sp_receptury.php','provoz')) ?>" method="post">
        <input type="hidden" name="branch" value="<?= $spFilters['branch'] ?>"><input type="hidden" name="token" value="<?= h($_SESSION['pr_sp_token']) ?>"><input type="hidden" name="version" value="<?= h(pr_sp_otisk($spConfig['receptury'])) ?>">
        <label>Výrobek<select name="product"><?php foreach ($spProducts as $id=>$row): ?><option value="<?= $id ?>"><?= h($row['nazev']) ?></option><?php endforeach; ?></select></label>
        <label>Od<input type="date" name="effective" min="<?= h($spTomorrow) ?>" value="<?= h($spTomorrow) ?>" required></label>
        <label>Jedno těsto<select name="dough"><?php foreach ($spResources as $id=>$row): if ($row['jednotka']!=='ks') continue; ?><option value="<?= $id ?>"><?= h($row['nazev']) ?></option><?php endforeach; ?></select></label>
        <label>Sýr g<input type="number" name="cheese" min="0" max="1000" step="0.001" required></label>
        <button type="submit">Uložit novou recepturu</button><output role="status" data-sp-recipe-status></output>
      </form>
      <script type="application/json" data-sp-recipes><?= json_encode(['recipes'=>$spConfig['receptury'],'resources'=>$spResources],JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
      <div class="sp-scroll sp-recipe-table">
        <table>
          <caption>Aktuální a naplánované receptury</caption>
          <thead><tr><th scope="col">Výrobek</th><th scope="col">Těsto</th><th scope="col">Sýr</th><th scope="col">Od</th><th scope="col">Do</th></tr></thead>
          <tbody>
          <?php foreach (pr_sp_zobraz_receptury($spConfig['receptury'], $spResources, date('Y-m-d')) as $row): ?>
            <tr>
              <th scope="row"><?= h($spProducts[$row['product']]['nazev']) ?></th>
              <td><?= h($row['dough'] !== '' ? $row['dough'] : '—') ?></td>
              <td><?= h($row['cheese'] !== '' ? $row['cheese'] : '—') ?></td>
              <td><?= h(pr_sp_zobraz_datum($row['from'])) ?></td>
              <td><?= h($row['to'] === null ? 'platný' : pr_sp_zobraz_datum($row['to'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </details>
    </div>
    <?php endif; ?>
