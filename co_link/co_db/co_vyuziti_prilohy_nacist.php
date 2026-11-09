<?php
/* Co-Link: jedním SELECT spočítá odeslané přílohy uživatele a jejich objem ve vybraném období. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_rows.php';

/** Rozpracované uploady se nepočítají; rozhoduje odeslání zprávy, ne zahájení uploadu. */
function co_vyuziti_prilohy_nacist(int $user,string $from,string $to): array
{
    return co_rows('SELECT COUNT(*) pocet,COALESCE(SUM(p.velikost),0) bajtu FROM co_priloha p
        JOIN co_zprava z ON z.id=p.zprava WHERE z.autor=? AND z.vytvoreno>=? AND z.vytvoreno<?',[$user,$from,$to])[0];
}
