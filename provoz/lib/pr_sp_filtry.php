<?php
// Validace období, čísel a pobočky; veškeré datumy představují místní provozní dny.
declare(strict_types=1);

/** Přijme pouze skutečné kalendářní datum bez normalizace neplatného dne. */
function pr_sp_datum(mixed $value): string
{
    if (!is_string($value)) { throw new InvalidArgumentException('Zadejte platné datum.'); }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Prague'));
    if (!$date || $date->format('Y-m-d') !== $value) { throw new InvalidArgumentException('Zadejte platné datum.'); }
    return $value;
}

/** Čísla formuláře mají pevné meze; NaN, pole a záporné zásoby nesmějí ovlivnit návrh. */
function pr_sp_cislo(mixed $value, float $min, float $max, string $label): float
{
    if (!is_scalar($value) || !is_numeric(str_replace(',', '.', (string)$value))) {
        throw new InvalidArgumentException($label . ': zadejte číslo.');
    }
    $number = (float)str_replace(',', '.', (string)$value);
    if (!is_finite($number) || $number < $min || $number > $max) {
        throw new InvalidArgumentException($label . ': hodnota je mimo povolený rozsah.');
    }
    return $number;
}

/** Období je omezené jedním rokem, výběr pobočky nikdy nerozšiřuje oprávnění. */
function pr_sp_filtry(array $input, array $branches, ?DateTimeImmutable $today = null): array
{
    $today ??= new DateTimeImmutable('today', new DateTimeZone('Europe/Prague'));
    $branch = (int)pr_sp_cislo($input['sp_pob'] ?? array_key_first($branches) ?? 0, 1, PHP_INT_MAX, 'Pobočka');
    pr_sp_over_pobocku($branches, $branch);
    $mode = $input['sp_rezim'] ?? 'predikce';
    $period = $input['sp_obdobi'] ?? 'tyden';
    if (!in_array($mode, ['historie', 'predikce'], true) || !in_array($period, ['tyden', 'mesic', 'rok'], true)) {
        throw new InvalidArgumentException('Neplatný režim nebo období.');
    }
    $anchor = new DateTimeImmutable(pr_sp_datum($input['sp_datum'] ?? $today->modify('last monday')->format('Y-m-d')));
    $from = match ($period) {
        'rok' => $anchor->setDate((int)$anchor->format('Y'), 1, 1),
        'mesic' => $anchor->modify('first day of this month'),
        default => $anchor->modify('monday this week'),
    };
    $to = match ($period) { 'rok' => $from->modify('+1 year'), 'mesic' => $from->modify('+1 month'), default => $from->modify('+7 days') };
    if ((int)$from->format('Y') < 2020 || $from > $today->modify('+1 year')) { throw new InvalidArgumentException('Období je mimo dostupný rozsah.'); }
    return ['branch' => $branch, 'mode' => $mode, 'period' => $period, 'anchor' => $anchor->format('Y-m-d'),
        'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
}
