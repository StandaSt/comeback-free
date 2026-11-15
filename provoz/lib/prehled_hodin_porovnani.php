<?php
declare(strict_types=1);
/* Účel: Pouze čte hodiny IS a importovaných Google reportů ve stejném rozsahu jako Přehled hodin a skládá rozdíly po osobách a dnech včetně součtů zobrazených nesrovnalostí. */
require_once __DIR__ . '/prehled_smen_data.php';

// Nespárované osoby se neslučují podle podobnosti jména; chybějící záznam zůstává odlišný od nuly.
function ps_hodiny_porovnani_model(array $isRows, array $googleRows, array $filters): array
{
    $people = [];
    foreach (['is' => $isRows, 'google' => $googleRows] as $source => $rows) {
        foreach ($rows as $row) {
            $name = cb_osoba_jmeno($row, true);
            if (($filters['cele_jmeno'] ?? '') !== '' && mb_stripos($name, $filters['cele_jmeno'], 0, 'UTF-8') === false) continue;
            if (($filters['slot'] ?? '') !== '' && (int)$row['slot'] !== (int)$filters['slot']) continue;
            $id = (int)($row['id_user'] ?? 0);
            // Identita bez pozice umožní v souhrnu započítat zaměstnance pouze jednou.
            $identityKey = $id > 0 ? 'u:' . $id : $source . ':n:' . mb_strtolower($name, 'UTF-8');
            $personKey = $identityKey . '|s:' . (int)$row['slot'];
            if (!isset($people[$personKey])) {
                $people[$personKey] = ['identity' => $identityKey, 'name' => $name, 'slot' => (int)$row['slot'], 'unmatched' => $id <= 0,
                    'is' => 0.0, 'google' => 0.0, 'items' => [], 'differences' => []];
            }
            $person = &$people[$personKey];
            $person[$source] += (float)$row['odpracovano'];
            $key = $row['datum_reportu'] . '|p:' . (int)$row['id_pob'];
            if (!isset($person['items'][$key])) {
                $person['items'][$key] = ['date' => $row['datum_reportu'], 'branch' => $row['pobocka'],
                    'is' => [], 'google' => [], 'is_hours' => 0.0, 'google_hours' => 0.0];
            }
            $person['items'][$key][$source][] = $row;
            $person['items'][$key][$source . '_hours'] += (float)$row['odpracovano'];
            unset($person);
        }
    }
    // Porovnáváme i jednotlivé intervaly: stejný měsíční součet nesmí skrýt opačné rozdíly nebo jiné přestávky.
    $fingerprint = static function (array $rows): array {
        $values = array_map(static fn(array $row): string => implode('|', [
            (string)$row['smena_od'], (string)$row['smena_do'],
            number_format((float)$row['pauza'], 4, '.', ''), number_format((float)$row['odpracovano'], 4, '.', '')
        ]), $rows);
        sort($values, SORT_STRING);
        return $values;
    };
    $out = ['people' => [], 'is' => 0.0, 'google' => 0.0, 'different_items' => 0];
    foreach ($people as $person) {
        $out['is'] += $person['is'];
        $out['google'] += $person['google'];
        ksort($person['items'], SORT_NATURAL);
        // Detail sčítá jen zobrazené rozdílné dny, nikoli celý měsíční součet osoby.
        $person['detail_is_hours'] = $person['detail_google_hours'] = $person['detail_difference'] = 0.0;
        foreach ($person['items'] as $item) {
            if ($fingerprint($item['is']) === $fingerprint($item['google'])) continue;
            $item['difference'] = $item['is_hours'] - $item['google_hours'];
            $item['reason'] = $item['is'] === [] ? 'Pouze Google' : ($item['google'] === [] ? 'Pouze IS' :
                (abs($item['difference']) >= 0.005 ? 'Rozdílné zadání' : 'Rozdílné časy nebo přestávky'));
            $person['differences'][] = $item;
            $person['detail_is_hours'] += $item['is_hours'];
            $person['detail_google_hours'] += $item['google_hours'];
            $person['detail_difference'] += $item['difference'];
            $out['different_items']++;
        }
        unset($person['items']);
        if ($person['differences'] !== []) $out['people'][] = $person;
    }
    usort($out['people'], static fn(array $a, array $b): int => [mb_strtolower($a['name'], 'UTF-8'), $a['slot']]
        <=> [mb_strtolower($b['name'], 'UTF-8'), $b['slot']]);
    return $out;
}

// Oba zdroje procházejí stejnou autorizací jako stávající přehled; tato cesta neobsahuje žádné zápisy ani import.
function ps_hodiny_porovnani_nacti(mysqli $db, int $viewerId, array $state): array
{
    $scope = cb_reporty_pristup_nacti($db, $viewerId);
    $from = sprintf('%04d-%02d-01', $state['selectedYear'], $state['selectedMonth']);
    $to = (new DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
    $sources = [];
    foreach ([false, true] as $google) {
        $reports = $google ? 'reporty' : 'reporty_is';
        $persons = $google ? 'reporty_osoby' : 'reporty_is_osoby';
        $sql = 'SELECT r.datum_reportu,r.id_pob, p.nazev AS pobocka,ro.id_user,ro.slot,
            COALESCE(NULLIF(ou.jmeno,""),ro.jmeno) AS jmeno,
            COALESCE(NULLIF(ou.prijmeni,""),ro.prijmeni) AS prijmeni,ou.druhe_jmeno,ou.titul_za,
            ro.smena_od,ro.smena_do,ro.pauza,ro.odpracovano
            FROM ' . $reports . ' r JOIN ' . $persons . ' ro ON ro.id_reportu=r.id_reportu
            LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=ro.id_user
            JOIN pobocka p ON p.id_pob=r.id_pob
            WHERE r.platny=1 AND r.datum_reportu BETWEEN ? AND ? AND ' . cb_reporty_hodiny_sql($scope)
            . ($google ? ' AND r.zdroj=1' : '') . ' ORDER BY r.datum_reportu,r.id_pob,ro.smena_od,ro.smena_do';
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ss', $from, $to);
        $stmt->execute();
        $sources[$google ? 'google' : 'is'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
    return ps_hodiny_porovnani_model($sources['is'], $sources['google'], $state['filters'])
        + ['is_rows' => count($sources['is']), 'google_rows' => count($sources['google'])];
}
