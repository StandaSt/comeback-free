<?php
// helpdesk/hl_lib/hl_upload.php * Verze: V1 * Aktualizace: 20.06.2026
declare(strict_types=1);
// Ukládání a evidence příloh HelpDesku včetně jednotných webových cest a převodu starších odkazů.

// Přílohy zůstávají ve složce modulu; webová cesta musí odpovídat tomuto umístění.
function cb_helpdesk_upload_dir(): string
{
    return dirname(__DIR__) . '/uploads/helpdesk';
}

// Odkaz se vyhodnocuje vůči společnému index.php v kořeni IS.
function cb_helpdesk_upload_web_path(string $fileName): string
{
    return 'helpdesk/uploads/helpdesk/' . $fileName;
}

// Staré záznamy opravujeme jen ve výstupu, aby nebyla potřeba migrace DB ani přesun souborů.
function cb_helpdesk_upload_normalize_web_path(string $path): string
{
    $legacyPrefix = 'uploads/helpdesk/';
    if (str_starts_with($path, $legacyPrefix)) {
        return cb_helpdesk_upload_web_path(substr($path, strlen($legacyPrefix)));
    }
    return $path;
}

function cb_helpdesk_upload_priloha(mysqli $conn, int $idHelpdesk, ?int $idZprava, int $idUser, array $file): array
{
    if ($idHelpdesk <= 0 || $idUser <= 0) {
        throw new CbUserVisibleException('Přílohu nelze přiřadit k požadavku. Obnovte stránku a zkuste to znovu.');
    }

    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        throw new CbUserVisibleException('Soubor se nepodařilo přijmout. Vyberte jej znovu.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new CbUserVisibleException('Nahraný soubor není platný. Vyberte jej znovu.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        throw new CbUserVisibleException('Vybraný soubor je prázdný.');
    }
    if ($size > 5242880) {
        throw new CbUserVisibleException('Soubor je větší než povolených 5 MB.');
    }

    $original = trim((string)($file['name'] ?? 'soubor'));
    if ($original === '') {
        $original = 'soubor';
    }

    $ext = strtolower((string)pathinfo($original, PATHINFO_EXTENSION));
    $allowed = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'pdf'];
    if (!in_array($ext, $allowed, true)) {
        throw new CbUserVisibleException('Povolené přílohy jsou PNG, JPG, WEBP, GIF a PDF.');
    }

    $dir = cb_helpdesk_upload_dir();
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Nepodařilo se vytvořit složku pro přílohy.');
        }
    }

    $stored = 'hd_' . (string)$idHelpdesk . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $target = $dir . '/' . $stored;
    if (!move_uploaded_file($tmp, $target)) {
        throw new RuntimeException('Soubor se nepodařilo uložit.');
    }

    $mime = '';
    $info = finfo_open(FILEINFO_MIME_TYPE);
    if ($info) {
        $detected = finfo_file($info, $target);
        if (is_string($detected)) {
            $mime = $detected;
        }
        finfo_close($info);
    }

    $allowedMime = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'gif' => ['image/gif'],
        'pdf' => ['application/pdf'],
    ];
    if (!in_array($mime, $allowedMime[$ext], true)) {
        @unlink($target);
        throw new CbUserVisibleException('Obsah souboru neodpovídá jeho příponě. Vyberte platný soubor.');
    }

    $cesta = cb_helpdesk_upload_web_path($stored);

    try {
        $stmt = $conn->prepare('
            INSERT INTO helpdesk_priloha
            (id_helpdesk, id_helpdesk_zprava, id_user, puvodni_nazev, ulozeny_nazev, cesta, mime_typ, velikost_b, vytvoreno)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ');
        if (!($stmt instanceof mysqli_stmt)) {
            throw new RuntimeException('Příloha se nepodařila zapsat do DB.');
        }

        $stmt->bind_param('iiissssi', $idHelpdesk, $idZprava, $idUser, $original, $stored, $cesta, $mime, $size);
        $stmt->execute();
        $idPriloha = (int)$stmt->insert_id;
        $stmt->close();
    } catch (Throwable $e) {
        @unlink($target);
        throw $e;
    }

    return [
        'id_helpdesk_priloha' => $idPriloha,
        'puvodni_nazev' => $original,
        'ulozeny_nazev' => $stored,
        'cesta' => $cesta,
        'mime_typ' => $mime,
        'velikost_b' => $size,
    ];
}

function cb_helpdesk_upload_smazat(array $priloha): void
{
    $stored = basename((string)($priloha['ulozeny_nazev'] ?? ''));
    if ($stored !== '') {
        @unlink(cb_helpdesk_upload_dir() . '/' . $stored);
    }
}

// helpdesk/hl_lib/hl_upload.php * Verze: V1 * Aktualizace: 20.06.2026
// Konec souboru
