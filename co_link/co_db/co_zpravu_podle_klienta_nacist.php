<?php
/* Co-Link: jednim SELECT vyhleda drive ulozenou zpravu autora podle klientem vytvoreneho ID. */
declare(strict_types=1);
require_once __DIR__ . '/../co_lib/co_rows.php';

/** Zámek u přeposlání čte aktuální stav po čekání na cílový soukromý chat. */
function co_zpravu_podle_klienta_nacist(int $user, string $client, bool $lock=false): array
{
    return co_rows('SELECT id,konverzace FROM co_zprava WHERE autor=? AND klient_id=?'.($lock?' FOR UPDATE':''),[$user,$client]);
}
