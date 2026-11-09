<?php
/* Co-Link: odstraní pouze osobní označení zprávy aktuálního uživatele. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_sql.php';
/** Zpráva, přečtení i označení ostatních zůstávají zachované. */
function co_vyrizeni_odstranit(int $user,int $id): void
{
    co_sql('DELETE FROM co_vyrizeni WHERE uzivatel=? AND zprava=?',[$user,$id])->close();
}
