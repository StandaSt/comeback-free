<?php
// Web Push zařazený s tiketem se spouští až po potvrzení transakce.
// helpdesk/hl_ajax/hl_priloha_nahrat.php * Verze: V1 * Aktualizace: 20.06.2026
declare(strict_types=1);
/* Účel: Přijímá přílohu tiketu a její evidenci i historii ukládá společně; při neúspěchu odstraní nově uložený soubor. */

if (!defined('CB_HELPDESK_DISPATCH_INTERNAL')) {
    require_once __DIR__ . '/../../common/lib/session_boot.php';
    require_once __DIR__ . '/../../common/lib/app.php';
}
require_once __DIR__ . '/../hl_lib/hl_prava.php';
require_once __DIR__ . '/../hl_lib/hl_chyby.php';
require_once __DIR__ . '/../hl_lib/hl_upload.php';
require_once __DIR__ . '/../hl_lib/hl_notifikace.php';
require_once __DIR__ . '/../hl_lib/hl_cinnost.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

try {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'err' => 'Nutné přihlášení.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'err' => 'Neplatná metoda.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    cb_crf_vyzaduj();

    $idUser = cb_helpdesk_current_user_id();
    $idHelpdesk = (int)($_POST['id_helpdesk'] ?? 0);
    $idZprava = (int)($_POST['id_helpdesk_zprava'] ?? 0);
    $idZpravaDb = null;
    if ($idZprava > 0) {
        $idZpravaDb = $idZprava;
    }

    if ($idUser <= 0) {
        throw new RuntimeException('Neznámý uživatel.');
    }
    if ($idHelpdesk <= 0) {
        throw new CbUserVisibleException('Chybí číslo požadavku.');
    }

    $conn = db();
    if (!cb_helpdesk_can_write($conn, $idHelpdesk, $idUser)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'err' => 'Nemáte právo nahrát přílohu.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($idZpravaDb !== null) {
        $stmtMessage = $conn->prepare('SELECT 1 FROM helpdesk_zprava WHERE id_helpdesk_zprava = ? AND id_helpdesk = ? LIMIT 1');
        if (!($stmtMessage instanceof mysqli_stmt)) {
            throw new RuntimeException('Nepodařilo se ověřit zprávu přílohy.');
        }
        $stmtMessage->bind_param('ii', $idZpravaDb, $idHelpdesk);
        $stmtMessage->execute();
        $stmtMessage->store_result();
        $messageExists = $stmtMessage->num_rows === 1;
        $stmtMessage->close();
        if (!$messageExists) {
            throw new CbUserVisibleException('Zvolená zpráva nepatří k tomuto tiketu.');
        }
    }

    if (!array_key_exists('soubor', $_FILES) || !is_array($_FILES['soubor'])) {
        throw new CbUserVisibleException('Vyberte soubor, který chcete nahrát.');
    }

    $conn->begin_transaction();
    $priloha = cb_helpdesk_upload_priloha($conn, $idHelpdesk, $idZpravaDb, $idUser, $_FILES['soubor']);
    cb_cinnost_zapsat(CbHelpdeskCinnost::PRILOHA_PRIDANA,cb_helpdesk_cinnost_cil($conn,$idHelpdesk)+['data'=>['id_priloha'=>(int)$priloha['id_helpdesk_priloha']]]);

    if (cb_helpdesk_is_admin()) {
        cb_helpdesk_notifikace_ucastnikum($conn, $idHelpdesk, $idZpravaDb, $idUser, 'nova_priloha', 'Nová příloha v HelpDesku #' . (string)$idHelpdesk);
    } else {
        cb_helpdesk_notifikace_adminum($conn, $idHelpdesk, $idZpravaDb, $idUser, 'nova_priloha', 'Nová příloha v HelpDesku #' . (string)$idHelpdesk);
    }

    $conn->commit();
    cb_notifikace_po_commitu($conn);
    echo json_encode([
        'ok' => true,
        'priloha' => $priloha,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($conn)) { try { $conn->rollback(); } catch (Throwable $rollbackError) { error_log('Helpdesk: rollback přílohy selhal.'); } }
    if (isset($priloha)) cb_helpdesk_upload_smazat($priloha);
    cb_helpdesk_json_chyba($e, 'Nahrání přílohy tiketu', ['table' => 'helpdesk_priloha']);
}

// helpdesk/hl_ajax/hl_priloha_nahrat.php * Verze: V1 * Aktualizace: 20.06.2026
// Konec souboru
