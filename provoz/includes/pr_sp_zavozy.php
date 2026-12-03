<?php
declare(strict_types=1);
/* Formular a uplna historie zavozoveho kalendare; vykresleni nema zadne DB operace.
 * Existujici hodnoty pro novou verzi prebira klient z explicitne vlozenych dat. */
$spCalendarDays = pr_sp_zavozy_dny();
?>
<nav class="sp-view-nav"><a href="<?= h($spCalendarBack) ?>">Zpět na spotřebu surovin</a></nav>
<form class="sp-filters" action="<?= h(cb_root_url('index.php')) ?>" method="get">
  <input type="hidden" name="m" value="provoz"><input type="hidden" name="page" value="pr_sp_zavozy">
  <label>Pobočka<select name="sp_pob" data-sp-submit-branch>
    <?php foreach ($spCalendarBranches as $id => $branch): ?><option value="<?= (int)$id ?>"<?= $id === $spCalendarBranch ? ' selected' : '' ?>><?= h($branch['name']) ?></option><?php endforeach; ?>
  </select></label><noscript><button type="submit">Zobrazit</button></noscript>
</form>
<div class="sp-card">
  <h2>Závozový kalendář · <?= h($spCalendarBranches[$spCalendarBranch]['name']) ?></h2>
  <p class="sp-note">Pravidla určují den objednání a navazující závoz. První pravidlo může platit ode dneška. Změny existujících pravidel platí nejdříve od zítřka a zachovají původní historii i naplánované další verze.</p>
  <form class="sp-calendar-form" data-sp-calendar action="<?= h($spCalendarAction) ?>" method="post" data-today="<?= h($spCalendarToday) ?>" data-tomorrow="<?= h($spCalendarTomorrow) ?>">
    <input type="hidden" name="branch" value="<?= (int)$spCalendarBranch ?>">
    <input type="hidden" name="token" value="<?= h($_SESSION['pr_sp_zavozy_token']) ?>">
    <input type="hidden" name="version" value="<?= h(pr_sp_zavozy_otisk($spCalendarRows)) ?>">
    <div class="sp-filters">
      <label>Den objednání<select name="day"><?php foreach ($spCalendarDays as $id => $day): ?><option value="<?= $id ?>"><?= h($day) ?></option><?php endforeach; ?></select></label>
      <label>Akce<select name="action"><option value="nastavit">Nastavit pravidlo</option><option value="ukoncit">Ukončit objednávání v tento den</option></select></label>
      <label>Platí od<input type="date" name="effective" min="<?= h($spCalendarToday) ?>" max="<?= h((new DateTimeImmutable($spCalendarToday))->modify('+1 year')->format('Y-m-d')) ?>" value="<?= h($spCalendarToday) ?>" required></label>
      <label data-sp-calendar-setting>Platí do <small>Prázdné = do další verze nebo bez omezení</small><input type="date" name="until"></label>
    </div>
    <div class="sp-filters" data-sp-calendar-setting>
      <label>Závoz za dnů<input type="number" name="delay" min="0" max="14" step="1" value="2" required></label>
      <label>Čas závozu od <small>Nepovinné časové okno</small><input type="time" name="time_from"></label>
      <label>Čas závozu do<input type="time" name="time_to"></label>
    </div>
    <details data-sp-calendar-setting><summary>Použitelnost těsta od závozu</summary>
      <div class="sp-filters">
        <label>Použitelné od dne<input type="number" name="usable" min="0" max="30" step="1" value="1" required></label>
        <label>Doporučené použití od dne<input type="number" name="preferred" min="0" max="30" step="1" value="2" required></label>
        <label>Nejvyšší stáří ve dnech<input type="number" name="max_age" min="1" max="30" step="1" value="5" required></label>
      </div>
    </details>
    <p class="sp-note" data-sp-calendar-summary aria-live="polite"></p>
    <div class="sp-filters"><button type="submit">Uložit závozový kalendář</button><a href="<?= h($spCalendarUrl) ?>" data-sp-calendar-reload hidden>Obnovit kalendář</a></div>
    <output role="status" data-sp-calendar-status></output>
  </form>
  <script type="application/json" data-sp-calendar-data><?= json_encode($spCalendarRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
</div>
<div class="sp-card sp-scroll">
  <table class="sp-calendar-history">
    <caption>Historie a naplánovaná pravidla</caption>
    <thead><tr><th>Objednání</th><th>Závoz</th><th>Čas závozu</th><th>Platí od</th><th>Platí do</th><th>Stav</th></tr></thead>
    <tbody>
    <?php foreach ($spCalendarRows as $row):
        $deliveryDay = ((int)$row['den_objednani'] - 1 + (int)$row['posun_zavozu_dni']) % 7 + 1;
        $state = $row['platnost_od'] > $spCalendarToday ? 'Naplánované' : (!empty($row['platnost_do']) && $row['platnost_do'] < $spCalendarToday ? 'Historie' : 'Platné');
    ?>
      <tr><th scope="row"><?= h($spCalendarDays[(int)$row['den_objednani']]) ?></th>
        <td><?= h($spCalendarDays[$deliveryDay]) ?> (+<?= (int)$row['posun_zavozu_dni'] ?> dnů)</td>
        <td><?= empty($row['cas_zavozu_od']) ? '—' : h(substr($row['cas_zavozu_od'], 0, 5) . '–' . substr($row['cas_zavozu_do'], 0, 5)) ?></td>
        <td><?= h(cb_format('d', $row['platnost_od'])) ?></td><td><?= empty($row['platnost_do']) ? 'Bez omezení' : h(cb_format('d', $row['platnost_do'])) ?></td><td><?= h($state) ?></td></tr>
    <?php endforeach; ?>
    <?php if ($spCalendarRows === []): ?><tr><td colspan="6">Závozový kalendář zatím není nastavený. Přidejte první objednací den.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
