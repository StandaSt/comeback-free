<?php
declare(strict_types=1);
/* Cteni a transakcni zapis verzovaneho zavozoveho kalendare. Zapis se vola pouze
 * z explicitniho POSTu editoru; prazdny kalendar se nikdy nezaklada pri prohlizeni. */
require_once __DIR__ . '/../lib/pr_sp_zavozy.php';
require_once __DIR__ . '/../db/pr_sp_pristup.php';

/** Cte jen kalendar vybrane pobocky, vcetne historie potrebne pro kontrolu verzi. */
function pr_sp_zavozy_nacti(mysqli $db, int $branch, bool $lock = false): array
{
    $stmt = $db->prepare('SELECT * FROM pr_sp_zavozy WHERE id_pob=? ORDER BY platnost_od,id_zavoz' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('i', $branch); $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    return $rows;
}

/** Rozsah editace se znovu cte na serveru; role s automatickym MAIN maji pouze cteni Spotreby. */
function pr_sp_zavozy_over_pristup(mysqli $db, int $branch): void
{
    if (!pr_sp_muze_editovat()) throw new RuntimeException('Pro nastavení závozů potřebujete právo 224.', 403);
    $branches = pr_sp_pristup_nacti($db, (int)($_SESSION['cb_user']['id_user'] ?? 0));
    if (!isset($branches[$branch])) throw new RuntimeException('Kalendář lze měnit pouze u povolené pobočky.', 403);
}

/** Zamek pobocky serializuje take prvni zapis do prazdneho kalendare; otisk zabrani ztrate cizi zmeny. */
function pr_sp_zavozy_uloz(mysqli $db, int $branch, array $input, string $expected, string $today): void
{
    pr_sp_zavozy_over_pristup($db, $branch);
    $change = pr_sp_zavozy_zmena($input, $today);
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT id_pob FROM pobocka WHERE id_pob=? AND aktivni=1 FOR UPDATE');
        $stmt->bind_param('i', $branch); $stmt->execute();
        $exists = $stmt->get_result()->num_rows === 1; $stmt->close();
        if (!$exists) throw new RuntimeException('Pobočka již není aktivní.', 403);
        $rows = pr_sp_zavozy_nacti($db, $branch, true);
        if (!hash_equals(pr_sp_zavozy_otisk($rows), $expected)) throw new RuntimeException('Kalendář mezitím změnil jiný uživatel. Obnovte stránku.', 409);
        foreach (pr_sp_zavozy_plan($rows, $change, $today) as $operation) {
            if ($operation['type'] === 'close') {
                $stmt = $db->prepare('UPDATE pr_sp_zavozy SET platnost_do=? WHERE id_zavoz=? AND id_pob=?');
                $stmt->bind_param('sii', $operation['end'], $operation['id'], $branch);
            } elseif ($operation['type'] === 'update') {
                $stmt = $db->prepare('UPDATE pr_sp_zavozy SET posun_zavozu_dni=?,cas_zavozu_od=?,cas_zavozu_do=?,pouzitelne_od_dne=?,preferovane_od_dne=?,max_stari_dni=?,platnost_do=? WHERE id_zavoz=? AND id_pob=?');
                $stmt->bind_param('issiiisii', $change['delay'], $change['time_from'], $change['time_to'], $change['usable'], $change['preferred'], $change['max_age'], $operation['end'], $operation['id'], $branch);
            } else {
                $stmt = $db->prepare('INSERT INTO pr_sp_zavozy(id_pob,den_objednani,posun_zavozu_dni,cas_zavozu_od,cas_zavozu_do,pouzitelne_od_dne,preferovane_od_dne,max_stari_dni,platnost_od,platnost_do) VALUES(?,?,?,?,?,?,?,?,?,?)');
                $stmt->bind_param('iiissiiiss', $branch, $change['day'], $change['delay'], $change['time_from'], $change['time_to'], $change['usable'], $change['preferred'], $change['max_age'], $change['from'], $operation['end']);
            }
            $stmt->execute(); $stmt->close();
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}
