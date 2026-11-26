<?php
/* Co-Link spravuje vlastní odběry a při obnově měří ověření zařízení; registrace IS je čtecí. */
declare(strict_types=1);
require_once __DIR__ . '/co_chyba.php';
require_once __DIR__ . '/co_cookie.php';
require_once __DIR__ . '/co_transakce.php';
require_once __DIR__ . '/../co_db/co_audit_vlozit.php';
require_once __DIR__ . '/../co_db/co_sprava_zarizeni_db.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
require_once __DIR__.'/../../common/lib/push_obnova.php';
require_once __DIR__.'/../../common/lib/push_obnova_dohled.php';

/** Ověřené připojení z API zůstane stejné; zámek chrání výměnu vlastní verze odběru. */
function co_zarizeni_push_obnovit(int $id, array $data, int $user): array
{
    return co_transakce(static function() use ($id,$data,$user): array {
        $device=cb_push_obnova_zamknout(static fn()=>co_sprava_zarizeni_audit_nacist($id,$user));
        if (!$device || $device['zruseno']!==null) co_chyba('Zařízení není dostupné.',401);
        return cb_push_obnova_vyrid(db(),'co_link',$user,$id,$data);
    });
}

/** Odpoved obsahuje stejne udaje i oznaceni aktualniho zarizeni jako dosavadni API. */
function co_zarizeni_seznam(int $user, int $current): array
{
    return ['zarizeni' => co_sprava_zarizeni_nacist($user), 'aktualni' => $current];
}

/** Audit potvrzuje jen skutečně odvolané vlastní zařízení ve stejné transakci. */
function co_zarizeni_odvolat(int $user, int $id): void
{
    co_transakce(static function() use ($user,$id): void {
        $device=co_sprava_zarizeni_audit_nacist($id,$user);
        if (!$device || $device['zruseno']!==null) return;
        co_sprava_zarizeni_odvolat($id, $user);
        cb_zarizeni_udalost(db(),'co_link',$user,1,$id,'pripojeni_odvolano','Uživatel odvolal pouze připojení Co-Linku.',$user);
        co_audit($user, 'zarizeni_odvolano', $id, ['zarizeni'=>$id,'cil'=>$device['nazev']]);
    });
}

/** Po zneplatneni zarizeni odstrani jeho prihlasovaci cookie stejnym zpusobem. */
function co_zarizeni_odhlasit(int $id, int $user): void
{
    co_transakce(static function() use ($user,$id): void {
        $device=co_sprava_zarizeni_audit_nacist($id,$user);
        if (!$device || $device['zruseno']!==null) return;
        co_sprava_zarizeni_odhlasit($id);
        cb_zarizeni_udalost(db(),'co_link',$user,1,$id,'pripojeni_odhlaseno','Uživatel odhlásil pouze Co-Link.',$user);
        co_audit($user,'zarizeni_odhlaseno',$id,['zarizeni'=>$id,'cil'=>$device['nazev']]);
    });
    co_cookie('', time() - 3600);
}

/** Původní i nový klient používají stejnou kontrolu poskytovatele a klíčů, včetně Google služby Chromia. */
function co_zarizeni_push_ulozit(int $id, array $d, int $user): void
{
    cb_push_obnova_validace($d);
    $endpoint = (string)($d['endpoint'] ?? '');
    $keys = (array)($d['keys'] ?? []);
    co_transakce(static function() use ($id,$endpoint,$keys,$user): void {
        $device=co_sprava_zarizeni_audit_nacist($id,$user);
        if (!$device || $device['zruseno']!==null) co_chyba('Zařízení není dostupné.',401);
        if ($device['endpoint']===$endpoint && $device['klic_public']===$keys['p256dh'] && $device['klic_auth']===$keys['auth']) return;
        cb_zarizeni_push_uloz(db(),'co_link',$user,1,$id,['endpoint'=>$endpoint,'keys'=>$keys]);
        cb_zarizeni_opravneni(db(),'co_link',$user,1,$id,(string)($d['permission']??'granted'));
        // Endpointy ani klíče nikdy nepatří do auditu; evidujeme jen změnu stavu.
        co_audit($user,'push_povolen',$id,['zarizeni'=>$id,'cil'=>$device['nazev'],'pole'=>'Upozornění na zařízení','puvodni'=>empty($device['endpoint'])?'Vypnuto':'Zapnuto','nova'=>'Zapnuto']);
    });
}
