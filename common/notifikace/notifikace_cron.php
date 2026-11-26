<?php
declare(strict_types=1);
/* CLI zpracování společné fronty Web Push a převzetí rozpracovaných záznamů Co-Linku. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!in_array('--server', $argv, true)) {
    fwrite(STDERR, "Použití: php notifikace_cron.php --server [--worker]\n");
    exit(2);
}
require_once __DIR__.'/../lib/app.php';
require_once __DIR__.'/../config/secrets.php';
require_once __DIR__.'/notifikace_fronta.php';
require_once __DIR__.'/../../co_link/co_lib/co_data.php';
require_once __DIR__.'/../../co_link/co_lib/co_push_davka.php';
$PROSTREDI = 'SERVER';
$legacyAt = 0;
do {
    // Původní záznamy jsou zdroj událostí. I jejich převzetí odesílá výhradně společnou cestou.
    if (time() >= $legacyAt) {
        $legacyAt = time()+30;
        try {
            if (co_pripraveno()) co_push_davka('https://comebacks.cz/co_link/');
        } catch (Throwable $error) {
            error_log('Převzetí fronty Co-Linku: '.get_class($error));
        }
    }
    cb_notifikace_davka(db());
    if (!in_array('--worker',$argv,true)) break;
    sleep(2);
} while (true);
