<?php
declare(strict_types=1);
/* Co-Tým: nabídka instalačního QR je na výslovný pokyn uživatele vypnutá; původní vykreslení zůstává zachované. */
return;
require_once __DIR__ . '/../uk_lib/uk_tym_instalace.php';
$ukInstallUser = (int)($_SESSION['cb_user']['id_user'] ?? 0);
if ($ukInstallUser <= 0 || !empty($_SESSION['cb_prebrani_prav'])) return;
if (!function_exists('uk_tym_schema') || !uk_tym_schema(db())) return;
$ukInstalled = uk_tym_instalace_potvrzena(['typ' => 1, 'id' => $ukInstallUser]);
?>
<aside class="uk-install-menu" data-uk-install-menu data-status-url="<?= cb_blok_menu_h(cb_root_url('ukoly/uk_ajax/uk_tym_instalace.php')) ?>" data-qr-lib="<?= cb_blok_menu_h(cb_root_url('common/js/qrcode.min.js')) ?>">
  <div data-uk-install-offer<?= $ukInstalled ? ' hidden' : '' ?>>
    <a href="<?= cb_blok_menu_h(cb_root_url('ukoly/index.php?instalace=1')) ?>" target="_blank" rel="noopener"><span data-uk-install-qr data-url="<?= cb_blok_menu_h(cb_root_url('ukoly/index.php?instalace=1')) ?>" role="img" aria-label="QR kód pro instalaci Co-Týmu"></span>Nainstalujte si aplikaci do mobilu.</a>
    <small data-uk-install-status aria-live="polite"></small>
  </div>
  <a class="uk-install-another" href="<?= cb_blok_menu_h(cb_root_url('ukoly/index.php?instalace=1')) ?>" target="_blank" rel="noopener" data-uk-install-another<?= !$ukInstalled ? ' hidden' : '' ?>>Instalace na další telefon</a>
</aside>
