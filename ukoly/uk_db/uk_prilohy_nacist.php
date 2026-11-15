<?php
/* Metadata priloh detailu bez fyzickych cest nebo obsahu souboru. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_prilohy_nacist(mysqli $db,int $id): array{return uk_sql($db,'SELECT id,nazev,velikost FROM uk_priloha WHERE zadani=? ORDER BY id',[$id])->get_result()->fetch_all(MYSQLI_ASSOC);}
