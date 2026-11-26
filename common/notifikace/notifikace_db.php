<?php
declare(strict_types=1);
/* Ukládá společné požadavky, cíle a jednotlivé pokusy. Registrace a odběry pouze čte. */
require_once __DIR__.'/../lib/zarizeni_historie.php';

/** Vrátí výsledek připraveného čtecího dotazu bez otevřeného statementu. */
function cb_notifikace_radky(mysqli $db, string $sql, array $params = []): array
{
    $stmt = cb_zarizeni_sql($db, $sql, $params);
    try {
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally {
        $stmt->close();
    }
}

/** Jediný klíč události a jedinečný cíl dovolují bezpečně převzít i rozpracovaný modulový požadavek. */
function cb_notifikace_zalozit(mysqli $db, array $n, int $device, ?string $envelope): int
{
    cb_zarizeni_sql($db, 'INSERT INTO cb_notifikace (zdroj,druh,klic,id_zdroje,vyprsi)
        VALUES (?,?,?,?,FROM_UNIXTIME(?)) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
        [$n['zdroj'], $n['druh'], hash('sha256', $n['klic']), $n['vazba'] ?? null, $n['vyprsi']])->close();
    $id = (int)$db->insert_id;
    cb_zarizeni_sql($db, 'INSERT INTO cb_notifikace_doruceni (notifikace,aplikace,prijemce,typ_prijemce,zarizeni,obalka)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',
        [$id, $n['aplikace'], $n['prijemce'], $n['typ_prijemce'] ?? 1, $device, $envelope])->close();
    return (int)$db->insert_id;
}

/** Čas platnosti i stav se čtou až pod zámkem doručení. */
function cb_notifikace_cil(mysqli $db, int $id): ?array
{
    return cb_notifikace_radky($db, 'SELECT d.*,n.zdroj,n.druh,n.id_zdroje,UNIX_TIMESTAMP(n.vyprsi) vyprsi,
        COALESCE(UNIX_TIMESTAMP(d.dalsi_pokus),0) splatnost
        FROM cb_notifikace_doruceni d JOIN cb_notifikace n ON n.id=d.notifikace WHERE d.id=?', [$id])[0] ?? null;
}

/** Historie zařízení a výsledek pokusu vzniknou v jedné transakci, aby je dohled mohl propojit přes ID. */
function cb_notifikace_vysledek(mysqli $db, array $row, int $attempt, ?int $sub, array $result, string $state, ?int $delay, bool $info = false): void
{
    $db->begin_transaction();
    try {
        $history = null;
        if ($result['stav'] === 'prijato' || $result['http'] !== null) {
            $history = cb_zarizeni_push_vysledek($db, $row['aplikace'], (int)$row['prijemce'], (int)$row['typ_prijemce'],
                (int)$row['zarizeni'], $result['stav'] === 'prijato', $result['http'], $result['duvod'], $sub);
        }
        cb_zarizeni_sql($db, 'UPDATE cb_notifikace_pokus SET stav=?,http=?,duvod=?,historie=? WHERE id=?',
            [$result['stav'], $result['http'], cb_zarizeni_bezpecny_duvod($result['duvod']), $history, $attempt])->close();
        $keep = in_array($state, ['ceka','ceka_na_odber'], true) ? 1 : 0;
        cb_zarizeni_sql($db, 'UPDATE cb_notifikace_doruceni SET stav=?,dalsi_pokus=FROM_UNIXTIME(?),
            posledni_odber=?,obalka=IF(?=1,obalka,NULL) WHERE id=?',
            [$state, $delay === null ? null : time()+$delay, $sub, $keep, (int)$row['id']])->close();
        // Moduly ukazují potvrzené přijetí i po opakování. Jednou přijatý souhrn už pozdější chyby nesníží.
        if ($state === 'prijato' && $info) {
            cb_zarizeni_sql($db, 'UPDATE admin_info_user SET odeslano=COALESCE(odeslano,NOW()) WHERE id_admin_info=? AND id_user=?',
                [(int)$row['id_zdroje'],(int)$row['prijemce']])->close();
        } elseif ($state === 'prijato' && $row['zdroj'] === 'smeny') {
            cb_zarizeni_sql($db, "UPDATE smeny_oznameni SET push_stav='odeslano',push_dalsi_pokus=NULL
                WHERE id_smeny_oznameni=? AND nahrazeno IS NULL", [(int)$row['id_zdroje']])->close();
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
