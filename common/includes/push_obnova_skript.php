<?php
declare(strict_types=1);
/* Zapojí obnovu push IS jen v prohlížeči, který má doklad dřívější registrace. */
require_once __DIR__.'/../lib/ochrana_crf.php';
require_once __DIR__.'/../lib/duveryhodne_zarizeni.php';
// Pouhá podoba cookie je jen podmínka pro start. Podpis i vlastníka nadále ověřuje API.
$cbPushCookie=(string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]??'');
if (!preg_match('/\Av[23]\.([1-9][0-9]*)\.([0-9]{1,15})\.[a-f0-9]{64}\z/iD',$cbPushCookie,$cbPushParts)
    || (int)$cbPushParts[2]<time()) return;
// Neprůhledná hodnota jen rozlišuje místní fronty hlášení. Oprávnění přístupu z ní nevzniká.
$cbPushStorage=defined('CB_VAPID_PRIVATE')&&CB_VAPID_PRIVATE!==''
    ?hash_hmac('sha256','cb-push-report-is:'.$cbPushParts[1],CB_VAPID_PRIVATE):'';
unset($cbPushCookie,$cbPushParts);
?>
<script src="<?= h(cb_public_url('js/push_obnova.js').'?v='.filemtime(__DIR__.'/../js/push_obnova.js')) ?>" data-url="<?= h(cb_root_url('index.php?cb_push_obnova=1')) ?>" data-root="<?= h(cb_root_url('')) ?>" data-vapid="<?= h(defined('CB_VAPID_PUBLIC')?(string)CB_VAPID_PUBLIC:'') ?>" data-crf="<?= h(cb_crf_token()) ?>" data-report-owner="<?= h($cbPushStorage) ?>" defer></script>
