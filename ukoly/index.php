<?php
/* Co-Tým: samostatný vstup s krátkým instalačním krokem, rozlišením účtů a dokončením návratu z přihlášení IS. */
declare(strict_types=1);
require_once __DIR__.'/uk_lib/uk_tym_auth.php';
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: SAMEORIGIN');
// Token po prvnim otevreni zmizi z adresy a zustane pouze v serverove session.
foreach(['pozvanka'=>'uk_pozvanka','reset'=>'uk_reset'] as $key=>$sessionKey)if(isset($_GET[$key])){
    $token=(string)$_GET[$key];if(preg_match('/^[a-f0-9]{64}$/D',$token)){$_SESSION[$sessionKey]=$token;unset($_SESSION[$key==='pozvanka'?'uk_reset':'uk_pozvanka']);}
    header('Location: '.uk_tym_url(),true,303);exit;
}
$db=db_connect();$ready=uk_tym_schema($db);$actor=$ready?uk_tym_auth($db):null;
// Volba externího formuláře přežije chybu přihlášení, ale uživatel ji může výslovně zrušit.
if (in_array($_GET['vstup'] ?? '', ['externi', 'vyber'], true)) $_SESSION['uk_vstup'] = (string)$_GET['vstup'];
if ($actor && $actor['typ'] === 1) unset($_SESSION['cb_login_target_app']);
?>
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="theme-color" content="#263c35"><meta name="apple-mobile-web-app-capable" content="yes"><title>Co-Tým</title><link rel="manifest" href="uk_manifest.json"><link rel="apple-touch-icon" href="uk_ikona_192.png"><link rel="icon" href="uk_ikona.svg" type="image/svg+xml"><link rel="stylesheet" href="style/uk_tym.css?v=<?= filemtime(__DIR__.'/style/uk_tym.css') ?>"><script src="uk_js/uk_tym.js?v=<?= filemtime(__DIR__.'/uk_js/uk_tym.js') ?>" defer></script><script src="uk_js/uk_tym_instalace.js?v=<?= filemtime(__DIR__.'/uk_js/uk_tym_instalace.js') ?>" defer></script></head><body class="uk-tym-app"><main>
<?php if($ready)require __DIR__.'/uk_includes/uk_tym_instalace_pruvodce.php'; ?>
<div data-uk-install-content>
<?php if(!$ready): ?><div class="uk-tym"><div class="uk-tym-empty"><h1>Co-Tým</h1><p>Aplikace se připravuje.</p></div></div><?php else:require __DIR__.'/uk_includes/uk_tym_obsah.php';endif; ?>
</div>
</main></body></html>
