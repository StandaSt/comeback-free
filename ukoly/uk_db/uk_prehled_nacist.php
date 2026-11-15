<?php
/* Lehky prehled bez tel zdrojovych e-mailu a priloh, s omezenym poctem radku. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_prehled_nacist(mysqli $db,string $search): array
{
    return uk_sql($db,"SELECT z.id,z.typ,z.nazev,z.zadavatel,z.odpovedny,z.resitel,z.stav,z.termin,z.soukrome,z.zdroj_typ,JSON_OBJECT('account',JSON_EXTRACT(z.zdroj_data,'$.account')) zdroj_data FROM uk_zadani z WHERE (?='' OR z.nazev LIKE ?) ORDER BY z.stav='uzavreno',z.termin IS NULL,z.termin,z.id DESC LIMIT 500",[$search,'%'.$search.'%'])->get_result()->fetch_all(MYSQLI_ASSOC);
}
