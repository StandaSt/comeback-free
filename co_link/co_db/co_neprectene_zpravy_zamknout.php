<?php
/* Co-Link: jedním SELECT zamkne dosud nepřečtené cizí zprávy celé konverzace včetně vláken. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_rows.php';

/** Bez stránkování a filtru rodiče; zámky chrání aktuální revize před souběžnou úpravou. */
function co_neprectene_zpravy_zamknout(int $user, int $cid): array
{
    return co_rows('SELECT z.id,z.autor,z.revize FROM co_zprava z
        WHERE z.konverzace=? AND z.autor<>? AND z.smazano IS NULL
        AND NOT EXISTS(SELECT 1 FROM co_precteni p WHERE p.zprava=z.id AND p.uzivatel=?)
        ORDER BY z.id FOR UPDATE', [$cid, $user, $user]);
}
