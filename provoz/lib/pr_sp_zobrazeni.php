<?php
// Formátuje provozní dny a počty a skládá přehled receptur pro Spotřebu surovin.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/format.php';
require_once __DIR__.'/pr_sp_klasifikace.php';

/** Zkratka dne doplňuje datum; pro osu grafu stačí den a měsíc. */
function pr_sp_zobraz_datum(string|DateTimeInterface $date, bool $short = false): string
{
    $day = is_string($date) ? new DateTimeImmutable($date, new DateTimeZone('Europe/Prague')) : $date;
    $weekdays = ['po', 'út', 'st', 'čt', 'pá', 'so', 'ne'];
    return $weekdays[(int)$day->format('N') - 1].' '.($short ? $day->format('j. n.') : cb_format('d', $day));
}

/** Celé kusy jsou bez desetinných míst, skutečné zlomky jako polovina pizzy zůstávají čitelné. */
function pr_sp_zobraz_pocet(float $value): string
{
    return rtrim(rtrim(cb_format('n', $value), '0'), ',');
}

/** Jeden řádek platí pro celé období, kdy se těsto ani sýr výrobku nemění. */
function pr_sp_zobraz_receptury(array $recipes, array $resources, string $today): array
{
    $byProduct = [];
    foreach ($recipes as $row) {
        $resource = $resources[(int)$row['id_surovina']];
        $isDough = $resource['jednotka'] === 'ks';
        // Nulový záznam u ostatních velikostí těsta do přehledu nepatří. Nula u sýra je platná receptura.
        if ($isDough && (float)$row['mnozstvi'] === 0.0) {
            continue;
        }
        $weight = $isDough ? $resource['hmotnost_kusu_g'] : $row['mnozstvi'];
        $row['column'] = $isDough ? 'dough' : 'cheese';
        $row['label'] = $weight === null ? $resource['nazev'] : rtrim(rtrim(number_format((float)$weight, 3, ',', ' '), '0'), ',').' g';
        $byProduct[(int)$row['id_vyrobek']][] = $row;
    }

    $display = [];
    foreach ($byProduct as $product => $versions) {
        // Předěly tvoří začátky a první dny po skončení verzí, i když se sýr a těsto měnily v různých dnech.
        $boundaries = [];
        foreach ($versions as $version) {
            $boundaries[$version['platnost_od']] = true;
            if (!empty($version['platnost_do'])) {
                $nextDay = (new DateTimeImmutable($version['platnost_do']))->modify('+1 day')->format('Y-m-d');
                $boundaries[$nextDay] = true;
            }
        }
        $starts = array_keys($boundaries);
        sort($starts, SORT_STRING);
        foreach ($starts as $index => $from) {
            $to = isset($starts[$index + 1])
                ? (new DateTimeImmutable($starts[$index + 1]))->modify('-1 day')->format('Y-m-d')
                : null;
            if ($to !== null && $to < $today) {
                continue;
            }
            $ingredients = ['dough' => [], 'cheese' => []];
            foreach ($versions as $version) {
                if (pr_sp_plati($version, $from)) {
                    $ingredients[$version['column']][] = $version['label'];
                }
            }
            if ($ingredients['dough'] === [] && $ingredients['cheese'] === []) {
                continue;
            }
            $display[] = ['product' => $product, 'from' => $from, 'to' => $to,
                'dough' => implode(' / ', $ingredients['dough']),
                'cheese' => implode(' / ', $ingredients['cheese'])];
        }
    }
    return $display;
}
