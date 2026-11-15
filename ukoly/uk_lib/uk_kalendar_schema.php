<?php
/* Cte pripravenost rozsirenych udalosti; pred rucnim importem SQL zustava puvodni kalendar funkcni. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
function uk_kalendar_schema(mysqli $db): bool
{
    static $cache;$cache??=new WeakMap();
    if(!isset($cache[$db])){
        $tables=(int)uk_sql($db,"SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('uk_udalost_vyjimka','uk_udalost_reakce','uk_udalost_preference')")->get_result()->fetch_assoc()['n'];
        $columns=(int)uk_sql($db,"SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='uk_udalost' AND column_name IN ('opakovani','celodenni','predstih_minut','verze','zruseno')")->get_result()->fetch_assoc()['n'];
        $queue=(int)uk_sql($db,"SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='uk_upozorneni' AND column_name IN ('vyskyt','otisk')")->get_result()->fetch_assoc()['n'];
        $cache[$db]=$tables===3&&$columns===5&&$queue===2;
    }
    return $cache[$db];
}
