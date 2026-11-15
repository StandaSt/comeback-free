<?php
/* Co-Tym: autorizovany detail; data se nactou davkove a cizi vetve se neposilaji do HTML. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';
$c=uk_tym_kontext($db,(int)$_GET['id'],$actor);$t=$c['zadani'];$access=$c['pristup'];$manager=$access['plny'];
$historyPage=max(1,(int)($_GET['historie']??1));$offset=($historyPage-1)*50;
$params=[(int)$t['id']];$where='zadani=?';
if(!$manager){
    $ids=array_keys($access['vetve']);$parts=[];
    if($ids){$parts[]='prideleni IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($params,...$ids);}
    if(!empty($access['spolecne'])||!empty($access['prehled']))$parts[]='prideleni IS NULL';
    $where.=' AND ('.($parts?implode(' OR ',$parts):'0=1').')';
}
$history=uk_sql($db,'SELECT * FROM uk_historie WHERE '.$where.' ORDER BY id DESC LIMIT 51 OFFSET '.$offset,$params)->get_result()->fetch_all(MYSQLI_ASSOC);$moreHistory=count($history)>50;$history=array_slice($history,0,50);
$files=uk_sql($db,'SELECT id,nazev,velikost,prideleni FROM uk_priloha WHERE '.$where.' ORDER BY id DESC LIMIT 100',$params)->get_result()->fetch_all(MYSQLI_ASSOC);
$refs=[['typ'=>(int)$t['zadavatel_typ'],'id'=>(int)$t['zadavatel']]];
foreach($history as $row)$refs[]=['typ'=>(int)$row['akter_typ'],'id'=>(int)$row['akter']];
foreach($c['ucastnici'] as $m)$refs[]=['typ'=>(int)$m['uzivatel_typ'],'id'=>(int)$m['uzivatel']];
$names=uk_tym_jmena($db,$refs);$people=!empty($actor['prava']['predava_ukoly'])?uk_tym_adresar($db,$actor):[];
$own=[];$visible=[];
foreach($c['prideleni'] as $p)if((int)$p['zadani']===(int)$t['id']){
    if($manager||isset($access['vetve'][(int)$p['id']]))$visible[]=$p;
    foreach($c['ucastnici'] as $m)if((int)$m['prideleni']===(int)$p['id']&&$m['odebran']===null&&uk_tym_je($actor,(int)$m['uzivatel_typ'],(int)$m['uzivatel']))$own[]=$p+['moje_prijato'=>$m['prijato']];
}
$pct=(int)($t['procenta_rucne']??$t['procenta']);
?>
<div class="uk-tym-title"><div><small><?= $t['typ']==='projekt'?'Projekt':'Úkol' ?> #<?= (int)$t['id'] ?> · <?= h($names[$t['zadavatel_typ'].':'.$t['zadavatel']]??'Zadavatel') ?></small><h1><?= h($t['nazev']) ?></h1></div><strong><?= $pct ?> %</strong></div>
<div class="uk-tym-status"><span><?= h(uk_stavy()[$t['stav']]??$t['stav']) ?></span><span>Termín: <?= h(uk_tym_cas($t['termin'])) ?></span></div><progress class="uk-tym-progress" max="100" value="<?= $pct ?>"><?= $pct ?> %</progress>
<div class="uk-tym-description"><?= nl2br(h($t['popis'])) ?></div>
<?php if($c['projekt']&&$t['typ']!=='projekt'&&($actor['typ']===1||uk_tym_ridi_projekt($actor,$c['projekt'],$c['prideleni'],$c['ucastnici']))): ?><p class="uk-tym-muted">Projekt: <a href="<?= h(uk_tym_url(['id'=>(int)$c['projekt']['id']])) ?>"><?= h($c['projekt']['nazev']) ?></a></p><?php endif; ?>
<?php if($t['typ']==='projekt'):require __DIR__.'/../uk_includes/uk_tym_projekt_ukoly.php';endif; ?>
<?php if($t['stav']!=='uzavreno'): ?>
<?php foreach($own as $p):if($p['moje_prijato']===null):uk_tym_form('prijmout',$t); ?><input type="hidden" name="prideleni" value="<?= (int)$p['id'] ?>"><button class="uk-tym-primary">Přijmout <?= $t['typ']==='projekt'?'projekt':'úkol' ?></button></form><?php endif;endforeach; ?>
<?php if($manager||$access['resi']): ?><details class="uk-tym-panel" open><summary>Zapsat výsledek práce<?= $manager?' / upravit procenta':'' ?></summary><?php uk_tym_form('postup',$t);require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><div class="uk-tym-fields"><label>Co se podařilo / výsledek<textarea name="obsah" rows="2" required maxlength="10000"></textarea></label><label>Nový postup v %<input type="number" name="procenta" min="<?= $manager?0:min(100,$pct+1) ?>" max="100" step="1" placeholder="Nyní <?= $pct ?> %"<?= !$manager&&$t['typ']==='projekt'&&count($c['ukoly'])>1?' disabled':'' ?>></label></div><button>Uložit výsledek</button></form></details><?php endif; ?>
<?php if($manager||$own):require __DIR__.'/../uk_includes/uk_tym_detail_akce.php';endif; ?>
<?php endif; ?>
<div class="uk-tym-detail-grid"><section><h2>Komunikace a průběh</h2>
<?php if($t['stav']!=='uzavreno'):uk_tym_form('komentar',$t);require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><label class="uk-tym-sr">Komentář</label><textarea name="obsah" rows="2" required maxlength="10000" placeholder="Napište zprávu…" aria-label="Komentář"></textarea><button>Odeslat</button></form><?php endif; ?>
<?php foreach($history as $row): ?><article class="uk-tym-history"><div><b><?= h($names[$row['akter_typ'].':'.$row['akter']]??'Účet') ?></b><time><?= h(uk_tym_cas($row['vytvoreno'])) ?></time><span><?= h(['prace'=>'Výsledek práce','korekce'=>'Úprava postupu','komentar'=>'Zpráva','vytvoreno'=>'Založení','prijato'=>'Přijetí','predat'=>'Předání','nahradit'=>'Výměna řešitele','odebrat'=>'Odebrání','pridat'=>'Přidání','odevzdat'=>'Odevzdání','uzavrit'=>'Uzavření','vratit'=>'Vrácení','zrusit'=>'Zrušení','upraveno'=>'Úprava zadání','priloha'=>'Příloha'][$row['akce']]??$row['akce']) ?></span></div><p><?= nl2br(h($row['obsah'])) ?></p><?php $meta=json_decode($row['data']??'[]',true);if(isset($meta['procenta'])): ?><small>Postup: <?= (int)$meta['predtim'] ?> → <?= (int)$meta['procenta'] ?> %</small><?php endif; ?></article><?php endforeach; ?>
<nav class="uk-tym-pager"><?php if($historyPage>1): ?><a href="<?= h(uk_tym_url(['id'=>(int)$t['id'],'historie'=>$historyPage-1])) ?>">Novější</a><?php endif; ?><?php if($moreHistory): ?><a href="<?= h(uk_tym_url(['id'=>(int)$t['id'],'historie'=>$historyPage+1])) ?>">Starší</a><?php endif; ?></nav></section>
<aside><h2>Přílohy</h2><?php foreach($files as $file): ?><a class="uk-tym-file" href="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_soubor.php?id='.(int)$file['id'])) ?>"><?= h($file['nazev']) ?><small><?= number_format((int)$file['velikost']/1024,0,',',' ') ?> kB</small></a><?php endforeach; ?>
<?php if($t['stav']!=='uzavreno'&&($manager||$own)):uk_tym_form('priloha',$t,true);require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><label>Přidat přílohu<input type="file" name="priloha" accept=".pdf,.png,.jpg,.jpeg,.webp,.txt" required></label><small>PDF, obrázek nebo text do 20 MB.</small><button>Nahrát</button></form><?php endif; ?></aside></div>
