<?php
/* Program jedineho dne; formular reakce nese identitu a otisk konkretniho vyskytu. */
declare(strict_types=1);
?>
<section class="uk-day" data-uk-agenda="<?= h($day) ?>"<?= $day!==$selectedDay?' hidden':'' ?> aria-label="Program dne <?= h($day) ?>">
<?php if(!$items): ?><p class="uk-empty">Na tento den nejsou žádné události ani termíny úkolů.</p><?php endif; ?>
<?php foreach($items as $item):$e=$item['row'];if($item['kind']==='ukol'): ?>
<a class="uk-row" href="<?= h(uk_url('detail',['id'=>$e['id']])) ?>"><strong><?= h($e['nazev']) ?></strong><span><?= h(uk_cas($e['termin'])) ?> · <?= h(uk_stavy()[$e['stav']]??'') ?></span></a>
<?php else: ?>
<article class="uk-panel uk-calendar-event">
<div class="uk-calendar-event-head"><h3><?= h($e['nazev']) ?><?= $e['soukrome']?' · Soukromé':'' ?><?= !empty($e['opakovani'])?' · Opakování':'' ?></h3>
<?php if($extended&&(int)$e['autor']===$user):$edit=array_intersect_key($e,array_flip(['id','nazev','popis','zacatek','konec','soukrome','celodenni','predstih_minut','opakovani','prijemci','verze','vyskyt','editor_serie','vyjimky_pocet'])); ?>
<button type="button" data-uk-edit-event="<?= h(json_encode($edit,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) ?>">Upravit</button><?php endif; ?></div>
<p class="uk-calendar-time"><?php if(!empty($e['celodenni'])): ?>Celý den · <?= h((new DateTimeImmutable($e['zacatek']))->format('j. n. Y')) ?><?php if(substr($e['zacatek'],0,10)!==(new DateTimeImmutable($e['konec']))->modify('-1 day')->format('Y-m-d')): ?> – <?= h((new DateTimeImmutable($e['konec']))->modify('-1 day')->format('j. n. Y')) ?><?php endif; ?><?php else: ?><?= h(uk_cas($e['zacatek'])) ?> – <?= h(uk_cas($e['konec'])) ?><?php endif; ?></p>
<?php if($e['popis']!==''): ?><div class="uk-text"><?= nl2br(h($e['popis'])) ?></div><?php endif; ?>
<?php if($e['reakce']): ?><details><summary>Účastníci (<?= count($e['reakce']) ?>)</summary><?php foreach($e['reakce'] as $p): ?><p><?= h(uk_jmeno($db,(int)$p['uzivatel'])) ?> · <?= h(['ceka'=>'Čeká na reakci','potvrzeno'=>'Vzato na vědomí','vyhrady'=>'Výhrady / omluva'][$p['reakce']]??'Čeká na reakci') ?><?= !empty($p['poznamka'])?' — '.h($p['poznamka']):'' ?></p><?php endforeach; ?></details><?php endif; ?>
<?php if(in_array($user,$e['prijemci'],true)): ?>
<details><summary>Moje účast na tomto termínu</summary><form class="uk-form" data-uk-calendar-form action="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_odpovedet.php')) ?>" method="post">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="udalost" value="<?= (int)$e['id'] ?>"><input type="hidden" name="vyskyt" value="<?= h($e['vyskyt']) ?>"><input type="hidden" name="otisk" value="<?= h(uk_udalost_otisk($e)) ?>">
<label>Reakce<select name="reakce"><option value="potvrzeno">Beru na vědomí</option><option value="vyhrady">Výhrady / omluva</option></select></label><label>Komentář<textarea name="poznamka" maxlength="4000"></textarea></label><p data-uk-form-error class="uk-alert" role="alert" hidden></p><button>Uložit reakci</button></form></details>
<?php endif; ?>
<?php if($extended&&((int)$e['autor']===$user||in_array($user,$e['prijemci'],true))): ?>
<details><summary>Moje upozornění pro tuto událost / sérii</summary><form class="uk-form" data-uk-calendar-form action="<?= h(cb_root_url('ukoly/uk_ajax/uk_udalost_preference.php')) ?>" method="post"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="udalost" value="<?= (int)$e['id'] ?>"><input type="hidden" name="vyskyt" value="<?= h($e['vyskyt']) ?>">
<?php $leadOptions=[-3=>'Podle události',-2=>'Moje běžné nastavení',-1=>'Bez upozornění',0=>'Při začátku',15=>'15 minut předem',30=>'30 minut předem',60=>'Hodinu předem',1440=>'Den předem'];$customLead=!isset($leadOptions[$e['osobni_predstih']]); ?>
<input type="hidden" name="predstih_minut" value="<?= (int)$e['osobni_predstih'] ?>"><label>Upozornění<select data-uk-personal-lead><?php foreach($leadOptions as $value=>$label): ?><option value="<?= $value ?>"<?= $value===$e['osobni_predstih']?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?><option value="vlastni"<?= $customLead?' selected':'' ?>>Vlastní předstih</option></select></label><label data-uk-personal-custom<?= !$customLead?' hidden':'' ?>>Minut předem<input name="predstih_vlastni" type="number" min="0" max="525600" value="<?= max(0,(int)$e['osobni_predstih']) ?>"></label><small>Vypnuté běžné připomínky mají vždy přednost.</small><p data-uk-form-error class="uk-alert" role="alert" hidden></p><button>Uložit moje upozornění</button></form></details>
<?php endif; ?></article>
<?php endif;endforeach; ?></section>
