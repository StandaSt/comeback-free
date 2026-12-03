<?php
declare(strict_types=1);
/* Validace a cisty plan verzovani zavozoveho kalendare. Minule a dnesni existujici
 * pravidlo se neprepisuje; plan respektuje budoucnost, mezery i soubeznou editaci. */
require_once __DIR__ . '/pr_sp_filtry.php';

/** Otisk cele pobocky zachyti take soubezne pridani pravidla do dosud prazdneho kalendare. */
function pr_sp_zavozy_otisk(array $rows): string
{
    return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
}

/** Identifikatory a pocty dnu nesmeji tichym pretypovanim prijmout desetinne cislo. */
function pr_sp_zavozy_int(mixed $value, int $min, int $max, string $label): int
{
    if (!is_scalar($value) || !preg_match('/^\d+$/D', (string)$value)) throw new InvalidArgumentException($label . ': zadejte celé číslo.');
    $number = pr_sp_cislo($value, $min, $max, $label);
    return (int)$number;
}

/** Vsechny udaje nove verze jsou explicitni; prazdne casove okno znamena nezadany cas. */
function pr_sp_zavozy_zmena(array $input, string $today): array
{
    $day = pr_sp_zavozy_int($input['day'] ?? '', 1, 7, 'Den objednání');
    $from = pr_sp_datum($input['effective'] ?? '');
    $to = ($input['until'] ?? '') === '' ? null : pr_sp_datum($input['until']);
    if ($from < $today || $from > (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) {
        throw new InvalidArgumentException('Platnost může začít nejdříve dnes a nejvýše rok dopředu.');
    }
    if ($to !== null && $to < $from) throw new InvalidArgumentException('Konec platnosti nesmí předcházet začátku.');
    $action = $input['action'] ?? 'nastavit';
    if (!in_array($action, ['nastavit', 'ukoncit'], true)) throw new InvalidArgumentException('Neplatná akce kalendáře.');
    $change = ['day' => $day, 'from' => $from, 'to' => $to, 'action' => $action];
    if ($action === 'ukoncit') return $change;
    $change['delay'] = pr_sp_zavozy_int($input['delay'] ?? '', 0, 14, 'Závoz za dnů');
    foreach (['time_from', 'time_to'] as $key) {
        $time = $input[$key] ?? '';
        if (!is_string($time) || ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time))) {
            throw new InvalidArgumentException('Čas závozu zadejte ve formátu HH:MM.');
        }
        $change[$key] = $time === '' ? null : $time . ':00';
    }
    if (($change['time_from'] === null) !== ($change['time_to'] === null)
        || ($change['time_from'] !== null && $change['time_from'] >= $change['time_to'])) {
        throw new InvalidArgumentException('Vyplňte celé časové okno závozu od–do v rámci jednoho dne, nebo oba časy ponechte prázdné.');
    }
    $change['usable'] = pr_sp_zavozy_int($input['usable'] ?? '', 0, 30, 'Použitelnost těsta od');
    $change['preferred'] = pr_sp_zavozy_int($input['preferred'] ?? '', 0, 30, 'Doporučené použití od');
    $change['max_age'] = pr_sp_zavozy_int($input['max_age'] ?? '', 1, 30, 'Nejvyšší stáří těsta');
    if ($change['usable'] > $change['preferred'] || $change['preferred'] > $change['max_age']) {
        throw new InvalidArgumentException('Doporučené použití musí navazovat na začátek použitelnosti a nepřekročit nejvyšší stáří těsta.');
    }
    return $change;
}

/** Uzavre jen dotcenou verzi. Nove pravidlo nikdy nesmi prepsat uz naplanovanou dalsi zmenu. */
function pr_sp_zavozy_plan(array $rows, array $change, string $today): array
{
    $versions = array_values(array_filter($rows, static fn($r) => (int)$r['den_objednani'] === $change['day']));
    usort($versions, static fn($a, $b) => strcmp($a['platnost_od'], $b['platnost_od']));
    $previous = null; $current = null; $same = null; $next = null;
    foreach ($versions as $row) {
        if ((!empty($row['platnost_do']) && $row['platnost_do'] < $row['platnost_od'])
            || ($previous !== null && (empty($previous['platnost_do']) || $previous['platnost_do'] >= $row['platnost_od']))) {
            throw new RuntimeException('Existující pravidla tohoto dne mají neplatnou nebo překrývající se platnost.');
        }
        $previous = $row;
        if ($row['platnost_od'] === $change['from']) $same = $row;
        elseif ($row['platnost_od'] < $change['from'] && (empty($row['platnost_do']) || $row['platnost_do'] >= $change['from'])) $current = $row;
        elseif ($row['platnost_od'] > $change['from'] && $next === null) $next = $row;
    }
    if ($change['from'] <= $today && ($current !== null || $same !== null || $change['action'] === 'ukoncit')) {
        throw new InvalidArgumentException('Existující pravidlo lze změnit nebo ukončit nejdříve od zítřka.');
    }
    $before = (new DateTimeImmutable($change['from']))->modify('-1 day')->format('Y-m-d');
    if ($change['action'] === 'ukoncit') {
        if ($same !== null || $current === null) throw new InvalidArgumentException('K tomuto datu není možné pravidlo ukončit. Vyberte den uvnitř existující platnosti.');
        return [['type' => 'close', 'id' => (int)$current['id_zavoz'], 'end' => $before]];
    }
    $end = $change['to'];
    if ($next !== null) {
        $limit = (new DateTimeImmutable($next['platnost_od']))->modify('-1 day')->format('Y-m-d');
        if ($end !== null && $end > $limit) throw new InvalidArgumentException('Konec platnosti zasahuje do již naplánovaného pravidla.');
        $end ??= $limit;
    }
    $operations = [];
    if ($current !== null) $operations[] = ['type' => 'close', 'id' => (int)$current['id_zavoz'], 'end' => $before];
    $operations[] = ['type' => $same === null ? 'insert' : 'update', 'id' => $same === null ? null : (int)$same['id_zavoz'], 'end' => $end];
    return $operations;
}

/** Pro editor i popisky se pouziva stejne poradi dnu jako v DB, pondeli=1. */
function pr_sp_zavozy_dny(): array
{
    return [1 => 'Pondělí', 2 => 'Úterý', 3 => 'Středa', 4 => 'Čtvrtek', 5 => 'Pátek', 6 => 'Sobota', 7 => 'Neděle'];
}
