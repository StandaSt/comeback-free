<?php
declare(strict_types=1);
/* Společný vstup pro odesílače. Obálku, platnost a výsledek obsluhuje stejná fronta i při okamžitém pokusu. */
require_once __DIR__.'/notifikace_fronta.php';

/** Modul předává účel a schválený obsah. Veškerý síťový a opakovací postup patří službě. */
function cb_notifikace_odeslat(mysqli $db, array $n, int $device, array $payload, bool $ihned = true): array
{
    cb_notifikace_parametry($n);
    if ($device <= 0) throw new InvalidArgumentException('Chybí zařízení pro oznámení.');
    if (!defined('CB_VAPID_PRIVATE') || CB_VAPID_PRIVATE==='') {
        cb_notifikace_bez_pokusu($db,$n,'Chybí konfigurace Web Push.',$device,ihned:$ihned);
        return ['stav'=>'neodeslano','http'=>null];
    }
    $payload = cb_notifikace_obalka($payload);
    $id = cb_notifikace_zalozit($db, $n, $device, cb_notifikace_sifra([
        'payload'=>$payload, 'opakovat'=>$n['opakovat'] ?? true, 'kontrola'=>$n['kontrola'] ?? null,
        'info'=>$n['info'] ?? false,
    ]));
    if ($ihned) return cb_notifikace_zpracovat($db, $id);
    cb_notifikace_po_commitu($db, $id);
    return ['stav'=>'ceka','http'=>null];
}

/** Zobrazí i požadavek, který se vůbec nedostal k poskytovateli. */
function cb_notifikace_bez_pokusu(mysqli $db, array $n, string $reason, int $device = 0, string $status = 'neodeslano', bool $ihned = true): void
{
    cb_notifikace_parametry($n);
    $result = ['stav'=>$status,'http'=>null,'duvod'=>$reason];
    $envelope = defined('CB_VAPID_PRIVATE') && CB_VAPID_PRIVATE!=='' ? cb_notifikace_sifra(['bez_pokusu'=>$result]) : null;
    $id = cb_notifikace_zalozit($db, $n, $device, $envelope);
    if ($ihned) cb_notifikace_zpracovat($db, $id, $result);
    else cb_notifikace_po_commitu($db, $id);
}

/** HelpDesk vloží doručení spolu s tiketem, síťový pokus uvolní až po jeho potvrzení. */
function cb_notifikace_po_commitu(mysqli $db, ?int $odlozit = null): void
{
    static $pending = [];
    if ($odlozit !== null) {
        $pending[$odlozit] = $odlozit;
        return;
    }
    $ids = $pending;
    $pending = [];
    foreach ($ids as $id) {
        try { cb_notifikace_zpracovat($db,$id); }
        catch (Throwable $error) { error_log('Fronta Web Push cíl '.$id.': '.get_class($error)); }
    }
}

/** Zpráva má pevný zdroj, typ příjemce a čas ukončení. */
function cb_notifikace_parametry(array $n): void
{
    if (!in_array($n['aplikace'] ?? '', ['is','co_link','co_tym'], true)
        || !preg_match('/\A[a-z_]{1,40}\z/D', $n['zdroj'] ?? '')
        || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $n['druh'] ?? '')
        || !in_array($n['typ_prijemce'] ?? 1, [1,2], true)
        || (int)($n['prijemce'] ?? 0) <= 0 || empty($n['klic']) || empty($n['vyprsi'])) {
        throw new InvalidArgumentException('Neúplný požadavek na notifikaci.');
    }
}
