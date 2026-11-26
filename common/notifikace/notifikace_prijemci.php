<?php
declare(strict_types=1);
/* Čte aktuální odběr konkrétního ověřeného připojení bez změny registrace nebo souhlasu. */

/** Stejné číselné ID v jiné aplikaci nebo u externího účtu nemůže vybrat cizí odběr. */
function cb_notifikace_odber(mysqli $db, array $row): ?array
{
    $app = $row['aplikace'];
    $identity = match ($app) {
        'is' => "JOIN push_zarizeni d ON d.id=o.id_zarizeni AND d.id_user=o.id_user
            AND d.aktivni=1 AND d.overeni_stav='potvrzena'",
        'co_link' => "JOIN co_zarizeni d ON d.id=o.id_zarizeni AND d.uzivatel=o.id_user
            AND d.zruseno IS NULL AND (d.pc_hash IS NULL OR d.platnost_do>NOW())",
        'co_tym' => 'JOIN uk_zarizeni d ON d.id=o.id_zarizeni AND d.uzivatel=o.id_user
            AND d.uzivatel_typ=o.user_typ AND d.zruseno IS NULL',
    };
    $subscription = cb_notifikace_radky($db, "SELECT o.id,o.endpoint,o.klic_public,o.klic_auth
        FROM zarizeni_push_odber o $identity WHERE o.aplikace=? AND o.id_zarizeni=?
        AND o.id_user=? AND o.user_typ=? AND o.stav='aktivni' ORDER BY o.id DESC LIMIT 1",
        [$app, (int)$row['zarizeni'], (int)$row['prijemce'], (int)$row['typ_prijemce']])[0] ?? null;
    // Zachováme kódování původních odběrů IS i samostatných aplikací při přechodu na stejný transport.
    return $subscription ? $subscription + ['encoding'=>$app==='is'?'aesgcm':'aes128gcm'] : null;
}
