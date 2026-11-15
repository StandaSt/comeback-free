<?php
/* Účel: Dotazy pro čtení, viditelnost a editaci změn IS, číselník modulů a HR autora; načtení souboru dotazy nespouští. */
declare(strict_types=1);

/** Stránka obsahuje jeden řádek navíc pro rozpoznání pokračování. */
function cb_db_verze_seznam(mysqli $db, int $strana, bool $spravce, bool $pripravena): array
{
    $offset = $strana * 50;
    // Před migrací mají dosavadní záznamy původní veřejný význam. Po migraci filtruje už SQL.
    $viditelnost = $pripravena ? 'v.zobrazit' : '1 AS zobrazit';
    $filtr = $pripravena && !$spravce ? ' WHERE v.zobrazit=1' : '';
    $stmt = $db->prepare('SELECT v.id, v.datum, v.poradi, v.typ, v.id_modul, v.obsah, ' . $viditelnost . ', m.modul
        FROM admin_verzovani v LEFT JOIN cis_moduly m ON m.id_modul=v.id_modul
        ' . $filtr . ' ORDER BY v.datum DESC, v.poradi DESC LIMIT 51 OFFSET ?');
    try {
        $stmt->bind_param('i', $offset);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}

/** Kontrola schématu dovolí bezpečně nasadit kód před ručním doplněním sloupce. */
function cb_db_verze_viditelnost_pripravena(mysqli $db): bool
{
    return $db->query("SHOW COLUMNS FROM admin_verzovani LIKE 'zobrazit'")->num_rows === 1;
}

/** Detail pro správu; volající řídí transakci a při zápisu vyžádá zámek řádku. */
function cb_db_verze_detail(mysqli $db, int $id, bool $zamknout = false): ?array
{
    $stmt = $db->prepare('SELECT v.id, v.datum, v.poradi, v.typ, v.id_modul, v.obsah, v.zobrazit,
        (SELECT m.modul FROM cis_moduly m WHERE m.id_modul=v.id_modul) AS modul
        FROM admin_verzovani v WHERE v.id=?' . ($zamknout ? ' FOR UPDATE' : ''));
    try {
        $stmt->bind_param('i', $id);
        $stmt->execute();
        return $stmt->get_result()->fetch_assoc();
    } finally { $stmt->close(); }
}

/** Změní pouze viditelnost jednoho existujícího záznamu. */
function cb_db_verze_viditelnost(mysqli $db, int $id, int $zobrazit): void
{
    $stmt = $db->prepare('UPDATE admin_verzovani SET zobrazit=? WHERE id=?');
    try {
        $stmt->bind_param('ii', $zobrazit, $id);
        $stmt->execute();
    } finally { $stmt->close(); }
}

/** Editace zachová původního autora i čas vytvoření; pořadí určuje aplikační vrstva. */
function cb_db_verze_upravit(mysqli $db, int $id, array $data, int $poradi): void
{
    $stmt = $db->prepare('UPDATE admin_verzovani SET datum=?, poradi=?, typ=?, id_modul=?, obsah=? WHERE id=?');
    try {
        $stmt->bind_param('siiisi', $data['datum'], $poradi, $data['typ'], $data['id_modul'], $data['obsah'], $id);
        $stmt->execute();
    } finally { $stmt->close(); }
}

/** Opakované odeslání stejného formuláře vrací již uloženou verzi. */
function cb_db_verze_pozadavek(mysqli $db, string $kod): ?array
{
    $stmt = $db->prepare('SELECT datum, poradi FROM admin_verzovani WHERE kod_pozadavku = ?');
    try {
        $stmt->bind_param('s', $kod);
        $stmt->execute();
        return $stmt->get_result()->fetch_assoc();
    } finally { $stmt->close(); }
}

/** Každý den se čísluje od jedničky; unikátní index chrání souběh. */
function cb_db_verze_dalsi_poradi(mysqli $db, string $datum): int
{
    $stmt = $db->prepare('SELECT COALESCE(MAX(poradi), 0) + 1 AS dalsi FROM admin_verzovani WHERE datum = ?');
    try {
        $stmt->bind_param('s', $datum);
        $stmt->execute();
        return (int)$stmt->get_result()->fetch_assoc()['dalsi'];
    } finally { $stmt->close(); }
}

/** Uloží jednu ručně napsanou změnu bez přepisování jejího textu. */
function cb_db_verze_vlozit(mysqli $db, string $datum, int $poradi, int $typ, ?int $modul, string $obsah, int $autor, string $cas, string $kod): void
{
    $stmt = $db->prepare('INSERT INTO admin_verzovani (datum, poradi, typ, id_modul, obsah, zadal, vytvoreno, kod_pozadavku) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    try {
        $stmt->bind_param('siiisiss', $datum, $poradi, $typ, $modul, $obsah, $autor, $cas, $kod);
        $stmt->execute();
    } finally { $stmt->close(); }
}

/** Editace dovolí zachovat i původní modul, který už není aktivní. */
function cb_db_verze_moduly(mysqli $db, ?int $puvodniModul = null): array
{
    $stmt = $db->prepare('SELECT id_modul, modul FROM cis_moduly WHERE aktivni=1 OR id_modul=? ORDER BY poradi,id_modul');
    try {
        $stmt->bind_param('i', $puvodniModul);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}

/** Autorem je skutečná HR osoba účtu, nikoliv ID převzaté z formuláře. */
function cb_db_verze_autor(mysqli $db, int $idUser): ?int
{
    $stmt = $db->prepare('SELECT id_person FROM hr_person WHERE id_user=? AND aktivni=1');
    try {
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        return count($rows) === 1 ? (int)$rows[0]['id_person'] : null;
    } finally { $stmt->close(); }
}
