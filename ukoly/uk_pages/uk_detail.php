<?php
/* Detail s celym kontextem, odkazem na pristupnou puvodni konverzaci, odpovednosti a samostatnymi formulary akci. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_adresar.php';
require_once __DIR__.'/../uk_lib/uk_historie_zobrazeni.php';
require_once __DIR__.'/../uk_db/uk_nabidky_nacist.php';
require_once __DIR__.'/../uk_db/uk_historii_nacist.php';
require_once __DIR__.'/../uk_db/uk_prilohy_nacist.php';
$t=uk_ukol_nacist($db,(int)($_GET['id']??0));
if(!$t||!uk_muze_videt($db,$user,$t)){echo '<p class="uk-alert">Zadání není dostupné.</p>';return;}
$offers=uk_nabidky_nacist($db,(int)$t['id']);
$mine=null;foreach($offers as $o)if((int)$o['prijemce']===$user)$mine=$o;
$canAuthor=uk_zastupce($db,$user,(int)$t['zadavatel']);$canSolver=(int)$t['resitel']===$user;
?>
<a href="<?= h(uk_url('prehled')) ?>">← Zpět na přehled</a>
<div class="uk-detail-head"><h2>#<?= (int)$t['id'] ?> <?= h($t['nazev']) ?></h2><span class="uk-badge"><?= h(uk_stavy()[$t['stav']]??$t['stav']) ?></span></div>
<dl class="uk-meta"><div><dt>Zadavatel</dt><dd><?= h(uk_jmeno($db,(int)$t['zadavatel'])) ?></dd></div><div><dt>Odpovídá</dt><dd><?= h(uk_jmeno($db,(int)$t['odpovedny'])) ?></dd></div><div><dt>Řešitel</dt><dd><?= $t['resitel']?h(uk_jmeno($db,(int)$t['resitel'])):'Dosud nepřijato' ?></dd></div><div><dt>Termín</dt><dd><?= h(uk_cas($t['termin'])) ?></dd></div></dl>
<div class="uk-text"><?= nl2br(h($t['popis'])) ?></div>
<?php if($canAuthor&&$t['stav']!=='uzavreno'): ?><details><summary>Upravit zadání nebo termín</summary><?php uk_form_start('uk_upravit',$t); ?><label>Název<input name="nazev" value="<?= h($t['nazev']) ?>" maxlength="200" required></label><label>Zadání<textarea name="popis" maxlength="20000"><?= h($t['popis']) ?></textarea></label><label>Termín<input type="datetime-local" name="termin" value="<?= h($t['termin']?substr(str_replace(' ','T',$t['termin']),0,16):'') ?>"></label><label>Důvod změny<textarea name="duvod" required maxlength="4000"></textarea></label><button>Uložit změnu</button></form></details><?php endif; ?>
<?php if($t['zdroj_data']):$source=json_decode($t['zdroj_data'],true);
if($t['zdroj_typ']==='colink'){
    require_once __DIR__.'/../uk_lib/uk_zdroj_colink.php';
    if(uk_colink_pristup($db,$user,(int)($source['konverzace']??0))): ?>
<p><a href="<?= h(cb_root_url('index.php?'.http_build_query(['m'=>'co_link','konverzace'=>(int)$source['konverzace']]))) ?>">Otevřít původní konverzaci v Co-Linku</a></p>
<?php endif;
} ?><details><summary>Původní podklady — <?= h($t['zdroj_typ']) ?></summary><div class="uk-text"><?= nl2br(h($source['text']??'')) ?></div>
<?php if($t['zdroj_typ']==='email'): ?><a href="<?= h(cb_root_url('index.php?'.http_build_query(['m'=>'email','uk_account'=>$source['account'],'uk_folder'=>$source['folder'],'uk_validity'=>$source['validity'],'uk_uid'=>$source['uid']]))) ?>">Otevřít původní e-mail</a><?php endif; ?></details><?php endif; ?>
<?php foreach($offers as $o): ?><p class="uk-offer"><?= h(uk_jmeno($db,(int)$o['prijemce'])) ?> · <?= h(['ceka'=>'Čeká na reakci','prijal'=>'Přijal','odmita'=>'Odmítá převzetí','podklady'=>'Žádá podklady','uzavrena'=>'Předchozí příjemce'][$o['reakce']]??$o['reakce']) ?><?= $o['duvod']?' — '.h($o['duvod']):'' ?><?= $o['precteno']?' · Otevřeno '.h(uk_cas($o['precteno'])):'' ?></p><?php endforeach; ?>
<?php if($mine&&$mine['reakce']==='ceka'):
if($mine['precteno']&&strtotime($mine['precteno'])<time()-86400): ?><p class="uk-alert">Zadání jste otevřeli před více než 24 hodinami. Je potřeba přijmout nebo uvést důvod nepřijetí.</p><?php endif;
// Otevreni se eviduje samostatnym CSRF chranenym pozadavkem, nikoli vedlejsim ucinkem GET.
?><span hidden data-uk-read="<?= (int)$t['id'] ?>" data-version="<?= (int)$t['verze'] ?>" data-endpoint="<?= h(cb_root_url('ukoly/uk_ajax/uk_precteno.php')) ?>" data-token="<?= h(cb_crf_token()) ?>"></span>
<div class="uk-actions"><?php uk_form_start('uk_prijmout',$t); ?><button>Přijmout úkol</button></form>
<details><summary>Nemohu převzít / chybí podklady</summary><?php uk_form_start('uk_neprijmout',$t); ?><label>Vysvětlení, chybějící podklady nebo návrh vhodnější osoby<textarea name="duvod" required maxlength="4000"></textarea></label><select name="akce"><option value="odmitnout">Nemohu převzít</option><option value="doplnit_pozadavek">Žádám doplnění podkladů</option></select><button>Odeslat zadavateli</button></form></details></div>
<?php endif; ?>
<?php if($canSolver&&in_array($t['stav'],['resi','nabidnuto','namitka'],true)):uk_form_start('uk_hotovo',$t); ?><label>Výsledek řešení<textarea name="duvod" required maxlength="4000"></textarea></label><button>Hotovo — odevzdat ke kontrole</button></form><?php endif; ?>
<?php if($canAuthor&&$t['stav']==='hotovo'&&uk_ma_pravo($db,$user,509)):uk_form_start('uk_uzavrit',$t); ?><label>Vyjádření ke kontrole<textarea name="duvod" maxlength="4000"></textarea></label><div class="uk-actions"><button name="akce" value="uzavrit">Potvrdit a uzavřít</button><button name="akce" value="vratit">Vrátit k dopracování</button></div></form><?php endif; ?>
<?php if(($canAuthor||$canSolver)&&!in_array($t['stav'],['uzavreno','hotovo'],true)&&!$t['soukrome']): ?>
<details><summary>Předat / doplnit a znovu nabídnout</summary><?php uk_form_start('uk_predat',$t); ?>
<label>Příjemce<select name="prijemce" required><option value="">Vyberte osobu</option><?php foreach(uk_adresar($db,$user) as $p):if(!uk_vztah($db,$user,(int)$p['id_user'],'predat')&&!($canAuthor&&uk_vztah($db,$user,(int)$p['id_user'],$t['typ']==='pozadavek'?'pozadat':'zadat')))continue; ?><option value="<?= (int)$p['id_user'] ?>"><?= h($p['jmeno']) ?></option><?php endforeach; ?></select></label>
<?php if($canAuthor): ?><label>Termín<input type="datetime-local" name="termin" value="<?= h($t['termin']?substr(str_replace(' ','T',$t['termin']),0,16):'') ?>"></label><label>Zadání<textarea name="popis" maxlength="20000"><?= h($t['popis']) ?></textarea></label><?php endif; ?>
<label>Vysvětlení<textarea name="duvod" required maxlength="4000"></textarea></label><button>Předat k přijetí</button></form></details>
<?php endif; ?>
<?php if($canAuthor&&$t['stav']!=='uzavreno'): ?><details><summary>Odebrat a řešit sám</summary><?php uk_form_start('uk_odebrat',$t); ?><label>Důvod<textarea name="duvod" required maxlength="4000"></textarea></label><button>Odebrat — přebírám odpovědnost</button></form></details><?php endif; ?>
<div class="uk-detail-grid"><section><h3>Komunikace a historie</h3>
<?php $history=uk_historii_nacist($db,(int)$t['id']);
foreach($history as $h): ?><article class="uk-history"><small><?= h(uk_cas($h['vytvoreno'])) ?> · <?= h(uk_jmeno($db,(int)$h['akter'])) ?> · <?= h(uk_historie_akce($h['akce'])) ?></small><div class="uk-text"><?= nl2br(h($h['obsah'])) ?></div><?php $meta=uk_historie_zmeny($db,json_decode($h['data']??'[]',true)?:[]);if($meta): ?><details><summary>Podrobnosti změny</summary><?php foreach($meta as $line): ?><p class="uk-text"><?= nl2br(h($line)) ?></p><?php endforeach; ?></details><?php endif; ?></article><?php endforeach; ?>
<?php uk_form_start('uk_komentar',$t); ?><label>Komentář<textarea name="duvod" required maxlength="10000"></textarea></label><button>Odeslat komentář</button></form></section>
<section><h3>Přílohy</h3><?php $files=uk_prilohy_nacist($db,(int)$t['id']);foreach($files as $p): ?><p><a href="<?= h(cb_root_url('ukoly/uk_ajax/uk_priloha_stahnout.php?id='.(int)$p['id'])) ?>"><?= h($p['nazev']) ?></a> <small><?= number_format((int)$p['velikost']/1024,0,',',' ') ?> kB</small></p><?php endforeach; ?>
<?php if($t['stav']!=='uzavreno'):uk_form_start('uk_priloha_nahrat',$t,true); ?><label>Přidat přílohu<input type="file" name="priloha" required accept=".pdf,.jpg,.jpeg,.png,.webp,.txt"></label><small>PDF, obrázek nebo text, nejvýše 20 MB.</small><button>Nahrát</button></form><?php endif; ?></section></div>
