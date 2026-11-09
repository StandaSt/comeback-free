<?php
/* Co-Link: jedním UPSERT uchová každý den skutečné aktivity i při několikadenním otevření stejné aplikace. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_sql.php';

/** Den určuje server; příchozí zprávy a automatický polling jej samy nevytvářejí. */
function co_vyuziti_den_ulozit(int $user): void
{
    co_sql('INSERT INTO co_vyuziti_den(uzivatel,den) VALUES(?,CURDATE()) ON DUPLICATE KEY UPDATE den=VALUES(den)',[$user])->close();
}
