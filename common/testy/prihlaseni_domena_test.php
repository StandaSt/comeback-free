<?php
declare(strict_types=1);
/* Ověřuje skutečný výstup registrace pro obě domény a lokální podadresář; bez DB, SMTP a push. */
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');

// Použij skutečné URL helpery místo zjednodušených adaptérů paměťových testů.
$appSource = str_replace(['cb_root_url(', 'cb_public_url('], ['auth_domena_root_url(', 'auth_domena_public_url('], file_get_contents(__DIR__.'/../lib/app.php'));
$temporary = tmpfile();
fwrite($temporary, $appSource);
auth_test_functions(stream_get_meta_data($temporary)['uri'], ['auth_domena_root_url', 'auth_domena_public_url']);
fclose($temporary);
$source = file_get_contents(__DIR__.'/../mobil/mobil_registrace.php');
$start = strpos($source, '$token=is_string($_GET');
if ($start === false) throw new RuntimeException('Nelze najít vstup skutečné registrační stránky.');
$template = str_replace(['cb_root_url(', 'cb_public_url('], ['auth_domena_root_url(', 'auth_domena_public_url('], substr($source, $start));
$checks = 0;

/** Selhání pojmenuje pravidlo; fiktivní token se nevypisuje. */
function domena_over(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** Vykreslí produkční šablonu s platným pokusem pouze z paměti, bez jejího bootstrapu. */
function domena_vystup(string $template): string
{
    $_GET = ['t'=>str_repeat('c', 64)];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try { eval($template); return ob_get_contents(); }
    finally { ob_end_clean(); }
}

foreach ([['SERVER','comebacks.cz',''], ['SERVER','www.comebacks.cz',''], ['LOCAL','localhost:8097','/comeback']] as [$environment,$host,$base]) {
    $GLOBALS['PROSTREDI'] = $environment;
    $GLOBALS['BASE_PATH'] = $base;
    $_SERVER['HTTP_HOST'] = $host;
    $html = domena_vystup($template);
    domena_over(str_contains($html, 'id="btnPair"'), 'Platný pokus musí vykreslit skutečné dokončení registrace.');
    preg_match('~endpoint=("[^"\r\n]*")~', $html, $match);
    $endpoint = json_decode($match[1] ?? 'null', true);
    $expected = $base.'/common/mobil/mobil_registrace.php?t='.str_repeat('c',64);
    domena_over($endpoint === $expected, 'Odesílání musí zůstat na originu stránky a zachovat lokální podadresář.');
    domena_over(str_contains($html, 'href="'.h($expected.'&manifest=1').'"'), 'Manifest musí používat stejný origin a tentýž pokus.');
    domena_over(str_contains($html, "mode:'same-origin',credentials:'same-origin'"), 'Prohlížeč nesmí odeslat registraci na jiný origin.');
}

// Kontrolní reprodukce potvrzuje, že test zachytí původní absolutní adresu bez www.
$GLOBALS['PROSTREDI'] = 'SERVER';
$GLOBALS['BASE_PATH'] = '';
$_SERVER['HTTP_HOST'] = 'www.comebacks.cz';
$legacy = str_replace("\$self=auth_domena_root_url('common/mobil/mobil_registrace.php');", "\$self=auth_domena_public_url('mobil/mobil_registrace.php');", $template);
$legacyHtml = domena_vystup($legacy);
domena_over(str_contains($legacyHtml, 'endpoint="https://comebacks.cz/common/mobil/mobil_registrace.php?'), 'Kontrolní reprodukce musí zachytit původní přechod z www na jiný origin.');
echo 'OK: '.$checks.' kontrol domény a skutečné registrační šablony, bez DB/SMTP/push.'.PHP_EOL;
