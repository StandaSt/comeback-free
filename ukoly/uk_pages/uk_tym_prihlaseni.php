<?php
/* Co-Tým: jednoznačná volba účtu IS nebo externisty; heslo Co-Týmu patří pouze externímu účtu, pozvánka má přímý registrační formulář. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_pozvanka.php';
$invite=isset($_SESSION['uk_pozvanka'])?uk_tym_pozvanka_nacist($db,(string)$_SESSION['uk_pozvanka']):null;
$reset=!empty($_SESSION['uk_reset']);
$external = ($_SESSION['uk_vstup'] ?? '') === 'externi';
if($reset&&!uk_sql($db,"SELECT 1 FROM uk_token WHERE token_hash=? AND ucel='heslo' AND pouzito IS NULL AND platnost>NOW()",[hash('sha256',(string)$_SESSION['uk_reset'])])->get_result()->num_rows){unset($_SESSION['uk_reset']);$reset=false;$resetExpired=true;}
?>
<div class="uk-tym-login"><h1><?= $invite?'Vítejte v Co-Týmu':($reset?'Nové heslo':'Co-Tým') ?></h1>
<?php if(!empty($resetExpired)): ?><p role="alert">Odkaz pro nové heslo již není platný. Můžete si vyžádat nový.</p><?php endif; ?>
<?php if(isset($_SESSION['uk_pozvanka'])&&!$invite): ?><p role="alert">Pozvánka již není platná. Požádejte o novou.</p><?php unset($_SESSION['uk_pozvanka']);endif; ?>
<?php if (!$invite && !$reset && !$external): ?>
<p>Jaký účet používáte?</p>
<div class="uk-tym-login-choice"><a class="uk-tym-primary" href="<?= h(cb_root_url('ukoly/uk_vstup_is.php')) ?>">Přihlásit účtem IS</a><a href="<?= h(uk_tym_url(['vstup'=>'externi'])) ?>">Přihlásit jako externista</a></div>
<?php else: ?>
<p><?= $invite?'Vytvořte si účet pro tuto pozvánku.':($reset?'Zadejte nové heslo.':'Přihlášení externisty — použijte účet vytvořený z pozvánky.') ?></p>
<form class="uk-tym-form" method="post" action="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_auth.php')) ?>">
<input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="akce" value="<?= $invite?'registrace':($reset?'reset':'login') ?>">
<?php if($invite): ?><label>Jméno<input name="jmeno" required maxlength="160" autocomplete="name"></label><?php endif; ?>
<?php if(!$reset): ?><label>E-mail<input type="email" name="email" required maxlength="150" autocomplete="username" value="<?= h($invite['email']??'') ?>"<?= $invite?' readonly':'' ?>></label><?php endif; ?>
<label>Heslo<input type="password" name="heslo" required<?= $invite||$reset?' minlength="12"':'' ?> autocomplete="<?= $invite||$reset?'new-password':'current-password' ?>"></label>
<?php if($invite||$reset): ?><label>Heslo znovu<input type="password" name="heslo_znovu" minlength="12" required autocomplete="new-password"></label><?php endif; ?>
<button class="uk-tym-primary"><?= $invite?'Vytvořit účet':($reset?'Uložit nové heslo':'Přihlásit se') ?></button></form>
<?php if(!$invite&&!$reset): ?><details><summary>Zapomenuté heslo externisty</summary><form class="uk-tym-form" method="post" action="<?= h(cb_root_url('ukoly/uk_ajax/uk_tym_auth.php')) ?>"><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><input type="hidden" name="akce" value="reset_zadost"><label>E-mail<input type="email" name="email" required autocomplete="email"></label><button>Poslat odkaz</button></form></details><?php endif; ?>
<p><a href="<?= h(uk_tym_url(['vstup'=>'vyber'])) ?>">Zvolit jiný účet</a></p>
<?php endif; ?></div>
