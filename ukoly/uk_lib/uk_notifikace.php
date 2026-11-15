<?php
/* Trvala fronta udalosti ukolu; transport zajistuje existujici spolecny odesilac. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
function uk_notifikace(mysqli $db,int $task,array $users,string $key,string $title,string $text,?int $event=null): void
{
    foreach(array_unique(array_map('intval',$users)) as $user)if($user>0)
        uk_sql($db,'INSERT IGNORE INTO uk_upozorneni(klic,uzivatel,zadani,udalost,nadpis,obsah) VALUES(?,?,?,?,?,?)',[$key,$user,$task?:null,$event,$title,$text]);
}
