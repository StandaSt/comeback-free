<?php
declare(strict_types=1);

/* Právo 223 rozšiřuje pobočkový rozsah Provozu a HR na vlastní firmu.
 * Nenahrazuje práva ke stránkám a akcím ani pracovní zařazení zapisovaných osob.
 * Rozsah funguje i bez vstupu do Provozu; HR má vlastní vstupní právo.
 */
require_once __DIR__ . '/../db/db_prava.php';

/** Vrátí vlastní firmu držitele aktivního práva, jinak nulu; převzatá práva používají svůj snímek. */
function cb_pobocky_223_firma(mysqli $db, int $idUser): int
{
    if ($idUser <= 0) return 0;
    $profile = cb_prebrani_prav_profil($idUser);
    if ($profile !== null) {
        return (int)($profile['prava_stav'][223] ?? 0) === 1 && isset($profile['prava'][223])
            ? (int)$profile['id_firma'] : 0;
    }
    if ((int)($_SESSION['cb_user']['id_user'] ?? 0) === $idUser && isset($_SESSION['prava_stav'], $_SESSION['prava'])) {
        $states = $_SESSION['prava_stav'];
        $rights = $_SESSION['prava'];
    } else {
        // Při přípravě cizího profilu se nikdy nepoužijí práva přihlášeného správce.
        $data = cb_db_prava_cti($db, $idUser);
        $states = $data['prava_stav'];
        $rights = $data['prava'];
    }
    // Vypnutá kontrola práva nesmí otevřít všechny pobočky všem uživatelům.
    if ((int)($states[223] ?? 0) !== 1 || !isset($rights[223])) return 0;
    // V cyklech archivu opakovaně ověřujeme práva, ale firmu osoby načteme jen jednou za požadavek.
    static $firms;
    $firms ??= new WeakMap();
    $cached = $firms[$db] ?? [];
    if (array_key_exists($idUser, $cached)) return $cached[$idUser];
    $stmt = $db->prepare('SELECT id_firma FROM hr_person WHERE id_user=? AND aktivni=1');
    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $firm = count($rows) === 1 ? (int)$rows[0]['id_firma'] : 0;
    $cached[$idUser] = $firm;
    $firms[$db] = $cached;
    return $firm;
}

/** SQL větev pro existující kontroly poboček; alias musí pocházet z kódu, nikoliv ze vstupu. */
function cb_pobocky_223_sql(mysqli $db, int $idUser, string $alias = 'p', bool $pouzeOmezit = false): string
{
    if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $alias) !== 1) {
        throw new InvalidArgumentException('Neplatný alias pobočky.');
    }
    $firm = cb_pobocky_223_firma($db, $idUser);
    // Souhrny bez původního pobočkového filtru potřebují jen hranici firmy držitele 223.
    return $firm > 0 ? $alias . '.id_firma=' . $firm : ($pouzeOmezit ? '1=1' : '0=1');
}

/** Stejnou hranici firmy používá výběr i zápis; neaktivní pobočku nelze nově otevřít. */
function cb_pobocky_223_ma_pobocku(mysqli $db, int $idUser, int $idPob): bool
{
    $firm = cb_pobocky_223_firma($db, $idUser);
    if ($firm <= 0 || $idPob <= 0) return false;
    $stmt = $db->prepare('SELECT 1 FROM pobocka WHERE id_pob=? AND id_firma=? AND aktivni=1');
    $stmt->bind_param('ii', $idPob, $firm);
    $stmt->execute();
    $allowed = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    return $allowed;
}
