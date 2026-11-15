<?php
/* Co-Tym: omezeny mesicni vyber internich ukolu do puvodniho kalendare, bez dedeni dohledu HR. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';

/** Pristup i volitelny filtr resitele se uplatni primo v SQL, nikoli dotazem pro kazdy ukol. */
function uk_tym_kalendar_nacist(mysqli $db,int $user,int $person,string $from,string $to): array
{
    return uk_sql($db,"SELECT z.* FROM uk_zadani z WHERE z.termin>=? AND z.termin<? AND z.stav<>'uzavreno'
        AND ((z.zadavatel_typ=1 AND z.zadavatel=?) OR EXISTS(SELECT 1 FROM uk_prideleni p JOIN uk_ucastnik u ON u.prideleni=p.id WHERE p.zadani=z.id AND u.uzivatel_typ=1 AND u.uzivatel=? AND u.odebran IS NULL))
        AND (?=0 OR (z.zadavatel_typ=1 AND z.zadavatel=?) OR EXISTS(SELECT 1 FROM uk_prideleni p JOIN uk_ucastnik u ON u.prideleni=p.id WHERE p.zadani=z.id AND u.uzivatel_typ=1 AND u.uzivatel=? AND u.odebran IS NULL))
        AND NOT EXISTS(SELECT 1 FROM uk_prideleni p JOIN uk_ucastnik u ON u.prideleni=p.id WHERE p.zadani=z.projekt_id AND u.uzivatel_typ=1 AND u.uzivatel=? AND u.odebran IS NOT NULL AND NOT EXISTS(SELECT 1 FROM uk_ucastnik n WHERE n.prideleni=p.id AND n.uzivatel_typ=1 AND n.uzivatel=? AND n.odebran IS NULL)) ORDER BY z.termin LIMIT 500",[$from,$to,$user,$user,$person,$person,$person,$user,$user])->get_result()->fetch_all(MYSQLI_ASSOC);
}
