<?php
/* Co-Link: jednim DELETE odebere konkretni clenstvi bez mazani zprav a historie. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_sql.php';

/** Volajici sluzba musi predem overit zakladatele a zamknout konverzaci. */
function co_skupina_clena_odebrat(int $id, int $member): void
{
    co_sql('DELETE FROM co_clen WHERE konverzace=? AND uzivatel=?', [$id, $member])->close();
}
