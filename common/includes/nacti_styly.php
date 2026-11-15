<?php
/*
 * Účel souboru: Vypíše CSS odkazy společné HTML kostry; Co-Tým má vlastní verzovaný odkaz místo neverzovaného importu.
 * Nacita take izolovane styly E-mailu pro jeho navigaci a PP.
 * Nacita globalni vzhled i styly jednotlivych modulu ve stejnem poradi jako dosud.
 * Mobilni hlavicka se nacita posledni, aby sjednotila uzky rezim i s E-mailem.
 * Tooltipy maji samostatny spolecny styl pouzitelny take v izolovanem Co-Linku.
 * Dvousloupcovy vyber sdili jednotny vzhled mezi moduly.
 */
declare(strict_types=1);
?>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($cbTitle) ?></title>
  <link rel="icon" type="image/png" href="<?= h($cbFavicon) ?>">
  <?php // Globalni styl aplikace. ?>
  <link rel="stylesheet" href="<?= h(cb_asset_url('style/global.css')) ?>">
  <?php // Stejny vzhled tooltipu sdili hlavni IS i samostatny komunikator. ?>
  <link rel="stylesheet" href="<?= h(cb_asset_url('style/tooltip.css')) ?>">
  <link rel="stylesheet" href="<?= h(cb_root_url('common/style/vyber_sloupce.css').'?v='.filemtime(__DIR__.'/../style/vyber_sloupce.css')) ?>">
  <?php // Globalni styl modalnich oken. ?>
  <link rel="stylesheet" href="<?= h(cb_asset_url('style/modal_alert.css')) ?>">
  <?php // Styl modulu Provoz. ?>
  <link rel="stylesheet" href="<?= h(cb_asset_url('style/provoz.css')) ?>">
  <?php // Styly modulu HR. ?>
  <link rel="stylesheet" href="<?= h($cbHrCssUrl) ?>">
  <?php // Styly modulu Smeny. ?>
  <link rel="stylesheet" href="<?= h($cbSmenyCssUrl) ?>">
  <?php // Styly modulu Ukoly. ?>
  <link rel="stylesheet" href="<?= h($cbUkolyCssUrl) ?>">
  <?php // Samostatná verze zabrání tomu, aby roční immutable cache držela původní vzhled Co-Týmu. ?>
  <link rel="stylesheet" href="<?= h(cb_root_url('ukoly/style/uk_tym.css').'?v='.filemtime(__DIR__.'/../../ukoly/style/uk_tym.css')) ?>">
  <?php // Styly modulu Helpdesk. ?>
  <link rel="stylesheet" href="<?= h($cbHelpdeskCssUrl) ?>">
  <?php // Styly modulu Administrace. ?>
  <link rel="stylesheet" href="<?= h($cbAdministraceCssUrl) ?>">
  <?php // Styl střízlivého loaderu uvnitř PP. ?>
  <link rel="stylesheet" href="<?= h($cbPageLoaderCssUrl) ?>">
  <link rel="stylesheet" href="<?= h(cb_root_url('email/email.css').'?v='.filemtime(__DIR__.'/../../email/email.css')) ?>">
  <?php // Kompaktni hlavicka meni pouze uzky prihlaseny IS; desktop zustava ve spolecnem stylu. ?>
  <link rel="stylesheet" href="<?= h(cb_public_url('style/hlavicka_mobil.css') . '?v=' . (string)filemtime(__DIR__ . '/../style/hlavicka_mobil.css')) ?>">
</head>
