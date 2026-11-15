<?php
/* Odkaz na puvodni konverzaci jen pro osobu s aktualnim pravem a pristupem podle pravidel Co-Linku. */
declare(strict_types=1);
require_once __DIR__.'/uk_identita.php';
require_once __DIR__.'/../../co_link/co_lib/co_pristup_sql.php';
// Zadani nezaklada clenstvi; pouzijeme stejnou podminku jako seznam konverzaci a jejich obsah.
function uk_colink_pristup(mysqli $db,int $user,int $conversation): bool
{
    if($conversation<1||!uk_ma_pravo($db,$user,700))return false;
    return uk_sql($db,'SELECT 1 FROM co_konverzace k WHERE k.id=? AND '.co_pristup_sql($user),[$conversation])->get_result()->num_rows>0;
}
