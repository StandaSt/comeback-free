<?php
/* Co-Link: přidá osobní označení zprávy; opakování zachová původní datum označení. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_sql.php';
/** Volající ověřuje přístup a vlastní transakci; druhá osoba své označení neovlivní. */
function co_vyrizeni_vlozit(int $user,int $id): void
{
    co_sql('INSERT IGNORE INTO co_vyrizeni(uzivatel,zprava) VALUES(?,?)',[$user,$id])->close();
}
