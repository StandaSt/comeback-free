<?php
/* Co-Link: jednim SELECT nacte vsechna explicitni clenstvi vcetne neaktivnich osob. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_rows.php';
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';

/** Uplny seznam chrani pred nechtenym odebranim osob skrytych v aktivnim adresari. */
function co_skupina_cleny_nacist(int $id): array
{
    return co_rows('SELECT c.uzivatel id,COALESCE(' . cb_osoba_jmeno_sql('c.uzivatel') . ',"Neznámý uživatel") jmeno FROM co_clen c WHERE c.konverzace=? ORDER BY c.uzivatel', [$id]);
}
