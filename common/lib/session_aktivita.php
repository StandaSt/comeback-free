<?php
declare(strict_types=1);
// Šestihodinová platnost od skutečné akce, sdílená kartami stejné PHP session; heartbeat ji neobnovuje.
require_once __DIR__ . '/login_stav.php';
require_once __DIR__ . '/../db/db_login_ukonceni.php';

/** Odliší otevření stránky od fetch/pollingu bez projektových hlaviček. */
function cb_session_aktivita_je_navigace(): bool
{
    $mode = strtolower((string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? ''));
    if ($mode !== '') return $mode === 'navigate' && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'document';
    // Starší prohlížeče bez Fetch Metadata při navigaci výslovně přijímají HTML.
    return str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html')
        && empty($_SERVER['HTTP_X_REQUESTED_WITH']);
}

/** Při přechodu ze starého pevného limitu načte poslední doloženou akci konkrétního přihlášení. */
function cb_session_aktivita_posledni(): int
{
    $last = (int)($_SESSION['cb_last_activity_ts'] ?? 0);
    if (($_SESSION['cb_activity_policy'] ?? '') !== 'idle6h') {
        $last = (int)($_SESSION['cb_session_start_ts'] ?? 0);
        try {
            $last = max($last, cb_db_login_aktivita_nacist(db(), (int)($_SESSION['cb_user']['id_user'] ?? 0),
                (int)($_SESSION['cb_id_login'] ?? 0)));
        } catch (Throwable $error) {
            // Bez doložené akce nepřidáváme žádný nový čas k platnosti přihlášení.
        }
        $_SESSION['cb_last_activity_ts'] = $last;
        $_SESSION['cb_activity_policy'] = 'idle6h';
    }
    return $last;
}

/** Server je autoritou času; klient neposílá vlastní datum ani délku prodloužení. */
function cb_session_aktivita_obnovit(): void
{
    if (empty($_SESSION['login_ok'])) return;
    $now = time();
    cb_db_login_aktivita_ulozit(db(), (int)($_SESSION['cb_user']['id_user'] ?? 0), (int)($_SESSION['cb_id_login'] ?? 0),
        date('Y-m-d H:i:s', $now), cb_login_platnost_do($now)->format('Y-m-d H:i:s'));
    $_SESSION['cb_last_activity_ts'] = $now;
    $_SESSION['cb_activity_policy'] = 'idle6h';
}

/** Stejný konec posíláme všem kartám i klientskému časovači. */
function cb_session_aktivita_konec(): int
{
    return cb_login_platnost_do(cb_session_aktivita_posledni())->getTimestamp();
}
