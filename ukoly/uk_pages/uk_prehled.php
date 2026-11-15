<?php
/* Kompaktni filtrovany prehled pouze autorizovanych zadani a stavu odpovednosti. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_prehled_nacist.php';
require_once __DIR__.'/../uk_db/uk_nabidky_nacist.php';
$filter=(string)($_GET['filtr']??'moje');
if($ukPage==='me_pozadavky')$filter='zadane';
$search=mb_substr(trim((string)($_GET['hledat']??'')),0,100);
$rows=uk_prehled_nacist($db,$search);
?>
<nav class="uk-tabs" aria-label="Filtr úkolů">
<?php foreach(['moje'=>'Čeká na mě','resim'=>'Řeším','zadane'=>'Zadal jsem','kontrola'=>'Ke kontrole','vse'=>'Dostupné'] as $key=>$label): ?>
<a class="<?= $filter===$key?'is-active':'' ?>" href="<?= h(uk_url('prehled',['filtr'=>$key])) ?>"><?= h($label) ?></a>
<?php endforeach; ?></nav>
<form class="uk-search" method="get"><input type="hidden" name="m" value="ukoly"><input type="hidden" name="page" value="prehled"><input type="hidden" name="filtr" value="<?= h($filter) ?>"><input name="hledat" value="<?= h($search) ?>" placeholder="Hledat zadání" aria-label="Hledat zadání"><button>Hledat</button><a href="<?= h(uk_url('nove_zadani')) ?>">+ Nové zadání</a></form>
<div class="uk-list">
<?php $shown=0;foreach($rows as $t):
if(!uk_muze_videt($db,$user,$t))continue;
$offer=null;foreach(uk_nabidky_nacist($db,(int)$t['id']) as $o)if((int)$o['prijemce']===$user)$offer=$o;
$waiting=$offer&&$offer['reakce']==='ceka';$author=(int)$t['zadavatel']===$user;$solver=(int)$t['resitel']===$user;
if($filter==='moje'&&!($waiting||($author&&$t['stav']==='namitka')||($author&&$t['stav']==='hotovo')))continue;
if($filter==='resim'&&!($solver&&$t['stav']!=='uzavreno'))continue;
if($filter==='zadane'&&!$author)continue;
if($filter==='kontrola'&&!($t['stav']==='hotovo'&&uk_zastupce($db,$user,(int)$t['zadavatel'])))continue;
$shown++;?>
<a class="uk-row<?= $t['termin']&&$t['termin']<date('Y-m-d H:i:s')&&$t['stav']!=='uzavreno'?' uk-overdue':'' ?>" href="<?= h(uk_url('detail',['id'=>$t['id']])) ?>">
<div><span class="uk-badge"><?= h($t['typ']==='pozadavek'?'Požadavek':($t['soukrome']?'Osobní':'Úkol')) ?><?= $t['zdroj_typ']?' · '.h($t['zdroj_typ']):'' ?></span><strong><?= h($t['nazev']) ?></strong><small>#<?= (int)$t['id'] ?> · Odpovídá <?= h(uk_jmeno($db,(int)$t['odpovedny'])) ?></small></div>
<div><span><?= h(uk_stavy()[$t['stav']]??$t['stav']) ?></span><small><?= h(uk_cas($t['termin'])) ?></small></div></a>
<?php endforeach;if(!$shown): ?><p class="uk-empty">V tomto přehledu nejsou žádná zadání.</p><?php endif; ?>
</div>
