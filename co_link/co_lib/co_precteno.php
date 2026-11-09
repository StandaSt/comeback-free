<?php
/* Co-Link: otevření konverzace potvrdí všechny její cizí zprávy včetně vláken v jedné transakci s auditem. */
declare(strict_types=1);
require_once __DIR__ . '/co_konverzace.php';
require_once __DIR__ . '/co_chyba.php';
require_once __DIR__ . '/co_audit_kontext.php';
require_once __DIR__ . '/co_transakce.php';
require_once __DIR__ . '/../co_db/co_neprectene_zpravy_zamknout.php';
require_once __DIR__ . '/../co_db/co_precteni_vlozit.php';
require_once __DIR__ . '/../co_db/co_prvni_precteni_nastavit.php';

/** Otevření platí pro celou historii; počet zpráv ani otevření jednotlivého vlákna nerozhodují. */
function co_precteno(int $user, int $cid): void
{
    $channel=co_konverzace($user, $cid);
    co_transakce(static function() use ($user, $cid, $channel): void {
        $audit=null;
        // Dotaz zamkne aktuální revize v pořadí ID, stejně jako úprava a původní potvrzování zpráv.
        foreach (co_neprectene_zpravy_zamknout($user, $cid) as $message) {
            if (co_precteni_vlozit((int)$message['id'], $user)) {
                // Jde o potvrzené první přečtení, nikoli pravidelné načítání seznamu zpráv.
                $audit ??= co_audit_kontext($user,$channel);
                co_audit($user,'zprava_prectena',(int)$message['id'],array_replace($audit,['cil'=>'Od '.co_audit_autora_nacist((int)$message['autor'])])+['zprava'=>(int)$message['id'],'autor'=>(int)$message['autor'],'revize'=>(int)$message['revize']]);
            }
            co_prvni_precteni_nastavit((int)$message['id']);
        }
    });
}
