<?php
declare(strict_types=1);
/* Co-Tým: čtecí stav a potvrzení spuštění mobilní aplikace podle účtu; trvalá evidence patří mimo veřejný web do data/. */

/** Oddělení interní a externí identity zabrání záměně stejných čísel účtů. */
function uk_tym_instalace_soubor(array $actor): string
{
    $type = (int)($actor['typ'] ?? 0);
    $id = (int)($actor['id'] ?? 0);
    if (!in_array($type, [1, 2], true) || $id <= 0) throw new DomainException('Neplatný účet.');
    return dirname(__DIR__, 3) . '/data/co_tym/instalace/' . $type . '_' . $id . '.json';
}

/** Potvrzení znamená skutečné spuštění z ikony, nikoli pouhé zavření nabídky či povolení push. */
function uk_tym_instalace_potvrzena(array $actor): bool
{
    $path = uk_tym_instalace_soubor($actor);
    if (!is_file($path)) return false;
    $stream = fopen($path, 'rb');
    if ($stream === false) throw new RuntimeException('Nelze načíst stav instalace Co-Týmu.');
    try {
        if (!flock($stream, LOCK_SH)) throw new RuntimeException('Nelze načíst stav instalace Co-Týmu.');
        $text = stream_get_contents($stream);
        if ($text === false) throw new RuntimeException('Nelze načíst stav instalace Co-Týmu.');
    } finally { fclose($stream); }
    $data = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
    return !empty($data['spusteno_z_ikony']);
}

/** Opakované otevření už potvrzené aplikace nevytváří další provozní záznamy. */
function uk_tym_instalace_potvrdit(array $actor): void
{
    if (uk_tym_instalace_potvrzena($actor)) return;
    $path = uk_tym_instalace_soubor($actor);
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Nelze uložit stav instalace Co-Týmu.');
    }
    $json = json_encode(['spusteno_z_ikony' => gmdate('c')], JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $json, LOCK_EX) === false) throw new RuntimeException('Nelze uložit stav instalace Co-Týmu.');
}
