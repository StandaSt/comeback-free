<?php
/* Casove serazena uplna historie jednoho autorizovaneho zadani. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_historii_nacist(mysqli $db,int $id): array{return uk_sql($db,'SELECT * FROM uk_historie WHERE zadani=? ORDER BY id',[$id])->get_result()->fetch_all(MYSQLI_ASSOC);}
