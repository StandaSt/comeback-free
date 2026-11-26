<?php
declare(strict_types=1);
/* Doklad pro obnovu konkrétního připojení Co-Týmu. Nikde se nepoužívá k přihlášení ani čtení úkolů. */

/** Podepsaný doklad se váže na vlastníka, typ účtu a odvolatelnou verzi externího účtu. */
function uk_tym_push_doklad_vydat(array $actor, int $device): void
{
    if (!defined('CB_VAPID_PRIVATE') || CB_VAPID_PRIVATE==='') return;
    $expires = time()+90*86400;
    $claim = implode('.',[$device,(int)$actor['typ'],(int)$actor['id'],(int)($actor['auth_verze']??0),$expires]);
    setcookie('uk_push_obnova', $claim.'.'.uk_tym_push_doklad_podpis($claim), [
        'expires'=>$expires,'path'=>cb_root_url('ukoly/uk_ajax/uk_tym_push_obnova.php'),
        'secure'=>!empty(session_get_cookie_params()['secure']),'httponly'=>true,'samesite'=>'Strict',
    ]);
}

/** Odlišná doména podpisu brání použití dokladu v libovolném jiném ověřovacím toku. */
function uk_tym_push_doklad_podpis(string $claim): string
{
    return hash_hmac('sha256','cb-co-tym-push-obnova:'.$claim,CB_VAPID_PRIVATE);
}

/** Čte pouze vlastní potvrzený doklad a odmítne jiný aktuálně přihlášený účet. */
function uk_tym_push_doklad_nacist(mysqli $db): ?array
{
    $raw=(string)($_COOKIE['uk_push_obnova']??'');
    if (!defined('CB_VAPID_PRIVATE') || CB_VAPID_PRIVATE==='' || !preg_match('/\A([1-9][0-9]{0,18})\.([12])\.([1-9][0-9]{0,18})\.([0-9]{1,10})\.([0-9]{10})\.([a-f0-9]{64})\z/D',$raw,$m)
        || (int)$m[5]<=time() || !hash_equals(uk_tym_push_doklad_podpis(substr($raw,0,-65)),$m[6])) return null;
    [$device,$type,$user,$version]=array_map('intval',array_slice($m,1,4));
    $current = !empty($_SESSION['login_ok']) ? ['typ'=>1,'id'=>(int)($_SESSION['cb_user']['id_user']??0)]
        : (isset($_SESSION['uk_externi']['id']) ? ['typ'=>2,'id'=>(int)$_SESSION['uk_externi']['id']] : null);
    if ($current && ($current['typ']!==$type || $current['id']!==$user)) return null;
    $actor = uk_tym_osoba($db,$type,$user);
    if (!$actor || (int)($actor['auth_verze']??0)!==$version) return null;
    return ['device'=>$device,'type'=>$type,'user'=>$user];
}
