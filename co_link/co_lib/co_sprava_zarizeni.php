<?php
/* Co-Link spravuje pouze vlastní připojení a verzované odběry; registrace telefonu IS je výhradně čtecí. */
declare(strict_types=1);
require_once __DIR__ . '/co_chyba.php';
require_once __DIR__ . '/co_cookie.php';
require_once __DIR__ . '/co_transakce.php';
require_once __DIR__ . '/../co_db/co_audit_vlozit.php';
require_once __DIR__ . '/../co_db/co_sprava_zarizeni_db.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';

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

/** Zachova puvodni whitelist poskytovatelu; server nesmi prijmout libovolny cil push. */
function co_zarizeni_push_ulozit(int $id, array $d, int $user): void
{
    $endpoint = (string)($d['endpoint'] ?? '');
    $keys = (array)($d['keys'] ?? []);
    $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
    // Odmitnuti ciziho endpointu zabrani serverovym HTTP pozadavkum do vnitrni site.
    $allowed = $host === 'fcm.googleapis.com' || $host === 'updates.push.services.mozilla.com' || str_ends_with($host, '.push.services.mozilla.com') || str_ends_with($host, '.push.apple.com') || $host === 'web.push.apple.com' || str_ends_with($host, '.notify.windows.com');
    if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https' || !$allowed || strlen($endpoint) > 2048 || !preg_match('/^[A-Za-z0-9_-]{60,200}$/D', (string)($keys['p256dh'] ?? '')) || !preg_match('/^[A-Za-z0-9_-]{16,100}$/D', (string)($keys['auth'] ?? ''))) co_chyba('Nepodporovaný odběr upozornění.');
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
