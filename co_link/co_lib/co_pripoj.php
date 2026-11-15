<?php
/* Co-Link ověří vstup a zapíše pouze vlastní nové připojení; ověřenou registraci IS může jen číst. */
declare(strict_types=1);
require_once __DIR__ . '/co_chyba.php';
require_once __DIR__ . '/co_prava.php';
require_once __DIR__ . '/co_cookie.php';
require_once __DIR__ . '/../co_db/co_osobu_nacist.php';
require_once __DIR__ . '/../co_db/co_zarizeni_vlozit.php';
require_once __DIR__.'/../../common/lib/duveryhodne_zarizeni.php';

/** Samostatny nahodny token ma v DB pouze hash; ztracene zarizeni lze odvolat. */
function co_pripoj(int $user, string $name, ?string $pcHash = null): array
{
    if (!co_osoba($user) || !co_pravo($user,700)) co_chyba('Nemáte povolen vstup do Co-Linku.',403);
    $token = bin2hex(random_bytes(32));
    // Existujici NOT NULL sloupec zachovavame bez migrace; u telefonu se datum nepouziva pri overovani.
    $expiry=$pcHash===null?'9999-12-31 23:59:59':date('Y-m-d H:i:s',time()+12*3600);
    co_zarizeni_vlozit($user, hash('sha256',$token), $pcHash, mb_substr(trim($name) ?: 'Moje zařízení',0,100), $expiry);
    $device = (int)db()->insert_id;
    $registered=cb_duveryhodne_zarizeni_cookie_id(db(),$user);
    if($registered>0)co_sql('UPDATE co_zarizeni SET is_registrace=? WHERE id=?',[$registered,$device])->close();
    cb_zarizeni_udalost(db(),'co_link',$user,1,$device,'pripojeni_vytvoreno',$pcHash===null?'Telefon připojen vlastní jednorázovou pozvánkou.':'Připojení z ověřené session IS.',$user,$registered?:null);
    require_once __DIR__.'/co_cinnost.php';
    require_once __DIR__.'/../co_db/co_zarizeni_podle_tokenu_nacist.php';
    if (cb_cinnost_napojeni_pripraveno()) co_cinnost($user,'zarizeni_pripojeno',$device,[],CbCinnostIdentita::zNovehoCoLinku($token));
    co_cookie($token,$pcHash===null?time()+365*86400:0);
    return ['zarizeni'=>$device,'csrf'=>hash_hmac('sha256','co-link-csrf',$token)];
}
