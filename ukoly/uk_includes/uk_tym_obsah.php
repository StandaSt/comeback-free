<?php
/* Co-Tym: spolecny obsah aplikace a IS; vyzva k mobilnim notifikacim patri jen do samostatne aplikace. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_zobrazeni.php';
$flash=$_SESSION['uk_tym_flash']??null;unset($_SESSION['uk_tym_flash']);
?>
<div class="uk-tym" data-uk-tym data-endpoint="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_zarizeni.php')) ?>" data-renew="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_push_obnova.php')) ?>" data-csrf="<?= h(cb_crf_token()) ?>" data-vapid="<?= h(defined('CB_VAPID_PUBLIC')?CB_VAPID_PUBLIC:'') ?>" data-sw="<?= h(cb_root_url('ukoly/uk_sw.js')) ?>">
<?php if($actor): ?><header class="uk-tym-head"><a class="uk-tym-brand" href="<?= h(uk_tym_url()) ?>">Co-Tým</a><nav><a href="<?= h(uk_tym_url()) ?>">Nástěnka</a><?php if(!empty($actor['prava']['zaklada_ukoly'])): ?><a href="<?= h(uk_tym_url(['page'=>'nove'])) ?>">+ Nové zadání</a><?php endif; ?><?php if(!empty($actor['prava']['zve_lidi'])): ?><a href="<?= h(uk_tym_url(['page'=>'lide'])) ?>">Lidé</a><?php endif; ?><?php require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';if(uk_tym_spravce($db,$actor)): ?><a href="<?= h(uk_tym_url(['page'=>'nastaveni'])) ?>">Nastavení</a><?php endif; ?></nav><span class="uk-tym-user"><?= h($actor['jmeno']) ?></span><?php if($actor['typ']===2):uk_tym_form('odhlasit'); ?><button>Odhlásit</button></form><?php endif; ?></header><?php endif; ?>
<?php if($flash): ?><p class="uk-tym-flash <?= $flash['ok']?'is-ok':'is-error' ?>" role="status"><?= h($flash['text']) ?></p><?php endif; ?>
<?php if(!$actor):require __DIR__.'/../uk_pages/uk_tym_prihlaseni.php';else: ?>
<?php if(!uk_tym_v_is()): ?>
<aside class="uk-tym-notifications" data-uk-tym-notify hidden><span>Pro upozornění na úkoly povolte prosím přijímání notifikací.</span><button type="button" data-uk-tym-enable>Povolit</button><button type="button" data-uk-tym-later>Později</button><small data-uk-tym-notify-result></small></aside>
<?php endif; ?>
<?php
try{
    $page=(string)($_GET['page']??'');
    if((int)($_GET['id']??0)>0)require __DIR__.'/../uk_pages/uk_tym_detail.php';
    elseif($page==='nove')require __DIR__.'/../uk_pages/uk_tym_nove.php';
    elseif($page==='lide')require __DIR__.'/../uk_pages/uk_tym_lide.php';
    elseif($page==='nastaveni')require __DIR__.'/../uk_pages/uk_tym_nastaveni.php';
    else require __DIR__.'/../uk_pages/uk_tym_nastenka.php';
}catch(DomainException $e){echo '<p class="uk-tym-flash is-error" role="alert">'.h($e->getMessage()).'</p>';}
?>
<?php endif; ?></div>
