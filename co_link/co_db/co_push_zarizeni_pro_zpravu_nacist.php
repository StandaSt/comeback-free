<?php
/* Co-Link vybírá pouze vlastní aktivní připojení s odděleným odběrem, bez zásahu do registrace IS. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_rows.php';

/** Pristup a aktivni osoba se overuji nasledne; puvodni vyber zarizeni zustava zachovan. */
function co_push_zarizeni_pro_zpravu_nacist(int $user, int $cid): array
{
    return co_rows('SELECT d.id,d.uzivatel FROM co_zarizeni d WHERE d.uzivatel<>? AND d.zruseno IS NULL AND (d.pc_hash IS NULL OR d.platnost_do>NOW()) AND EXISTS(SELECT 1 FROM zarizeni_push_odber p WHERE p.aplikace=\'co_link\' AND p.id_zarizeni=d.id AND p.stav=\'aktivni\')
            AND NOT EXISTS(SELECT 1 FROM co_volba v WHERE v.konverzace=? AND v.uzivatel=d.uzivatel AND v.ztiseno=1)', [$user, $cid]);
}
