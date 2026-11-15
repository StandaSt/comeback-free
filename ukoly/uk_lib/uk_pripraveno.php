<?php
/* Bezpecna kontrola rucni migrace; stary modul ani ostatni agendy se nemeni. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
function uk_pripraveno(mysqli $db): bool
{
    static $cache; $cache??=new WeakMap();
    if(isset($cache[$db]))return $cache[$db];
    $names=['uk_level','uk_level_role','uk_level_schopnost','uk_pravidlo','uk_nastaveni','uk_zadani','uk_nabidka','uk_historie','uk_priloha','uk_udalost','uk_udalost_ucastnik','uk_udalost_historie','uk_upozorneni','uk_preference','uk_sprava_historie'];
    $marks=implode(',',array_fill(0,count($names),'?'));
    return $cache[$db]=(int)uk_sql($db,"SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ($marks)",$names)->get_result()->fetch_assoc()['n']===count($names);
}
