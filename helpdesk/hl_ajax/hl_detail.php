<?php
// helpdesk/hl_ajax/hl_detail.php * Verze: V1 * Aktualizace: 20.06.2026
declare(strict_types=1);
// Načítá přístupný detail tiketu, zprávy a přílohy; starší cesty příloh převádí pouze ve výstupu.
// Udaje a zobrazovane jmeno osoby vcetne titulu sdili centralni cteci zdroj.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';

if (!defined('CB_HELPDESK_DISPATCH_INTERNAL')) {
    require_once __DIR__ . '/../../common/lib/session_boot.php';
    require_once __DIR__ . '/../../common/lib/app.php';
}
require_once __DIR__ . '/../hl_lib/hl_prava.php';
require_once __DIR__ . '/../hl_lib/hl_chyby.php';
require_once __DIR__ . '/../hl_lib/hl_upload.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

try {
    if (empty($_SESSION['login_ok'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'err' => 'Nutné přihlášení.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $idUser = cb_helpdesk_current_user_id();
    $idHelpdesk = (int)($_GET['id_helpdesk'] ?? 0);
    if ($idHelpdesk <= 0) {
        throw new CbUserVisibleException('Chybí číslo požadavku.');
    }

    $conn = db();
    if (!cb_helpdesk_can_view($conn, $idHelpdesk, $idUser)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'err' => 'Nemáte přístup k požadavku.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stmt = $conn->prepare('
        SELECT h.id_helpdesk, h.id_user_zalozil, h.modul, h.typ, h.stav, h.verejny, h.predmet, h.popis,
               h.vytvoreno, h.upraveno, h.uzavreno, h.pocet_zobrazeni, h.pocet_unikatnich_zobrazeni, ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za
        FROM helpdesk h
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=h.id_user_zalozil
        WHERE h.id_helpdesk = ?
        LIMIT 1
    ');
    if (!($stmt instanceof mysqli_stmt)) {
        throw new RuntimeException('Nepodařilo se načíst požadavek.');
    }
    $stmt->bind_param('i', $idHelpdesk);
    $stmt->execute();
    $res = $stmt->get_result();
    $ticket = null;
    if ($res instanceof mysqli_result) {
        $ticket = $res->fetch_assoc();
        $res->free();
    }
    $stmt->close();

    if (!is_array($ticket)) {
        throw new CbUserVisibleException('Požadavek nebyl nalezen.');
    }

    $stmtView = $conn->prepare('UPDATE helpdesk SET pocet_zobrazeni = pocet_zobrazeni + 1 WHERE id_helpdesk = ? LIMIT 1');
    if ($stmtView instanceof mysqli_stmt) {
        $stmtView->bind_param('i', $idHelpdesk);
        if ($stmtView->execute()) {
            $ticket['pocet_zobrazeni'] = (int)($ticket['pocet_zobrazeni'] ?? 0) + 1;
        }
        $stmtView->close();
    }

    $stmtUnique = $conn->prepare('
        INSERT IGNORE INTO helpdesk_zobrazeni
        (id_helpdesk, id_user, prvni_zobrazeni, posledni_zobrazeni)
        VALUES (?, ?, NOW(), NOW())
    ');
    if ($stmtUnique instanceof mysqli_stmt) {
        $stmtUnique->bind_param('ii', $idHelpdesk, $idUser);
        $stmtUnique->execute();
        $isFirstView = $stmtUnique->affected_rows === 1;
        $stmtUnique->close();
        if ($isFirstView) {
            $stmtUniqueCount = $conn->prepare('UPDATE helpdesk SET pocet_unikatnich_zobrazeni = pocet_unikatnich_zobrazeni + 1 WHERE id_helpdesk = ? LIMIT 1');
            if ($stmtUniqueCount instanceof mysqli_stmt) {
                $stmtUniqueCount->bind_param('i', $idHelpdesk);
                if ($stmtUniqueCount->execute()) {
                    $ticket['pocet_unikatnich_zobrazeni'] = (int)($ticket['pocet_unikatnich_zobrazeni'] ?? 0) + 1;
                }
                $stmtUniqueCount->close();
            }
        }
    }

    cb_helpdesk_mark_read($conn, $idHelpdesk, $idUser);

    $zpravy = [];
    $stmtZ = $conn->prepare('
        SELECT z.id_helpdesk_zprava, z.id_helpdesk, z.id_user, z.typ_autora, z.zprava, z.systemova, z.vytvoreno,
               ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za
        FROM helpdesk_zprava z
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=z.id_user
        WHERE z.id_helpdesk = ?
        ORDER BY z.vytvoreno ASC, z.id_helpdesk_zprava ASC
    ');
    if ($stmtZ instanceof mysqli_stmt) {
        $stmtZ->bind_param('i', $idHelpdesk);
        $stmtZ->execute();
        $resZ = $stmtZ->get_result();
        if ($resZ instanceof mysqli_result) {
            while ($row = $resZ->fetch_assoc()) {
                // Stejny osobni popisek pouzije desktopovy i mobilni klient.
                $row['cele_jmeno']=cb_osoba_jmeno($row);
                $zpravy[] = $row;
            }
            $resZ->free();
        }
        $stmtZ->close();
    }

    $prilohy = [];
    $stmtP = $conn->prepare('
        SELECT id_helpdesk_priloha, id_helpdesk, id_helpdesk_zprava, id_user, puvodni_nazev, cesta, mime_typ, velikost_b, vytvoreno
        FROM helpdesk_priloha
        WHERE id_helpdesk = ?
        ORDER BY vytvoreno ASC, id_helpdesk_priloha ASC
    ');
    if ($stmtP instanceof mysqli_stmt) {
        $stmtP->bind_param('i', $idHelpdesk);
        $stmtP->execute();
        $resP = $stmtP->get_result();
        if ($resP instanceof mysqli_result) {
            while ($row = $resP->fetch_assoc()) {
                // I původní záznamy musí odkazovat na skutečnou složku uvnitř modulu HelpDesk.
                $row['cesta'] = cb_helpdesk_upload_normalize_web_path((string)($row['cesta'] ?? ''));
                $prilohy[] = $row;
            }
            $resP->free();
        }
        $stmtP->close();
    }

    echo json_encode([
        'ok' => true,
        'ticket' => $ticket,
        'zpravy' => $zpravy,
        'prilohy' => $prilohy,
        'admin' => cb_helpdesk_is_admin() ? 1 : 0,
        'current_user_id' => $idUser,
        'can_write' => cb_helpdesk_can_write($conn, $idHelpdesk, $idUser) ? 1 : 0,
        'can_resolve' => cb_pravo_ma(602) ? 1 : 0,
        'has_new_reply' => 0,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    cb_helpdesk_json_chyba($e, 'Načtení detailu tiketu', ['table' => 'helpdesk']);
}

// helpdesk/hl_ajax/hl_detail.php * Verze: V1 * Aktualizace: 20.06.2026
// Konec souboru
