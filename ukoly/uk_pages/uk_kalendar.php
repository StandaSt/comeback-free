<?php
/* Kompaktni kalendar od listopadu 2026, okamzite filtry a zadani udalosti dvojklikem na den. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_kalendar_data.php';
if(!uk_muze_kalendar($db,$user)){echo '<p class="uk-alert">Nemáte právo ke kalendáři.</p>';return;}
$person=(string)($_GET['osoba']??$user)==='0'?0:$user;
$calendar=uk_kalendar_data($db,$user,(string)($_GET['mesic']??date('Y-m')),$person);
$start=$calendar['start'];$end=$calendar['end'];$people=$calendar['people'];$person=$calendar['person'];$days=$calendar['days'];$extended=$calendar['extended'];
$selectedDay=(string)($_GET['den']??date('Y-m-d'));
if(!preg_match('/^'.preg_quote($start->format('Y-m'),'/').'-\d{2}$/D',$selectedDay)||(int)substr($selectedDay,8)> (int)$start->format('t')||(int)substr($selectedDay,8)<1)$selectedDay=$start->format('Y-m-d');
?>
<div data-uk-kalendar data-day="<?= h($selectedDay) ?>" data-month="<?= h($start->format('Y-m')) ?>" data-min-month="<?= h(substr(uk_kalendar_prvni_den(),0,7)) ?>" data-person="<?= (int)$person ?>" data-refresh="<?= h(cb_root_url('ukoly/uk_ajax/uk_kalendar_obsah.php')) ?>">
<nav class="uk-calendar-nav" aria-label="Období kalendáře">
<?php if($start->format('Y-m')>substr(uk_kalendar_prvni_den(),0,7)): ?><a data-uk-calendar-month="<?= h($start->modify('-1 month')->format('Y-m')) ?>" href="<?= h(uk_url('kalendar',['mesic'=>$start->modify('-1 month')->format('Y-m'),'osoba'=>$person])) ?>" aria-label="Předchozí měsíc">←</a><?php else: ?><span aria-disabled="true" aria-label="Předchozí měsíc není dostupný">←</span><?php endif; ?>
<form method="get" data-uk-calendar-filter><input type="hidden" name="m" value="ukoly"><input type="hidden" name="page" value="kalendar"><input type="hidden" name="mesic" value="<?= h($start->format('Y-m')) ?>">
<select name="mesic_cislo" aria-label="Měsíc"><?php foreach([1=>'leden',2=>'únor',3=>'březen',4=>'duben',5=>'květen',6=>'červen',7=>'červenec',8=>'srpen',9=>'září',10=>'říjen',11=>'listopad',12=>'prosinec'] as $number=>$name): ?><option value="<?= $number ?>"<?= $number===(int)$start->format('n')?' selected':'' ?><?= $start->format('Y')==='2026'&&$number<11?' disabled':'' ?>><?= h($name) ?></option><?php endforeach; ?></select>
<input type="number" name="rok" min="2026" max="9998" step="1" value="<?= h($start->format('Y')) ?>" aria-label="Rok">
<select name="osoba" aria-label="Zobrazení kalendáře"><option value="<?= (int)$user ?>"<?= $person===$user?' selected':'' ?>>Můj kalendář</option><option value="0"<?= $person===0?' selected':'' ?>>Všichni</option></select></form>
<?php if($end->format('Y')<='9998'): ?><a data-uk-calendar-month="<?= h($end->format('Y-m')) ?>" href="<?= h(uk_url('kalendar',['mesic'=>$end->format('Y-m'),'osoba'=>$person])) ?>" aria-label="Následující měsíc">→</a><?php endif; ?>
</nav>
<div class="uk-month" aria-label="Dny měsíce"><?php foreach(['Po','Út','St','Čt','Pá','So','Ne'] as $weekday): ?><strong><?= h($weekday) ?></strong><?php endforeach;for($blank=1;$blank<(int)$start->format('N');$blank++): ?><span></span><?php endfor;for($i=1;$i<=(int)$start->format('t');$i++):$day=$start->format('Y-m-').sprintf('%02d',$i); ?><button type="button" data-uk-day="<?= h($day) ?>" aria-pressed="<?= $day===$selectedDay?'true':'false' ?>" aria-label="<?= h((new DateTimeImmutable($day))->format('j. n. Y').', '.count($days[$day]??[]).' položek') ?>" class="<?= isset($days[$day])?'has-items ':'' ?><?= $day===date('Y-m-d')?'is-today':'' ?>"><?= $i ?><small><?= count($days[$day]??[])?:'' ?></small></button><?php endfor; ?></div>
<div class="uk-calendar-day-head"><h2 data-uk-day-title>Program <?= h((new DateTimeImmutable($selectedDay))->format('j. n. Y')) ?></h2></div>
<div data-uk-calendar-error class="uk-alert" role="alert" hidden></div>
<?php for($i=1;$i<=(int)$start->format('t');$i++):$day=$start->format('Y-m-').sprintf('%02d',$i);$items=$days[$day]??[];require __DIR__.'/../uk_includes/uk_kalendar_den.php';endfor; ?>
<?php require __DIR__.'/../uk_includes/uk_udalost_modal.php'; ?>
</div>
