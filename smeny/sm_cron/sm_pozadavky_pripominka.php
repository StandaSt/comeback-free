<?php
declare(strict_types=1);
/* Účel: Každou středu v 9:00 Europe/Prague připomene požadavky na příští týden s uzávěrkou z nastavení Směn.
 * CRON: 0 9 * * 3 /cesta/k/php /cesta/k/www/smeny/sm_cron/sm_pozadavky_pripominka.php
 * --nahled (také --dry-run) kdykoli pouze čte lokální DB; nic neukládá ani neodesílá.
 * Serverový plánovač musí používat český čas včetně letního času. HTTP vstup je zakázaný.
 */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/system.php';
require_once __DIR__.'/../../common/lib/hr_casova_platnost.php';
require_once __DIR__.'/../sm_lib/sm_pozadavky_pripominka.php';
$args=array_slice($argv,1);
if (array_diff($args,['--nahled','--dry-run'])) { fwrite(STDERR,"Použití: php sm_pozadavky_pripominka.php [--nahled|--dry-run]\n"); exit(2); }
$preview=$args!==[];
$PROSTREDI=$preview?'LOCAL':'SERVER';
$now=new DateTimeImmutable('now',new DateTimeZone('Europe/Prague'));
if (!$preview && $now->format('N H:i')!=='3 09:00') { echo "Mimo čas připomínky: středa 9:00 Europe/Prague.\n"; exit; }
$db=null;
try {
    $db=db();
    if ($preview) $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    $message=cb_smeny_pozadavky_pripominka_zprava($now,cb_smeny_uzaverka_nacti($db));
    $users=cb_smeny_pozadavky_pripominka_prijemci($db,$now->format('Y-m-d'));
    if ($preview) {
        $db->rollback();
        echo json_encode(['nahled'=>true,'pocet_prijemcu'=>count($users),'zprava'=>$message],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
    } else {
        $result=cb_smeny_pozadavky_pripominka_odeslat($users,$message);
        echo json_encode(['pocet_prijemcu'=>count($users),'otevreno'=>$message['otevreno'],'vysledek'=>$result],JSON_UNESCAPED_UNICODE).PHP_EOL;
        if ((int)($result['selhalo']??0)>0) exit(1);
    }
} catch (Throwable $e) {
    if ($preview && $db instanceof mysqli) $db->rollback();
    fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1);
}
