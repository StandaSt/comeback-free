<?php
/* Modulovy obal a vyber jedne povolene stranky; neprovadi pracovni operace. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_pripraveno.php';
require_once __DIR__.'/../uk_lib/uk_zobrazeni.php';
require_once __DIR__.'/../uk_lib/uk_prava.php';
$db=db();$user=(int)($_SESSION['cb_user']['id_user']??0);
?>
<section class="pp ukoly_content" data-module="ukoly" data-page="<?= h($ukPage) ?>">
<header class="pp_header"><h1><?= h($ukPageTitle) ?></h1></header>
<div class="uk-workspace">
<?php $flash=$_SESSION['uk_flash']??null;unset($_SESSION['uk_flash']);if($flash): ?><p role="status" class="uk-alert<?= $flash['ok']?' uk-success':'' ?>"><?= h($flash['text']) ?></p><?php endif; ?>
<?php if(!uk_pripraveno($db)): ?><div class="uk-panel"><h2>Úkoly a požadavky</h2><p>Modul čeká na instalaci připravených SQL skriptů. Ostatní části IS fungují beze změny.</p></div>
<?php elseif(!uk_ma_pravo($db,$user,500)||!empty($_SESSION['cb_prebrani_prav'])): ?><p class="uk-alert">Pro práci s úkoly je nutné vlastní přihlášení a právo 500.</p>
<?php else:
$routes=['prehled'=>'uk_prehled','prehled_ukolu'=>'uk_prehled','ukoly_pro_me'=>'uk_prehled','me_pozadavky'=>'uk_prehled','nove_zadani'=>'uk_nove_zadani','detail'=>'uk_detail','kalendar'=>'uk_kalendar','sprava'=>'uk_sprava'];
require __DIR__.'/../uk_pages/'.($routes[$ukPage]??'uk_prehled').'.php';
endif; ?>
</div></section>
