<?php
/* Co-Tým: obal IS se standardní hlavičkou na PC; mobil ponechává vlastní navigaci společného obsahu. */
declare(strict_types=1);
$ukTymPage=(int)($_GET['id']??0)>0?'detail':(string)($_GET['page']??'prehled');
?>
<section class="pp ukoly_content" data-module="ukoly" data-page="<?= h($ukTymPage) ?>">
<header class="pp_header uk-tym-is-header"><h1><?= h($ukPageTitle) ?></h1></header>
<div class="uk-workspace">
<?php if(!$actor): ?>
<p class="uk-alert">Pro vstup do Co-Týmu je nutné vlastní přihlášení a právo 500.</p>
<?php else:require __DIR__.'/uk_tym_obsah.php';endif; ?>
</div>
</section>
