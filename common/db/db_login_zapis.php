<?php
// db/db_login_zapis.php * Verze: V1 * Aktualizace: 21.2.2026
declare(strict_types=1);

/*
 * ZÁPIS PŘIHLÁŠENÍ DO DB
 *
 * Účel:
 * - vloží 1 řádek do user_login (akce=1, duvod=2), ostatní přihlášení uživatele zachová
 * - vloží 1 řádek do user_spy (navázaný přes id_login)
 *
 * Důležité:
 * - tenhle soubor NEVOLÁ Směny (API)
 * - IP a User-Agent bere z PHP runtime; dobrovolnou diagnostiku prohlížeče z ověřeného formátu v session
 *
 * Návratová hodnota:
 * - vrací id_login (AUTO_INCREMENT) z tabulky user_login
 *
 * Vedlejší efekt:
 * - uloží $_SESSION['cb_id_login'] = id_login
 *
 * Poznámka:
 * - rozměry a dotyk jsou pouze diagnostika, nikdy důkaz registrovaného telefonu
 * - každou podrobnost ukládá do vlastního dostupného sloupce user_spy, bez JSON
 */

require_once __DIR__ . '/../lib/zarizeni_diagnostika.php';
if (!function_exists('cb_db_insert_login_and_spy')) {

    /**
     * Vloží záznam o přihlášení do user_login a navazující user_spy.
     *
     * Co ukládáme:
     * - user_login: id_user, kdy (auto), akce=1, duvod=2, ip; souběžná přihlášení jsou povolena všem
     * - user_spy: id_login (FK), id_user, user_agent, dostupné rozměry, dotyk a volitelné podrobnosti zařízení
     *
     * Vrací:
     * - id_login z tabulky user_login (AUTO_INCREMENT)
     *
     * Vedlejší efekt:
     * - uloží $_SESSION['cb_id_login'] = id_login (hodí se pro další části IS)
     */
    function cb_db_insert_login_and_spy(mysqli $conn, int $idUser): int
    {
        // Každé zařízení má vlastní přihlášení; nový login ostatní relace uživatele neukončuje.
        // IP adresa – může být prázdná nebo chybět (např. CLI).
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        if (is_string($ip)) {
            $ip = trim($ip);
            if ($ip === '') {
                $ip = null;
            }
        } else {
            $ip = null;
        }

        // User-Agent – může být prázdný nebo chybět.
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        if (is_string($ua)) {
            $ua = trim($ua);
            if ($ua === '') {
                $ua = null;
            }
        } else {
            $ua = null;
        }

        // 1) user_login (akce=1, duvod=2 = user je online)
        $stmt = $conn->prepare(
            'INSERT INTO user_login (id_user, akce, duvod, ip) VALUES (?,1,2,?)'
        );
        $stmt->bind_param('is', $idUser, $ip);
        $stmt->execute();
        $stmt->close();

        // AUTO_INCREMENT z user_login
        $idLogin = (int)$conn->insert_id;

        // Klientská data popisují pouze prohlížeč přihlašované session, nikoli telefon schvalující přihlášení.
        $device = cb_zarizeni_diagnostika_ze_session();
        $screenW = $device['screen_w'] ?? null;
        $screenH = $device['screen_h'] ?? null;
        $touch = $device['is_touch'] ?? null;
        // Jediný zápis zachová základní diagnostiku i před spuštěním volitelného SQL.
        $columns = ['id_login','id_user','user_agent','screen_w','screen_h','is_touch'];
        $values = [$idLogin,$idUser,$ua,$screenW,$screenH,$touch];
        $types = 'iisiii';
        // Názvy pocházejí pouze z pevné mapy na serveru; neznámé hodnoty zůstanou NULL.
        foreach (cb_zarizeni_diagnostika_schema($conn) as $key=>[$column,$type]) {
            $columns[] = $column;
            $value = $device[$key] ?? null;
            $values[] = $value === '' ? null : $value;
            $types .= $type;
        }
        $stmt = $conn->prepare('INSERT INTO user_spy (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();

        // Pro další vrstvy (např. logout, info bloky) si držíme id_login v session.
        $_SESSION['cb_id_login'] = $idLogin;

        return $idLogin;
    }
}

// db/db_login_zapis.php * Verze: V1 * Aktualizace: 21.2.2026 *  Počet řádků: 97
// Konec souboru
