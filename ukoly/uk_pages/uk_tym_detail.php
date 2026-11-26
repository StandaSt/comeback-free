<?php
/* Co-Tym: autorizovaný detail, dostupné akce a stránkované přílohy i komunikace. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_lide_nacist.php';
require_once __DIR__.'/../uk_db/uk_tym_detail_obsah.php';
require_once __DIR__.'/../uk_lib/uk_tym_rozepsano.php';
require_once __DIR__.'/../uk_lib/uk_tym_vetve_stav.php';
$c=uk_tym_kontext($db,(int)$_GET['id'],$actor);$t=$c['zadani'];$access=$c['pristup'];$manager=$access['plny'];
$historyPage=min(1000000,max(1,(int)($_GET['historie']??1)));
$filePage=min(1000000,max(1,(int)($_GET['prilohy']??1)));
$content=uk_tym_detail_obsah($db,(int)$t['id'],$access,$historyPage,$filePage);
$history=$content['history'];$files=$content['files'];
$draft=uk_tym_rozepsano($actor,(int)$t['id']);
$branches=uk_tym_vetve_stav($c);
$refs=[['typ'=>(int)$t['zadavatel_typ'],'id'=>(int)$t['zadavatel']]];
foreach($history as $row)$refs[]=['typ'=>(int)$row['akter_typ'],'id'=>(int)$row['akter']];
foreach($c['ucastnici'] as $m)if($m['odebran']===null)$refs[]=['typ'=>(int)$m['uzivatel_typ'],'id'=>(int)$m['uzivatel']];
$names=uk_tym_jmena($db,$refs);

// Jeden průchod aktivními větvemi připraví volby ovládání i seznam spoluřešitelů.
$own=[];$visible=[];
foreach($branches as $id=>$branch){
    if($manager||isset($access['vetve'][$id]))$visible[$id]=$branch;
    foreach($branch['clenove'] as $member){
        if(uk_tym_je($actor,(int)$member['uzivatel_typ'],(int)$member['uzivatel'])){
            $own[$id]=$branch+['moje_prijato'=>$member['prijato']];
            break;
        }
    }
}
// Starší přímé přidělení bez aktivních členů může zadavatel znovu obsadit.
if ($manager) {
    foreach ($c['prideleni'] as $branch) {
        $id = (int)$branch['id'];
        if ((int)$branch['zadani'] === (int)$t['id'] && !$branch['nadrazene_id'] && !isset($visible[$id])) {
            $visible[$id] = $branch + ['clenove'=>[]];
        }
    }
}
$working=array_filter($own,static fn($branch)=>$branch['stav']==='resi'&&$branch['moje_prijato']!==null);
$canLog=$t['stav']!=='hotovo'&&$t['stav']!=='uzavreno'&&($manager||$working);
$completionDraftRestored=false;
$historyLink=static fn(int $page): string=>uk_tym_url(['id'=>(int)$t['id'],'historie'=>$page,'prilohy'=>$filePage]).'#uk-tym-history';
$fileLink=static fn(int $page): string=>uk_tym_url(['id'=>(int)$t['id'],'historie'=>$historyPage,'prilohy'=>$page]).'#uk-tym-files';
$pct=(int)($t['procenta_rucne']??$t['procenta']);
?>
<div class="uk-tym-title"><div><small><?= $t['typ']==='projekt'?'Projekt':'Úkol' ?> #<?= (int)$t['id'] ?> · <?= h($names[$t['zadavatel_typ'].':'.$t['zadavatel']]??'Zadavatel') ?></small><h1><?= h($t['nazev']) ?></h1></div><strong><?= $pct ?> %</strong></div>
<div class="uk-tym-status"><span><?= h(uk_stavy()[$t['stav']]??$t['stav']) ?></span><span>Termín: <?= h(uk_tym_cas($t['termin'])) ?></span></div><progress class="uk-tym-progress" max="100" value="<?= $pct ?>"><?= $pct ?> %</progress>
<div class="uk-tym-description"><?= nl2br(h($t['popis'])) ?></div>
<?php if($c['projekt']&&$t['typ']!=='projekt'&&($actor['typ']===1||uk_tym_ridi_projekt($actor,$c['projekt'],$c['prideleni'],$c['ucastnici']))): ?><p class="uk-tym-muted">Projekt: <a href="<?= h(uk_tym_url(['id'=>(int)$c['projekt']['id']])) ?>"><?= h($c['projekt']['nazev']) ?></a></p><?php endif; ?>
<?php if($t['typ']==='projekt'):require __DIR__.'/../uk_includes/uk_tym_projekt_ukoly.php';endif; ?>
<?php if($t['stav']!=='uzavreno'): ?>
<?php foreach($own as $p):if($p['moje_prijato']===null&&in_array($p['stav'],['resi','nabidnuto'],true)):uk_tym_form('prijmout',$t); ?><input type="hidden" name="prideleni" value="<?= (int)$p['id'] ?>"><button class="uk-tym-primary">Přijmout <?= $t['typ']==='projekt'?'projekt':'úkol' ?></button></form><?php endif;endforeach; ?>
<?php if($canLog): ?><details class="uk-tym-panel" open><summary>Zapsat výsledek práce<?= $manager?' / upravit procenta':'' ?></summary><?php uk_tym_form('postup',$t);$branchChoices=$manager?$visible:$working;$restore=($draft['akce']??'')==='postup';require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><div class="uk-tym-fields"><label>Co se podařilo / výsledek<textarea name="obsah" rows="2" required maxlength="10000"><?= h($restore?$draft['obsah']:'') ?></textarea></label><label>Nový postup v %<input type="number" name="procenta" min="<?= $manager?0:min(100,$pct+1) ?>" max="100" step="1" placeholder="Nyní <?= $pct ?> %" value="<?= h($restore?$draft['procenta']:'') ?>"<?= !$manager&&$t['typ']==='projekt'&&count($c['ukoly'])>1?' disabled':'' ?>></label></div><button>Uložit výsledek</button></form></details><?php endif; ?>
<?php require __DIR__.'/../uk_includes/uk_tym_dokonceni.php'; ?>
<?php require __DIR__.'/../uk_includes/uk_tym_obsazeni.php'; ?>
<?php require __DIR__.'/../uk_includes/uk_tym_detail_akce.php'; ?>
<?php endif; ?>
<?php if ($draft && (($draft['akce']==='postup'&&!$canLog) || ($draft['akce']==='komentar'&&$t['stav']==='uzavreno') || ($draft['akce']==='dokoncit'&&!$completionDraftRestored))): ?>
<details class="uk-tym-panel" open><summary>Rozepsaný text</summary>
<div class="uk-tym-form"><label>Akce již není dostupná. Text si můžete zkopírovat.
<textarea rows="3" readonly><?= h($draft['obsah']) ?></textarea></label></div></details>
<?php endif; ?>
<div class="uk-tym-detail-grid"><section id="uk-tym-history"><h2>Komunikace a průběh</h2>
<?php if($t['stav']!=='uzavreno'):uk_tym_form('komentar',$t);$restore=($draft['akce']??'')==='komentar';require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><label class="uk-tym-sr">Komentář</label><textarea name="obsah" rows="2" required maxlength="10000" placeholder="Napište zprávu…" aria-label="Komentář"><?= h($restore?$draft['obsah']:'') ?></textarea><button>Odeslat</button></form><?php endif; ?>
<?php foreach($history as $row): ?><article class="uk-tym-history"><div><b><?= h($names[$row['akter_typ'].':'.$row['akter']]??'Účet') ?></b><time><?= h(uk_tym_cas($row['vytvoreno'])) ?></time><span><?= h(['prace'=>'Výsledek práce','korekce'=>'Úprava postupu','komentar'=>'Zpráva','vytvoreno'=>'Založení','prijato'=>'Přijetí','predat'=>'Předání','nahradit'=>'Výměna řešitele','odebrat'=>'Odebrání','pridat'=>'Přidání','odevzdat'=>'Odevzdání','potvrdit_vetev'=>'Potvrzení předané práce','uzavrit'=>'Uzavření','vratit'=>'Vrácení','zrusit'=>'Zrušení','upraveno'=>'Úprava zadání','priloha'=>'Příloha'][$row['akce']]??$row['akce']) ?></span></div><p><?= nl2br(h($row['obsah'])) ?></p><?php $meta=json_decode($row['data']??'[]',true);if(isset($meta['procenta'])): ?><small>Postup: <?= (int)$meta['predtim'] ?> → <?= (int)$meta['procenta'] ?> %</small><?php endif; ?></article><?php endforeach; ?>
<nav class="uk-tym-pager"><?php if($historyPage>1): ?><a href="<?= h($historyLink($historyPage-1)) ?>">Novější</a><?php endif; ?><?php if($content['moreHistory']): ?><a href="<?= h($historyLink($historyPage+1)) ?>">Starší</a><?php endif; ?></nav></section>
<aside id="uk-tym-files"><h2>Přílohy</h2><?php foreach($files as $file): ?><a class="uk-tym-file" href="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_soubor.php?id='.(int)$file['id'])) ?>"><span><?= h($file['nazev']) ?></span><small><?= number_format((int)$file['velikost']/1024,0,',',' ') ?> kB</small></a><?php endforeach; ?>
<?php if ($filePage > 1 || $content['moreFiles']): ?>
<nav class="uk-tym-pager" aria-label="Stránkování příloh">
<?php if ($filePage > 1): ?><a href="<?= h($fileLink($filePage-1)) ?>">Novější</a><?php endif; ?>
<?php if ($content['moreFiles']): ?><a href="<?= h($fileLink($filePage+1)) ?>">Starší</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php if($t['stav']!=='uzavreno'&&($manager||$own)):uk_tym_form('priloha',$t,true);$restore=false;require __DIR__.'/../uk_includes/uk_tym_vyber_vetve.php'; ?><label>Přidat přílohu<input type="file" name="priloha" accept=".pdf,.png,.jpg,.jpeg,.webp,.txt" required></label><small>PDF, obrázek nebo text do 20 MB.</small><button>Nahrát</button></form><?php endif; ?></aside></div>
