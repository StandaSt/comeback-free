<?php
// Směruje požadavky Provozu; selhání Restie vrací jako stav bez přerušení práce v IS.
// Veřejný starý logger nesmí potvrdit operaci do nové evidence.
// Pri aktualizaci poskytuje loaderu take docasny prubeh pobocek s casy ze serveru.
// lib/request_dispatch.php * Verze: V2 * Aktualizace: 06.05.2026
declare(strict_types=1);

if (isset($_SERVER['HTTP_X_COMEBACK_AI_ANALYTIK'])
    && (string)$_SERVER['HTTP_X_COMEBACK_AI_ANALYTIK'] === '1') {
    require __DIR__ . '/ai_analytik_gateway.php';
    exit;
}

$cbIsPartial = false;
if (isset($_SERVER['HTTP_X_COMEBACK_PARTIAL'])) {
    $cbIsPartial = ((string)($_SERVER['HTTP_X_COMEBACK_PARTIAL']) === '1');
}

$cbIsRestiaState = false;
if (isset($_SERVER['HTTP_X_COMEBACK_RESTIA_STATE'])) {
    $cbIsRestiaState = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_STATE']) === '1');
}

$cbIsRestiaRefreshTime = false;
if (isset($_SERVER['HTTP_X_COMEBACK_RESTIA_REFRESH_TIME'])) {
    $cbIsRestiaRefreshTime = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_REFRESH_TIME']) === '1');
}

$cbIsRestiaTrigger = false;
if (isset($_SERVER['HTTP_X_COMEBACK_RESTIA_TRIGGER'])) {
    $cbIsRestiaTrigger = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_TRIGGER']) === '1');
}

$cbIsRestiaStop = false;
if (isset($_SERVER['HTTP_X_COMEBACK_RESTIA_STOP'])) {
    $cbIsRestiaStop = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_STOP']) === '1');
}

$cbIsUserAkce = false;
if (isset($_SERVER['HTTP_X_COMEBACK_USER_AKCE'])) {
    $cbIsUserAkce = ((string)($_SERVER['HTTP_X_COMEBACK_USER_AKCE']) === '1');
}

if (isset($_SERVER['HTTP_X_COMEBACK_SMENY_PLAN_STATE']) && (string)($_SERVER['HTTP_X_COMEBACK_SMENY_PLAN_STATE']) === '1') {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $lastSync = '';
    $shouldRun = false;
    if ((string)($GLOBALS['PROSTREDI'] ?? '') === 'LOCAL') {
        $db = db();
        $res = $db->query('SELECT MAX(finished_at) AS last_sync FROM smeny_aktualizace');
        $row = ($res instanceof mysqli_result) ? $res->fetch_assoc() : null;
        if ($res instanceof mysqli_result) {
            $res->free();
        }

        $lastSync = trim((string)($row['last_sync'] ?? ''));
        $lastSyncTs = ($lastSync !== '') ? strtotime($lastSync) : false;
        $shouldRun = ($lastSyncTs === false || $lastSyncTs < (time() - 3600));
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'last_sync' => $lastSync,
        'should_run' => $shouldRun ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsUserAkce && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    $raw = (string)file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'err' => 'Neplatny JSON'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Starý HTTP logger nikdy nesmí označit klientský vstup jako potvrzenou serverovou operaci nové evidence.
    unset($data['cinnost_server']);
    $saved = false;
    if (function_exists('cb_user_akce_zapis')) {
        $saved = cb_user_akce_zapis($data);
    }

    echo json_encode([
        'ok' => true,
        'saved' => $saved ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsRestiaStop && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    unset(
        $_SESSION['cb_restia_hist_v4_state'],
        $_SESSION['cb_restia_hist_v4_rows'],
        $_SESSION['cb_restia_hist_v4_msg']
    );
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'stopped' => 1], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsRestiaTrigger) {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');

    $cbRestiaModule = strtolower(trim((string)($_SERVER['HTTP_X_COMEBACK_MODULE'] ?? '')));
    if ($cbRestiaModule !== 'provoz') {
        echo json_encode([
            'ok' => true,
            'started' => 0,
            'enabled' => 1,
            'active' => 0,
            'skipped_module' => 1,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $db = db();
    $stateSql = "
        SELECT id_akce, id_user, start, konec, zapisy, aktualizace, `ignore`, aktivni
        FROM online_restia
        ORDER BY aktivni DESC, id_akce DESC
        LIMIT 1
    ";
    $readState = static function (mysqli $conn, string $sql): array {
        require_once __DIR__ . '/restia_prubeh.php';
        $res = $conn->query($sql);
        $row = ($res instanceof mysqli_result) ? $res->fetch_assoc() : null;
        if ($res instanceof mysqli_result) {
            $res->free();
        }

        return [
            'active' => ((int)($row['aktivni'] ?? 0) === 1) ? 1 : 0,
            'id_akce' => (int)($row['id_akce'] ?? 0),
            'progress' => CbRestiaPrubeh::nacist((int)($row['id_akce'] ?? 0)),
            'id_user' => (int)($row['id_user'] ?? 0),
            'start' => trim((string)($row['start'] ?? '')),
            'konec' => trim((string)($row['konec'] ?? '')),
            'zapisy' => (int)($row['zapisy'] ?? 0),
            'aktualizace' => (int)($row['aktualizace'] ?? 0),
            'ignore' => (int)($row['ignore'] ?? 0),
            'manual_refresh_after_ts' => (($lastFinished = strtotime(trim((string)($row['konec'] ?? '')))) !== false)
                ? ($lastFinished + 30)
                : 0,
        ];
    };

    $resSet = $db->query('SELECT restia_online FROM set_system WHERE id_set = 1 LIMIT 1');
    $rowSet = ($resSet instanceof mysqli_result) ? $resSet->fetch_assoc() : null;
    if ($resSet instanceof mysqli_result) {
        $resSet->free();
    }

    if ((int)($rowSet['restia_online'] ?? 0) !== 1) {
        echo json_encode([
            'ok' => true,
            'started' => 0,
            'enabled' => 0,
            'active' => 0,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $forceRestia = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_FORCE'] ?? '') === '1');
    $manualOrdersRefresh = ((string)($_SERVER['HTTP_X_COMEBACK_RESTIA_ORDERS_REFRESH'] ?? '') === '1');
    $minimalniIntervalSekund = $manualOrdersRefresh ? 30 : 120;

    $completed = false;
    try {
        require_once __DIR__ . '/restia_online_kontrola.php';
        if (function_exists('cb_restia_online_kontrola')) {
            $completed = cb_restia_online_kontrola($forceRestia, $minimalniIntervalSekund);
        }
    } catch (Throwable $error) {
        // Import si ponechá vlastní evidenci chyby; web pokračuje s dosud uloženými daty.
        error_log('Aktualizace dat z Restie selhala: ' . $error->getMessage());
        echo json_encode([
            'ok' => false,
            'completed' => 0,
            'active' => 0,
            'error' => 'Selhala aktualizace dat z Restie.',
        ] + $readState($db, $stateSql), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stateAfter = $readState($db, $stateSql);
    $started = ((int)($stateAfter['active'] ?? 0) === 1) ? 1 : 0;
    echo json_encode([
        'ok' => true,
        'started' => $started,
        'completed' => $completed ? 1 : 0,
        'enabled' => 1,
    ] + $stateAfter, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsRestiaState) {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Stav se cte soubezne s dlouhym POSTem importu; nesmi mu drzet zamek relace.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    require_once __DIR__ . '/restia_prubeh.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $db = db();
    $sql = "
        SELECT id_akce, id_user, start, konec, zapisy, aktualizace, `ignore`, aktivni
        FROM online_restia
        ORDER BY aktivni DESC, id_akce DESC
        LIMIT 1
    ";
    $res = $db->query($sql);
    $row = ($res instanceof mysqli_result) ? $res->fetch_assoc() : null;
    if ($res instanceof mysqli_result) {
        $res->free();
    }

    $lastFinished = strtotime(trim((string)($row['konec'] ?? '')));
    echo json_encode([
        'ok' => true,
        'active' => ((int)($row['aktivni'] ?? 0) === 1) ? 1 : 0,
        'id_akce' => (int)($row['id_akce'] ?? 0),
        'progress' => CbRestiaPrubeh::nacist((int)($row['id_akce'] ?? 0)),
        'id_user' => (int)($row['id_user'] ?? 0),
        'start' => trim((string)($row['start'] ?? '')),
        'konec' => trim((string)($row['konec'] ?? '')),
        'zapisy' => (int)($row['zapisy'] ?? 0),
        'aktualizace' => (int)($row['aktualizace'] ?? 0),
        'ignore' => (int)($row['ignore'] ?? 0),
        'manual_refresh_after_ts' => ($lastFinished !== false) ? ($lastFinished + 30) : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsRestiaRefreshTime) {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'err' => 'Nutne prihlaseni'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    require_once __DIR__ . '/aktualizace_casu_restia.php';
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'time' => cb_aktualizace_casu_restia(db()),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cbIsPartial) {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        echo '<section class="card odstup_vnitrni_14"><p>Nutne prihlaseni.</p></section>';
        exit;
    }

    if ($cbPageExists) {
        require $file;
    } else {
        echo '<div class="page-head"><h2>Stranka nenalezena</h2></div>';
        echo '<section class="card odstup_vnitrni_14"><p>Pozadovana stranka neexistuje.</p></section>';
    }
    exit;
}
