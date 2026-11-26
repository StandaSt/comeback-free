<?php
// lib/push_2fa_api.php * Verze: V2 * Aktualizace: 07.09.2026
declare(strict_types=1);

/*
 * 2FA API (polling z PC + zrušení požadavku)
 * Dokončí pouze vlastní výzvu schválenou ověřeným a dosud aktivním zařízením.
 * Uctum s PINem potvrzuje soubeznou notifikaci bez obchazeni povinne prvni zmeny PINu.
 * Odložené nerozpoznané otevření vyhodnotí podle výsledku, aby úspěšné přihlášení nevyvolalo poplach.
 * Po expiraci lze ještě omezeně vyžádat e-mail ze stejného QR; toto čekání nikdy nepřihlašuje.
 * Souběžný polling po dokončení vrátí skutečně přihlášenou session, nikoli zdánlivou expiraci.
 *
 * Použití:
 * - GET ?check=1   -> vrátí stav aktuální 2FA výzvy ze session (cb_2fa_token)
 * - GET ?cancel=1  -> zruší aktuální 2FA výzvu (stav=ne) + vyčistí session
 *
 * Vrací JSON:
 * - ok: true/false
 * - stav: ceka|ok|ne|exp
 * - zbyva_sec: int (jen pro stav=ceka)
 */
require_once __DIR__ . '/session_boot.php';

require_once __DIR__ . '/app.php';
require_once __DIR__ . '/system.php';
require_once __DIR__ . '/../config/secrets.php';
require_once __DIR__ . '/prihlaseni_zabezpeceni.php';
header('Content-Type: application/json; charset=utf-8');
// Vedlejší diagnostika nesmí obejít vlastní chybovou odpověď přihlášení při výpadku DB.
try { cb_2fa_neoverene_vyrid(db()); }
catch (Throwable $error) { error_log('2FA: odloženou diagnostiku se nepodařilo spustit.'); }

// PIN ma vlastni omezenou session; puvodni polling nesmi vynulovat jeho stav pri pouhe expiraci notifikace.
if (isset($_SESSION['cb_pin_ceka'])) {
    require_once __DIR__ . '/prvni_vstup.php';
    require_once __DIR__ . '/login_pin_vstup.php';
    cb_pin_push_vstup();
}

/** Po běžné expiraci zachová pouze omezený QR kontext pro výslovný email; zrušení jej zneplatní. */
function cb_2fa_cleanup_session(bool $keepQr = false): void
{
    $qr=(string)($_SESSION['cb_telefon_cekani']??'');
    cb_session_forget_auth();
    if($keepQr && $qr!=='')$_SESSION['cb_telefon_cekani']=$qr;
    unset($_SESSION['cb_2fa_error_admin_token']);
}

function cb_2fa_notify_error_admin_once(string $token): void
{
    if ($token === '' || (string)($_SESSION['cb_2fa_error_admin_token'] ?? '') === $token) {
        return;
    }

    $_SESSION['cb_2fa_error_admin_token'] = $token;

    try {
        require_once __DIR__ . '/../notifikace/notifikace_2fa.php';
        cb_push_send_error_admin(
            '2FA: chyba při kontrole schválení přihlášení.',
            __FILE__,
            __LINE__,
            1
        );
    } catch (Throwable $eNotify) {
        // Oznámení administrátorovi nesmí zhoršit průběh přihlášení.
    }
}

$token = '';
try {
    $token = (string)($_SESSION['cb_2fa_token'] ?? '');
    if ($token === '') {
        $loggedIn=!empty($_SESSION['login_ok']) && (int)($_SESSION['cb_auth_policy']??0)===2
            && (int)($_SESSION['cb_user']['id_user']??0)>0;
        echo json_encode(['ok' => true, 'stav' => $loggedIn?'ok':'exp'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cancel = (isset($_GET['cancel']) && (string)$_GET['cancel'] === '1');
    $check = (isset($_GET['check']) && (string)$_GET['check'] === '1');

    if (!$cancel && !$check) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'err' => 'Neplatný požadavek.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $conn = db();

    if ($cancel) {
        $stmt = $conn->prepare('
            UPDATE push_login_2fa
            SET stav=\'ne\', rozhodnuto=NOW()
            WHERE token=? AND stav=\'ceka\'
        ');
        if ($stmt) {
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $stmt->close();
        }

        cb_2fa_neoverene_vyrid($conn);
        cb_2fa_cleanup_session();
        echo json_encode(['ok' => true, 'stav' => 'ne'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // check
    $stmt = $conn->prepare('
        SELECT stav, TIMESTAMPDIFF(SECOND, NOW(), vyprsi) AS zbyva_sec
        FROM push_login_2fa
        WHERE token=?
        LIMIT 1
    ');
    if (!$stmt) {
        throw new RuntimeException('DB: prepare selhal.');
    }

    $stmt->bind_param('s', $token);
    $stmt->execute();
    $stmt->bind_result($stav, $zbyvaSec);
    $rowOk = $stmt->fetch();
    $stmt->close();

    if (!$rowOk) {
        cb_2fa_cleanup_session();
        echo json_encode(['ok' => true, 'stav' => 'exp'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!is_string($stav) || $stav === '') {
        $stav = 'exp';
    }

    if ($stav === 'ceka') {
        $z = (int)$zbyvaSec;
        if ($z <= 0) {
            // expirace
            $stmt = $conn->prepare('
                UPDATE push_login_2fa
                SET stav=\'exp\'
                WHERE token=? AND stav=\'ceka\'
            ');
            if ($stmt) {
                $stmt->bind_param('s', $token);
                $stmt->execute();
                $stmt->close();
            }

            cb_2fa_neoverene_vyrid($conn);
            cb_2fa_cleanup_session(true);
            echo json_encode(['ok' => true, 'stav' => 'exp'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode(['ok' => true, 'stav' => 'ceka', 'zbyva_sec' => $z], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($stav === 'ok') {
        $localUserId = (int)($_SESSION['cb_local_login_user_id'] ?? 0);
        if ($localUserId > 0) {
            require_once __DIR__ . '/prvni_vstup.php';
            require_once __DIR__ . '/prihlaseni_zabezpeceni.php';
            if (!cb_2fa_schvaleni_platne($conn, $token, $localUserId)) {
                cb_2fa_cleanup_session();
                echo json_encode(['ok'=>false, 'stav'=>'exp', 'err'=>'Schválení zařízení již není platné. Přihlaste se znovu.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $localUser = cb_prvni_vstup_user($conn, $localUserId);
            if (!is_array($localUser)) {
                throw new RuntimeException('Lokální účet neexistuje.');
            }
            cb_prvni_vstup_dokonci_login($conn, $localUser);
            echo json_encode(['ok' => true, 'stav' => 'ok'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        cb_2fa_cleanup_session();
        echo json_encode(['ok' => false, 'stav' => 'exp', 'err' => 'Přihlášení není navázáno na lokální účet.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($stav === 'ne') {
        cb_2fa_cleanup_session();
        echo json_encode(['ok' => true, 'stav' => 'ne'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // exp nebo cokoliv jiného
    cb_2fa_cleanup_session(true);
    echo json_encode(['ok' => true, 'stav' => 'exp'], JSON_UNESCAPED_UNICODE);
    exit;

} catch (Throwable $e) {
    cb_2fa_notify_error_admin_once($token);
    http_response_code(500);
    // Technická odpověď nesmí zveřejnit SQL ani identifikátory odběru.
    echo json_encode(['ok' => false, 'err' => 'Ověření se nepodařilo dokončit. Zkuste to znovu nebo použijte přihlášení e-mailem.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// lib/push_2fa_api.php * Verze: V2 * Aktualizace: 07.09.2026
// Konec souboru
