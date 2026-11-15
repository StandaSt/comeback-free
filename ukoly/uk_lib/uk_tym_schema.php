<?php
/* Co-Tym: pouze overi rucne pripravenou verzi schematu; nikdy neprovadi migraci. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';

/** Jedna kontrola za pozadavek zachova stary modul az do dokonceni cele migrace. */
function uk_tym_schema(mysqli $db): bool
{
    static $cache; $cache??=new WeakMap();
    if(isset($cache[$db]))return $cache[$db];
    $r=uk_sql($db,"SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='uk_nastaveni' AND column_name='tym_verze'")->get_result()->fetch_assoc();
    return $cache[$db]=(int)$r['n']===1;
}
