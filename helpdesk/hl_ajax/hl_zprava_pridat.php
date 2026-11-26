<?php
// Web Push zařazený s tiketem se spouští až po potvrzení transakce.
// helpdesk/hl_ajax/hl_zprava_pridat.php * Verze: V1 * Aktualizace: 24.06.2026
declare(strict_types=1);
/* Účel: Ukládá reakci a případnou změnu stavu tiketu; obě činnosti potvrzuje společným transakčním zápisem. */
// Odesilatel notifikace pouzije zobrazovane jmeno ze session s oddelenym HR titulem.
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';

if (!defined('CB_HELPDESK_DISPATCH_INTERNAL')) {
    require_once __DIR__ . '/../../common/lib/session_boot.php';
    require_once __DIR__ . '/../../common/lib/app.php';
}
require_once __DIR__ . '/../hl_lib/hl_prava.php';
require_once __DIR__ . '/../hl_lib/hl_chyby.php';
require_once __DIR__ . '/../hl_lib/hl_snapshot.php';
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

    $raw = (string)file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new CbUserVisibleException('Požadavek nemá platná data. Obnovte stránku a zkuste to znovu.');
    }

    $idUser = cb_helpdesk_current_user_id();
    $idHelpdesk = (int)($data['id_helpdesk'] ?? 0);
    $zprava = trim((string)($data['zprava'] ?? ''));
    $jeResitel = cb_pravo_ma(602);
    $uzavrit = (int)($data['uzavrit'] ?? 0) === 1;

    if ($idUser <= 0) {
        throw new RuntimeException('Neznámý uživatel.');
    }
    if ($idHelpdesk <= 0) {
        throw new CbUserVisibleException('Chybí číslo požadavku.');
    }
    if ($zprava === '') {
        throw new CbUserVisibleException('Doplňte text zprávy.');
    }
    if ($uzavrit && !$jeResitel) {
        throw new CbUserVisibleException('Nemáte právo označit tiket jako vyřešený.');
    }

    $conn = db();
    if (!cb_helpdesk_can_write($conn, $idHelpdesk, $idUser)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'err' => 'Nemáte právo odpovědět.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $typAutora = $jeResitel ? 'admin' : 'user';

    $conn->begin_transaction();

    $stavPred = '';
    $stmtBefore = $conn->prepare('SELECT stav FROM helpdesk WHERE id_helpdesk = ? LIMIT 1 FOR UPDATE');
    if ($stmtBefore instanceof mysqli_stmt) {
        $stmtBefore->bind_param('i', $idHelpdesk);
        $stmtBefore->execute();
        $stmtBefore->bind_result($stavPredDb);
        if ($stmtBefore->fetch()) {
            $stavPred = trim((string)$stavPredDb);
        }
        $stmtBefore->close();
    }

    $stmt = $conn->prepare('
        INSERT INTO helpdesk_zprava
        (id_helpdesk, id_user, typ_autora, zprava, systemova, vytvoreno)
        VALUES (?, ?, ?, ?, 0, NOW())
    ');
    if (!($stmt instanceof mysqli_stmt)) {
        throw new RuntimeException('Nepodařilo se připravit zápis zprávy.');
    }

    $stmt->bind_param('iiss', $idHelpdesk, $idUser, $typAutora, $zprava);
    $stmt->execute();
    $idZprava = (int)$stmt->insert_id;
    $stmt->close();

    $novyStav = $stavPred;
    if ($uzavrit) {
        $novyStav = 'vyřešeno';
    } elseif ($jeResitel) {
        $novyStav = 'řeší se';
    }

    if ($uzavrit) {
        $stmtU = $conn->prepare('UPDATE helpdesk SET stav = ?, upraveno = NOW(), posledni_zprava = NOW(), uzavreno = NOW(), pocet_zprav = pocet_zprav + 1 WHERE id_helpdesk = ? LIMIT 1');
    } else {
        $stmtU = $conn->prepare('UPDATE helpdesk SET stav = ?, upraveno = NOW(), posledni_zprava = NOW(), uzavreno = NULL, pocet_zprav = pocet_zprav + 1 WHERE id_helpdesk = ? LIMIT 1');
    }
    if ($stmtU instanceof mysqli_stmt) {
        if ($uzavrit || ($novyStav !== '' && $novyStav !== $stavPred)) {
            $stmtU->bind_param('si', $novyStav, $idHelpdesk);
            $stmtU->execute();
            $stmtU->close();
        } else {
            $stmtU->close();
            $stmtU = $conn->prepare('UPDATE helpdesk SET upraveno = NOW(), posledni_zprava = NOW(), pocet_zprav = pocet_zprav + 1 WHERE id_helpdesk = ? LIMIT 1');
            if ($stmtU instanceof mysqli_stmt) {
                $stmtU->bind_param('i', $idHelpdesk);
                $stmtU->execute();
                $stmtU->close();
            }
        }
    }

    $stmtS = $conn->prepare('
        INSERT INTO helpdesk_sledujici
        (id_helpdesk, id_user, duvod, vytvoreno)
        VALUES (?, ?, \'reagoval\', NOW())
        ON DUPLICATE KEY UPDATE duvod = duvod
    ');
    if ($stmtS instanceof mysqli_stmt) {
        $stmtS->bind_param('ii', $idHelpdesk, $idUser);
        $stmtS->execute();
        $stmtS->close();
    }

    cb_helpdesk_mark_read($conn, $idHelpdesk, $idUser);

    // Obsah zprávy zůstává pouze v Helpdesku; historie uchová vazbu na reakci a případnou změnu stavu.
    $cinnostCil=cb_helpdesk_cinnost_cil($conn,$idHelpdesk);
    cb_cinnost_zapsat(CbHelpdeskCinnost::REAKCE_PRIDANA,$cinnostCil+['data'=>['id_zprava'=>$idZprava]]);
    if ($novyStav!==$stavPred && $stavPred!=='') {
        cb_cinnost_zapsat(CbCinnostAkce::POLE_ULOZENO,$cinnostCil+['id_pole'=>CbHelpdeskCinnost::STAV,
            'data'=>['puvodni'=>cb_helpdesk_cinnost_stav($stavPred),'nova'=>cb_helpdesk_cinnost_stav($novyStav)]]);
    }
    cb_helpdesk_snapshot_zapis($conn, $idHelpdesk, $idZprava, $idUser);

    if ($jeResitel) {
        if ($uzavrit) {
            cb_helpdesk_notifikace_sledujicim_o_admin_odpovedi(
                $conn,
                $idHelpdesk,
                $idZprava,
                $idUser,
                $zprava,
                'Admin uzavřel tiket č. ' . (string)$idHelpdesk . ' - VYŘEŠENO'
            );
        } else {
            cb_helpdesk_notifikace_sledujicim_o_admin_odpovedi($conn, $idHelpdesk, $idZprava, $idUser, $zprava);
        }
    } else {
        $jmenoAutora = cb_osoba_jmeno($_SESSION['cb_user']??[]) ?: 'Uživatel #'.$idUser;

        cb_helpdesk_notifikace_adminum(
            $conn,
            $idHelpdesk,
            $idZprava,
            $idUser,
            'nova_odpoved',
            $jmenoAutora . ' reagoval na tiket č. ' . (string)$idHelpdesk
        );
    }

    $conn->commit();
    cb_notifikace_po_commitu($conn);

    echo json_encode([
        'ok' => true,
        'id_helpdesk' => $idHelpdesk,
        'id_helpdesk_zprava' => $idZprava,
        'stav' => $novyStav,
        'has_new_reply' => 0,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log('[cb_helpdesk_rollback_failed] ' . $rollbackError->getMessage());
        }
    }
    cb_helpdesk_json_chyba($e, 'Přidání zprávy k tiketu', ['table' => 'helpdesk_zprava']);
}

// helpdesk/hl_ajax/hl_zprava_pridat.php * Verze: V1 * Aktualizace: 24.06.2026
// Konec souboru
