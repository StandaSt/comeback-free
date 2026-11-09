<?php
/* Co-Link: pouze čte dostupnost tabulky osobních připomínek, nikdy ji nevytváří. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';
/** Chybějící ruční migrace nesmí vyřadit běžné zprávy. */
function co_vyrizeni_pripraveno(): bool
{
    static $ready=null;
    return $ready??=count(co_rows("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='co_vyrizeni'"))>0;
}
