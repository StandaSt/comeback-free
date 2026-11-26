<?php
declare(strict_types=1);
/* Vytváří QR přímo na serveru; tajný odkaz se neposílá žádné externí službě. */

/** PNG lze vložit do MIME e-mailu jako CID bez veřejného souboru s přihlašovacím odkazem. */
function cb_email_qr_png(string $url): string
{
    require_once __DIR__.'/../../../vendor/autoload.php';
    $options=new \chillerlan\QRCode\QROptions(['outputType'=>\chillerlan\QRCode\QRCode::OUTPUT_IMAGE_PNG,
        'outputBase64'=>false,'scale'=>5,'quietzoneSize'=>4,'imageTransparent'=>false]);
    return (new \chillerlan\QRCode\QRCode($options))->render($url);
}
