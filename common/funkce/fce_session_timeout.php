<?php
// funkce/fce_session_timeout.php * Verze: V2 * Aktualizace: 12.08.2026
declare(strict_types=1);

/*
 * SESSION – ŠEST HODIN OD POSLEDNÍ AKCE
 *
 * Účel:
 * - po úspěšném loginu nastavit hodnoty do session,
 *   aby šlo ukončit přihlášení po šesti hodinách bez akce.
 *
 * Důležité:
 * - tenhle soubor NESAHÁ do DB
 * - neřeší žádné kontroly typu isset/fallback navíc – nastavuje hodnoty natvrdo,
 *   přesně podle toho, jak to bylo ve db_user_login.php.
 */

if (!function_exists('cb_session_init_timeout')) {

    /**
     * Inicializuje šestihodinový limit nečinnosti od nového přihlášení.
     */
    function cb_session_init_timeout(): void
    {
        $_SESSION['cb_timeout_min'] = 360;

        // kdy začala tahle přihlášená session (na startu = teď)
        $_SESSION['cb_session_start_ts'] = time();
        $_SESSION['cb_last_activity_ts'] = $_SESSION['cb_session_start_ts'];
        $_SESSION['cb_activity_policy'] = 'idle6h';
    }
}

// funkce/fce_session_timeout.php * Verze: V2 * Aktualizace: 12.08.2026
// Konec souboru
