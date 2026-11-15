<?php
/* Nacteni jednoho zadani, volitelne se zamkem v transakci volajiciho. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_ukol_nacist(mysqli $db,int $id,bool $zamek=false): ?array
{
    return uk_sql($db,'SELECT * FROM uk_zadani WHERE id=?'.($zamek?' FOR UPDATE':''),[$id])->get_result()->fetch_assoc();
}
