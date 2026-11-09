<?php
/* Účel: Dotazy pro změny IS, číselník modulů a určení zadávající HR osoby; načtení souboru dotazy nespouští. */
declare(strict_types=1);

/** Stránka obsahuje jeden řádek navíc pro rozpoznání pokračování. */
function cb_db_verze_seznam(mysqli $db, int $strana): array
{
    $offset = $strana * 50;
    $stmt = $db->prepare('SELECT v.id, v.datum, v.poradi, v.typ, v.id_modul, v.obsah, m.modul
        FROM admin_verzovani v LEFT JOIN cis_moduly m ON m.id_modul=v.id_modul
        ORDER BY v.datum DESC, v.poradi DESC LIMIT 51 OFFSET ?');
    try {
        $stmt->bind_param('i', $offset);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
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

/** Formulář i validace používají stejný číselník aktivních modulů. */
function cb_db_verze_moduly(mysqli $db): array
{
    return $db->query('SELECT id_modul, modul FROM cis_moduly WHERE aktivni=1 ORDER BY poradi,id_modul')->fetch_all(MYSQLI_ASSOC);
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
