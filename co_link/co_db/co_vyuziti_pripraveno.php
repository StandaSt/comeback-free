<?php
/* Co-Link: čte dostupnost tří tabulek otevření a aktivity; evidence příjemců není potřeba. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';

/** Částečně spuštěná ruční migrace nesmí zapnout neúplnou evidenci. */
function co_vyuziti_pripraveno(): ?string
{
    static $checked=false, $since=null;
    if (!$checked) {
        $checked=true;
        $tables=co_rows("SELECT COUNT(*) pocet FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('co_vyuziti_start','co_vyuziti_navsteva','co_vyuziti_den')");
        if ((int)$tables[0]['pocet']===3) $since=co_rows('SELECT spusteno FROM co_vyuziti_start WHERE id=1')[0]['spusteno']??null;
    }
    return $since;
}
