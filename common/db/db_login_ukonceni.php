<?php
declare(strict_types=1);
// Trvalá evidence aktivity, posuvné platnosti a ukončení přihlášení; načtení souboru neprovádí dotaz.

/** Do ruční migrace zůstávají původní přihlašovací cesty použitelné. */
function cb_db_login_ukonceni_schema(mysqli $db): bool
{
    static $cache = [];
    $key = spl_object_id($db);
    if (!array_key_exists($key, $cache)) {
        $result = $db->query("SHOW COLUMNS FROM user_login WHERE Field IN ('platnost_do','ukonceno','duvod_ukonceni')");
        $cache[$key] = $result->num_rows === 3;
        $result->free();
    }
    return $cache[$key];
}

/** Platnost zapisuje jen při skutečném přihlášení, heartbeat ji neprodlužuje. */
function cb_db_login_platnost_ulozit(mysqli $db, int $user, int $login, string $until): void
{
    if (!cb_db_login_ukonceni_schema($db)) return;
    $stmt = $db->prepare('UPDATE user_login SET platnost_do=? WHERE id_login=? AND id_user=? AND akce=1 AND platnost_do IS NULL');
    $stmt->bind_param('sii', $until, $login, $user);
    $stmt->execute();
    $stmt->close();
}

/** Dodatečný sloupec umožní oddělit skutečnou aktivitu od technického kontaktu zařízení. */
function cb_db_login_aktivita_schema(mysqli $db): bool
{
    static $cache = [];
    $key = spl_object_id($db);
    if (!array_key_exists($key, $cache)) {
        $result = $db->query("SHOW COLUMNS FROM user_login LIKE 'posledni_aktivita'");
        $cache[$key] = $result->num_rows === 1;
        $result->free();
    }
    return $cache[$key];
}

/** Existující relaci naváže na poslední doloženou akci stejného loginu, nikoli na heartbeat. */
function cb_db_login_aktivita_nacist(mysqli $db, int $user, int $login): int
{
    $activity = cb_db_login_aktivita_schema($db) ? 'UNIX_TIMESTAMP(l.posledni_aktivita)' : 'NULL';
    $stmt = $db->prepare("SELECT GREATEST(UNIX_TIMESTAMP(l.kdy), COALESCE($activity,0),
        COALESCE((SELECT UNIX_TIMESTAMP(MAX(a.cas)) FROM user_akce_new a WHERE a.id_login=l.id_login AND a.id_user=l.id_user),0))
        FROM user_login l WHERE l.id_user=? AND l.id_login=? AND l.akce=1");
    $stmt->bind_param('ii', $user, $login);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return (int)($row[0] ?? 0);
}

/** Obnovuje šestihodinový limit jen po ověřené akci; heartbeat tuto funkci nikdy nevolá. */
function cb_db_login_aktivita_ulozit(mysqli $db, int $user, int $login, string $at, string $until): void
{
    if ($user <= 0 || $login <= 0 || !cb_db_login_ukonceni_schema($db)) return;
    $activity = cb_db_login_aktivita_schema($db) ? ', posledni_aktivita=?' : '';
    $stmt = $db->prepare("UPDATE user_login SET platnost_do=? $activity
        WHERE id_user=? AND id_login=? AND akce=1 AND duvod=2 AND ukonceno IS NULL");
    if ($activity !== '') $stmt->bind_param('ssii', $until, $at, $user, $login);
    else $stmt->bind_param('sii', $until, $user, $login);
    $stmt->execute();
    $stmt->close();
}

/** První doložený konec zůstává zachovaný; po expiraci má přednost uplynutí platnosti. */
function cb_db_login_ukonceni_ulozit(mysqli $db, int $user, int $login, string $reason, bool $allActive = false): void
{
    if ($user <= 0 || ($login <= 0 && !$allActive) || !cb_db_login_ukonceni_schema($db)) return;
    // Nula loginu se používá pouze při změně hesla pro všechny dosud aktivní relace osoby.
    $scope = $login > 0 ? 'id_login=?' : 'duvod=2';
    $stmt = $db->prepare("UPDATE user_login SET
        ukonceno=CASE WHEN platnost_do<=NOW() THEN platnost_do ELSE NOW() END,
        duvod_ukonceni=CASE WHEN platnost_do<=NOW() THEN 'timeout' ELSE ? END
        WHERE id_user=? AND akce=1 AND ukonceno IS NULL AND $scope");
    if ($login > 0) $stmt->bind_param('sii', $reason, $user, $login);
    else $stmt->bind_param('si', $reason, $user);
    $stmt->execute();
    $stmt->close();
}
