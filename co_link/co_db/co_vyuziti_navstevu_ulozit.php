<?php
/* Co-Link: jedním UPSERT eviduje otevření a další aktivitu téže instance bez zdvojení při opakování požadavku. */
declare(strict_types=1);
require_once __DIR__.'/../co_lib/co_sql.php';

/** Složený klíč váže identifikátor k osobě i zařízení; klient neposílá rozhodné datum ani ID uživatele. */
function co_vyuziti_navstevu_ulozit(int $user,int $device,string $instance,string $platform,string $environment): void
{
    co_sql('INSERT INTO co_vyuziti_navsteva(uzivatel,zarizeni,instance,platforma,prostredi) VALUES(?,?,?,?,?)
        ON DUPLICATE KEY UPDATE naposledy=NOW()',[$user,$device,$instance,$platform,$environment])->close();
}
