<?php
/* Předá Web Push Co-Týmu společné službě a zachová e-mailovou náhradu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_pozvanka.php';
require_once __DIR__.'/../../common/notifikace/notifikace.php';

/** Každý ověřený příjemce má vlastní typ účtu a obsah bez soukromých údajů z úkolu. */
function uk_tym_dorucit(mysqli $db,array $a,array $job,array $devices): void
{
    if(($GLOBALS['PROSTREDI']??'')!=='SERVER')throw new RuntimeException('Transport je dostupný pouze na serveru.');
    $request = ['zdroj'=>'co_tym','druh'=>(string)$job['druh'],'aplikace'=>'co_tym',
        'prijemce'=>(int)$a['id'],'typ_prijemce'=>(int)$a['typ'],'klic'=>'uk:'.$job['id'],
        'vazba'=>(int)$job['id'],'vyprsi'=>time()+3600,'opakovat'=>false];
    $payload = ['body'=>$job['obsah'],'tag'=>'uk-'.$job['id'],'url'=>cb_notifikace_detail('co_tym',['id'=>(int)$job['zadani']])];
    $ok = false;
    if (!$devices) cb_notifikace_bez_pokusu($db, $request, 'Není uložen použitelný odběr.');
    foreach ($devices as $device) {
        $result = cb_notifikace_odeslat($db, $request, (int)$device['id'], $payload);
        if ($result['stav']==='ceka') throw new RuntimeException('Pokus Web Push právě zpracovává společná fronta.');
        $ok = $ok || $result['stav'] === 'prijato';
    }
    // Bez funkcniho push prijde obecne upozorneni emailem; zadny obsah komunikace se nerozesila.
    if(!$ok)uk_tym_mail((string)$a['email'],'Co-Tým — upozornění',$job['obsah']."\n\n".uk_tym_url_abs(['id'=>(int)$job['zadani']]),['user'=>(int)$a['id'],'typ'=>(int)$a['typ'],'vazba'=>(int)$job['id']]);
}
