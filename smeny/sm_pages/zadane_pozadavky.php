<?php
declare(strict_types=1);
/* Vykresli sedm kompaktnich dni osobni dostupnosti pro jednu MAIN pobocku.
 * Nabidku pobocky i viditelne osoby urcuje server; zadny filtr nerozsiri prava.
 * Pozadavky zustavaji osobni, jejich prehled nezaklada ani nemeni smeny.
 */
$smRequestView=cb_smeny_zadane_pozadavky($smDb,$smReadWeek['start_day'],$_GET);
$smRequestHistorical=!in_array($smReadWeek['start_day'],array_column($smReadWeeks,'start_day'),true);
?>
<section class="pp smeny_content <?= cb_smeny_styl_trida($smStyl) ?> smeny_submitted" data-module="smeny" data-page="zadane_pozadavky">
  <header class="pp_header"><h1>Zadané požadavky</h1></header>
  <form method="get" action="<?= h(cb_root_url('index.php')) ?>" class="smeny_submitted_filters">
    <input type="hidden" name="m" value="smeny"><input type="hidden" name="page" value="zadane_pozadavky">
    <?php if (!empty($_GET['tyden_od'])): ?><input type="hidden" name="tyden_od" value="<?= h($smReadWeek['start_day']) ?>"><?php endif; ?>
    <label>Týden <select name="week" onchange="this.form.elements.namedItem('tyden_od')?.remove();this.form.requestSubmit()">
      <?php if($smRequestHistorical): ?><option value="" selected><?= h($smReadWeek['start']->format('j. n.').'–'.$smReadWeek['end']->format('j. n. Y')) ?></option><?php endif; ?>
      <?php foreach($smReadWeeks as $smIndex=>$smWeek): ?><option value="<?= (int)$smIndex ?>"<?= $smReadWeek['start_day']===$smWeek['start_day']?' selected':'' ?>><?= h($smWeek['start']->format('j. n.').'–'.$smWeek['end']->format('j. n. Y')) ?></option><?php endforeach; ?>
    </select></label>
    <?php if($smRequestView['branches']!==[]): ?>
      <label>Pobočka <select name="smr_pob" onchange="this.form.requestSubmit()">
        <?php foreach($smRequestView['branches'] as $smBranch): ?><option value="<?= (int)$smBranch['id_pob'] ?>"<?= (int)$smBranch['id_pob']===$smRequestView['branch']?' selected':'' ?>><?= h($smBranch['nazev']) ?></option><?php endforeach; ?>
      </select></label>
    <?php endif; ?>
    <noscript><button type="submit">Zobrazit</button></noscript>
  </form>
  <p class="smeny_submitted_scope"><?= $smRequestView['others']?'Požadavky pracovníků se společnou MAIN pobočkou.':'Pouze mé požadavky.' ?></p>
  <div class="smeny_public_days smeny_submitted_days">
    <?php foreach($smReadWeek['days'] as $smDayIndex=>$smRequestDay): ?>
      <article class="smeny_public_day">
        <h2><?= h($smRequestDay['name'].' '.(new DateTimeImmutable($smRequestDay['date']))->format('j. n. Y')) ?></h2>
        <?php $smDayPeople=$smRequestView['days'][$smDayIndex+1]; ?>
        <?php if($smDayPeople===[]): ?><p class="smeny_public_empty">Žádné požadavky k zobrazení.</p><?php else: ?>
          <ul class="smeny_public_rows smeny_submitted_rows">
            <?php foreach($smDayPeople as $smRequestPerson): ?>
              <li><span class="smeny_public_name"><?= h($smRequestPerson['jmeno']) ?></span><span class="smeny_submitted_availability<?= $smRequestPerson['text']==='Nezadáno'?' smeny_submitted_missing':'' ?>"><?= h($smRequestPerson['text']) ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
</section>
