<?php
/* Co-Link: vlastní připojení a jeho aktivita; historické odběry ani registraci IS nepřepisuje. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_rows.php';

/** Zachova rozdil mezi trvale pripojenym telefonem a casove omezenym PC. */
function co_sprava_zarizeni_nacist(int $user): array
{
    return co_rows('SELECT id,nazev,vytvoreno,naposledy,CASE WHEN pc_hash IS NULL THEN NULL ELSE platnost_do END platnost_do FROM co_zarizeni WHERE uzivatel=? AND zruseno IS NULL AND (pc_hash IS NULL OR platnost_do>NOW()) ORDER BY id DESC', [$user]);
}

/** Cizi zarizeni nelze odvolat; puvodni filtr vlastnika je soucasti UPDATE. */
function co_sprava_zarizeni_odvolat(int $id, int $user): void
{
    co_sql('UPDATE co_zarizeni SET zruseno=NOW() WHERE id=? AND uzivatel=? AND zruseno IS NULL', [$id, $user])->close();
}

/** Aktualni zarizeni uz overila identita HTTP vstupu. */
function co_sprava_zarizeni_odhlasit(int $id): void
{
    co_sql('UPDATE co_zarizeni SET zruseno=NOW() WHERE id=? AND zruseno IS NULL', [$id])->close();
}

/** Sluzba pred ulozenim overi adresu endpointu i format obou klicu. */
function co_sprava_zarizeni_push_ulozit(int $id, string $endpoint, array $keys): void
{
    // Zachované interní rozhraní rovněž ukládá jen novou verzi vlastního odběru.
    require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
    $owner=co_rows('SELECT uzivatel FROM co_zarizeni WHERE id=? AND zruseno IS NULL',[$id])[0]??[];
    if(!$owner)throw new RuntimeException('Připojení Co-Linku není dostupné.');
    cb_zarizeni_push_uloz(db(),'co_link',(int)$owner['uzivatel'],1,$id,['endpoint'=>$endpoint,'keys'=>$keys]);
}

/** HTTP vstup obnovi aktivitu az po uspechu puvodne obslouzeneho POST pozadavku. */
function co_zarizeni_aktivitu_obnovit(int $id): void
{
    co_sql('UPDATE co_zarizeni SET naposledy=NOW() WHERE id=?', [$id])->close();
}

/** Ověřený vlastník a zámek drží změnu zařízení a audit pohromadě, nevrací žádný token. */
function co_sprava_zarizeni_audit_nacist(int $id, int $user): array
{
    $device=co_rows('SELECT id,nazev,zruseno,endpoint,klic_public,klic_auth FROM co_zarizeni WHERE id=? AND uzivatel=? FOR UPDATE',[$id,$user])[0]??[];
    if($device){
        require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
        $sub=cb_zarizeni_push_nacti(db(),'co_link',$id);
        foreach(['endpoint','klic_public','klic_auth'] as $field)$device[$field]=$sub[$field]??null;
    }
    return $device;
}
