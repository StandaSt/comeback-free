<?php
/* Co-Link: čte pouze vlastní označení zpráv, ke kterým má osoba stále přístup. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';
require_once __DIR__.'/../co_lib/co_pristup_sql.php';
/** Stejná přístupová podmínka jako konverzace brání úniku po změně členství nebo HR. */
function co_vyrizeni_id_nacist(int $user): array
{
    return co_rows('SELECT z.id FROM co_vyrizeni v JOIN co_zprava z ON z.id=v.zprava
        JOIN co_konverzace k ON k.id=z.konverzace
        WHERE v.uzivatel=? AND z.smazano IS NULL AND '.co_pristup_sql($user).' ORDER BY v.vytvoreno DESC,z.id DESC',[$user]);
}
