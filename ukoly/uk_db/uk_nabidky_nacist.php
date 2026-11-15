<?php
/* Nabidky a reakce jednoho zadani, bez zmeny precteni. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
function uk_nabidky_nacist(mysqli $db,int $id): array{return uk_sql($db,'SELECT * FROM uk_nabidka WHERE zadani=?',[$id])->get_result()->fetch_all(MYSQLI_ASSOC);}
