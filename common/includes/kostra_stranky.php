<?php
/*
 * Ucel souboru: Vykresli zakladni HTML kostru prihlasene aplikace.
 * Vsechna data a URL pripravuje common/lib/priprava_kostry_stranky.php.
 * Kompletni menu povolenych modulu je predem vykreslene stejnou cestou jako aktivni menu.
 * Trvalý obal PP odděluje společné info od vnitřního rozložení právě otevřeného modulu.
 */
declare(strict_types=1);
?>
<!doctype html>
<html lang="cs" data-theme-level="<?= h((string)$cbThemeLevel) ?>">
<?php require __DIR__ . '/nacti_styly.php'; ?>
<body class="cb-context--<?= h($cbVisualModule) ?>">
<main id="obal_main" class="obal_main cb-context--<?= h($cbVisualModule) ?>" data-obal-main="1">
<?php
// Vykresli viditelnou hlavicku aplikace.
require_once __DIR__ . '/hlavicka.php';

// Vykresli aktivni modul do hlavni pracovni plochy.
cb_modul_nacti($cbInitialModule);
?>
<?php // Navigace přesune PP do tohoto obalu; menu a dialogy zůstanou v hlavní kostře. ?>
<div class="cb_workspace" data-cb-workspace hidden>
    <div class="cb_system_info" data-cb-system-info hidden></div>
</div>
</main>
<?php
// Menu nesmí při přepnutí čekat na obsah modulu nebo aktualizaci Restie.
require_once __DIR__.'/../lib/menu_modulu.php';
cb_menu_modulu_sablony();
// Vypise konfiguraci pro prohlizec a vsechny spolecne skripty.
require __DIR__ . '/nacti_skripty.php';
?>
</body>
</html>
