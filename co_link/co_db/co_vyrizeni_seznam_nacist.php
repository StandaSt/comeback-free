<?php
/* Co-Link: seznam osobních připomínek s obsahem dostupných zpráv pro aktuální osobu. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';
require_once __DIR__.'/../co_lib/co_pristup_sql.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
/** Parametr osoby vybírá vlastnictví, společná podmínka znovu ověřuje přístup k obsahu. */
function co_vyrizeni_seznam_nacist(int $user): array
{
    return co_rows('SELECT z.id,z.konverzace,z.rodic,z.text,z.vytvoreno,
        COALESCE('.cb_osoba_jmeno_sql('z.autor').',"Uživatel") jmeno
        FROM co_vyrizeni v JOIN co_zprava z ON z.id=v.zprava JOIN co_konverzace k ON k.id=z.konverzace
        WHERE v.uzivatel=? AND z.smazano IS NULL AND '.co_pristup_sql($user).' ORDER BY v.vytvoreno DESC,z.id DESC',[$user]);
}
