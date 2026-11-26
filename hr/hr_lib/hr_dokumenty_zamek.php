<?php
declare(strict_types=1);

/* Účel: Zamyká práci s přílohami a umožní ověřit průběh jednorázového mazání. */

/** Zámek je společný pro všechny webové požadavky a plánované úlohy HR. */
function hr_dokumenty_cesta_zamku(): string
{
    return dirname(__DIR__, 2).'/common/tmp/hr_dokumenty_operace.lock';
}

/** Sdílenou práci pustí, výhradní zámek správci signalizuje běžící mazání. */
function hr_dokumenty_mazani_probiha(): bool
{
    $path = hr_dokumenty_cesta_zamku();
    clearstatcache(true, $path);
    $lock = is_file($path) ? @fopen($path, 'r') : false;
    if (!$lock) return false;
    $running = !flock($lock, LOCK_SH | LOCK_NB);
    fclose($lock);
    return $running;
}

/** Seznam obsahuje jen technické cesty ke zbylým souborům a je mimo webový kořen. */
function hr_dokumenty_kontrolni_seznam(): string
{
    return dirname(__DIR__, 3).'/data/tmp/hr_trvale_smazani_dokumentu_cesty.json';
}

/** Sdílený nebo výhradní zámek zůstane otevřený do konce operace. */
function hr_dokumenty_zamek(bool $mazani = false)
{
    $lock = @fopen(hr_dokumenty_cesta_zamku(), 'c');
    if (!$lock) throw new CbUserVisibleException('Zámek dokumentů HR nelze otevřít.');
    if (!flock($lock, ($mazani ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
        fclose($lock);
        throw new CbUserVisibleException($mazani
            ? 'Právě probíhá práce s dokumenty HR. Zkuste odstranění za chvíli.'
            : 'Právě probíhá trvalé odstranění příloh HR. Zkuste to za chvíli.');
    }
    $pending = hr_dokumenty_kontrolni_seznam();
    clearstatcache(true, $pending);
    if (!$mazani && is_file($pending)) {
        fclose($lock);
        throw new CbUserVisibleException('Odstranění příloh HR čeká na dokončení v Administraci.');
    }
    return $lock;
}
