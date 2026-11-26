<?php
/* Co-Tým: stránkování historie a příloh pouze v dostupných větvích úkolu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_detail_nacist.php';

/** Stejný rozsah viditelnosti platí pro záznamy i seznam příloh. */
function uk_tym_detail_obsah(mysqli $db, int $id, array $access, int $historyPage, int $filePage): array
{
    $params = [$id];
    $where = 'zadani=?';
    if (!$access['plny']) {
        $branches = array_keys($access['vetve']);
        $parts = [];
        if ($branches) {
            $parts[] = 'prideleni IN ('.implode(',', array_fill(0, count($branches), '?')).')';
            array_push($params, ...$branches);
        }
        if (uk_tym_obsah_viditelny($access, null)) $parts[] = 'prideleni IS NULL';
        $where .= ' AND ('.($parts ? implode(' OR ', $parts) : '0=1').')';
    }
    $historyOffset = ($historyPage-1)*50;
    $fileOffset = ($filePage-1)*25;
    $history = uk_sql($db, 'SELECT * FROM uk_historie WHERE '.$where.' ORDER BY id DESC LIMIT 51 OFFSET '.$historyOffset, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
    $files = uk_sql($db, 'SELECT id,nazev,velikost,prideleni FROM uk_priloha WHERE '.$where.' ORDER BY id DESC LIMIT 26 OFFSET '.$fileOffset, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
    return [
        'history'=>array_slice($history, 0, 50), 'moreHistory'=>count($history)>50,
        'files'=>array_slice($files, 0, 25), 'moreFiles'=>count($files)>25,
    ];
}
