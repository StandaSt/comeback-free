<?php
/* Účel: Řídí právo 112, validaci a správu změn IS včetně viditelnosti, editace a ochrany souběžných úprav. */
declare(strict_types=1);
require_once __DIR__ . '/../db/db_verzovani.php';

/** Pevné typy mají stabilní ID; název nerozhoduje o ukládání. */
function cb_verze_typy(): array
{
    return [1 => 'Oprava', 2 => 'Doplnění', 3 => 'Vylepšeno'];
}

/** Každá verze včetně první obsahuje denní pořadí. */
function cb_verze_cislo(array $radek): string
{
    return str_replace('-', '.', (string)$radek['datum']) . '.' . (int)$radek['poradi'];
}

/** Stejná kontrola chrání stránku i zápis, nezávisle na viditelnosti menu. */
function cb_verze_sprava_povolena(): bool
{
    return !empty($_SESSION['login_ok']) && (int)($_SESSION['cb_user']['id_user'] ?? 0) > 0
        && function_exists('cb_pravo_ma') && cb_pravo_ma(100) && cb_pravo_ma(112);
}

/** Datum se ověřuje bez automatického posunu neplatného dne; modul musí být z číselníku. */
function cb_verze_overit(array $post, array $moduly): array
{
    $typ = filter_var($post['typ'] ?? null, FILTER_VALIDATE_INT);
    $datum = is_string($post['datum'] ?? null) ? trim($post['datum']) : '';
    $den = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
    if (!$den || $den->format('Y-m-d') !== $datum || $datum < '1000-01-01' || $datum > '9999-12-31') {
        throw new CbUserVisibleException('Zadejte platné datum změny.');
    }
    $modul = filter_var($post['id_modul'] ?? null, FILTER_VALIDATE_INT);
    $povolene = array_map('intval', array_column($moduly, 'id_modul'));
    if ($modul === false || $modul === null || ($modul !== 0 && !in_array($modul, $povolene, true))) {
        throw new CbUserVisibleException('Vyberte modul změny.');
    }
    $obsah = is_string($post['obsah'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $post['obsah'])) : '';
    if (!isset(cb_verze_typy()[$typ ?: 0])) throw new CbUserVisibleException('Vyberte typ změny.');
    if ($obsah === '' || !mb_check_encoding($obsah, 'UTF-8') || mb_strlen($obsah) > 4000) {
        throw new CbUserVisibleException('Napište text změny, nejvýše 4 000 znaků.');
    }
    return ['datum' => $datum, 'typ' => (int)$typ, 'id_modul' => $modul === 0 ? null : $modul, 'obsah' => $obsah];
}

/** Oba přehledy filtrují skryté záznamy podle serverem ověřeného práva. */
function cb_verze_nacist(mysqli $db, int $strana): array
{
    $spravce = cb_verze_sprava_povolena();
    try {
        $pripravena = cb_db_verze_viditelnost_pripravena($db);
        $radky = cb_db_verze_seznam($db, $strana, $spravce, $pripravena);
    }
    catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1146) throw new CbUserVisibleException('Tabulka admin_verzovani zatím není připravena. Spusťte připravený SQL soubor.');
        throw $error;
    }
    return ['radky' => array_slice($radky, 0, 50), 'dalsi' => count($radky) > 50,
        'sprava' => $spravce && $pripravena, 'migrace' => $spravce && !$pripravena];
}

/** Jeden renderer zachovává shodný obsah v okně uživatele i ve správě. */
function cb_verze_prehled_html(array $radky, bool $sprava = false): string
{
    $sprava = $sprava && cb_verze_sprava_povolena();
    ob_start();
    try { require __DIR__ . '/../includes/verze_prehled.php'; return (string)ob_get_contents(); }
    finally { ob_end_clean(); }
}

/** Otisk původních hodnot brání přepsání cizí změny ze starého formuláře či přehledu. */
function cb_verze_revize(array $radek): string
{
    $hodnoty = [(int)$radek['id'], (string)$radek['datum'], (int)$radek['poradi'], (int)$radek['typ'],
        $radek['id_modul'] === null ? null : (int)$radek['id_modul'], (string)$radek['obsah'], (int)$radek['zobrazit']];
    return hash('sha256', json_encode($hodnoty, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** Existenci a migraci ověřujeme před každým požadavkem na správu konkrétní novinky. */
function cb_verze_detail(mysqli $db, int $id): array
{
    if (!cb_verze_sprava_povolena()) throw new CbUserVisibleException('Nemáte právo spravovat změny v IS.');
    if (!cb_db_verze_viditelnost_pripravena($db)) {
        throw new CbUserVisibleException('Správa novinek vyžaduje spuštění SQL pro sloupec zobrazit.');
    }
    $radek = cb_db_verze_detail($db, $id);
    if ($radek === null) throw new CbUserVisibleException('Novinka už neexistuje. Obnovte přehled.');
    return $radek;
}

/** Řádkový zámek a revize chrání i souběh editace s přepnutím viditelnosti. */
function cb_verze_zmenit(mysqli $db, int $id, string $akce, array $post): array
{
    cb_verze_detail($db, $id);
    if (!in_array($akce, ['upravit', 'viditelnost'], true)) throw new CbUserVisibleException('Neplatná akce.');
    for ($pokus = 0; $pokus < 5; $pokus++) {
        $db->begin_transaction();
        try {
            $puvodni = cb_db_verze_detail($db, $id, true);
            if ($puvodni === null) throw new CbUserVisibleException('Novinka už neexistuje. Obnovte přehled.');
            $revize = is_string($post['revize'] ?? null) ? $post['revize'] : '';
            if (!hash_equals(cb_verze_revize($puvodni), $revize)) {
                throw new CbUserVisibleException('Novinku mezitím změnil jiný uživatel. Obnovte přehled a úpravu zopakujte.');
            }
            if ($akce === 'viditelnost') {
                $stav = $post['zobrazit'] ?? null;
                if (!is_string($stav) || !in_array($stav, ['0', '1'], true)) throw new CbUserVisibleException('Neplatná viditelnost.');
                cb_db_verze_viditelnost($db, $id, (int)$stav);
            } else {
                $data = cb_verze_overit($post, cb_db_verze_moduly($db, $puvodni['id_modul'] === null ? null : (int)$puvodni['id_modul']));
                // Přesun na jiný den dostane jeho další pořadí; původní den se nepřečíslovává.
                $poradi = $data['datum'] === $puvodni['datum'] ? (int)$puvodni['poradi'] : cb_db_verze_dalsi_poradi($db, $data['datum']);
                cb_db_verze_upravit($db, $id, $data, $poradi);
            }
            $radek = cb_db_verze_detail($db, $id);
            $db->commit();
            return $radek;
        } catch (Throwable $error) {
            $db->rollback();
            if ($error instanceof mysqli_sql_exception && in_array($error->getCode(), [1062, 1213], true)) continue;
            throw $error;
        }
    }
    throw new CbUserVisibleException('Probíhá souběžná změna. Zkuste uložení znovu.');
}

/** Při souběhu unikátní index odmítne stejné číslo; nová transakce načte další pořadí. */
function cb_verze_ulozit(mysqli $db, array $data, int $autor, string $kod): string
{
    // Oprávnění chrání také přímé volání služby; zadal vždy označuje ověřenou HR osobu.
    if (!cb_verze_sprava_povolena()) throw new CbUserVisibleException('Nemáte právo spravovat změny v IS.');
    if ($autor <= 0) throw new CbUserVisibleException('K přihlášenému účtu chybí jednoznačná aktivní HR osoba.');
    $nyni = new DateTimeImmutable('now', new DateTimeZone('Europe/Prague'));
    $datum = $data['datum'];
    for ($pokus = 0; $pokus < 10; $pokus++) {
        $db->begin_transaction();
        try {
            $existuje = cb_db_verze_pozadavek($db, $kod);
            if ($existuje !== null) { $db->commit(); return cb_verze_cislo($existuje); }
            $poradi = cb_db_verze_dalsi_poradi($db, $datum);
            cb_db_verze_vlozit($db, $datum, $poradi, $data['typ'], $data['id_modul'], $data['obsah'], $autor, $nyni->format('Y-m-d H:i:s'), $kod);
            $db->commit();
            return cb_verze_cislo(['datum' => $datum, 'poradi' => $poradi]);
        } catch (Throwable $error) {
            $db->rollback();
            if ($error instanceof mysqli_sql_exception && in_array($error->getCode(), [1062, 1213], true)) continue;
            throw $error;
        }
    }
    throw new CbUserVisibleException('Právě se ukládá jiná změna. Zkuste uložení znovu.');
}

/** Vstup běží před HTML a používá ochranu session, zařízení a CRF společného indexu. */
function cb_verze_vstup(): void
{
    $akce = (string)($_GET['cb_verze'] ?? '');
    if ($akce === '') return;
    if ($akce === 'ulozit' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!cb_verze_sprava_povolena()) { http_response_code(403); echo 'Nemáte právo spravovat změny v IS.'; exit; }
        cb_crf_vyzaduj();
        $draft = [];
        foreach (['datum', 'typ', 'id_modul', 'obsah'] as $pole) {
            $draft[$pole] = is_string($_POST[$pole] ?? null) ? $_POST[$pole] : '';
        }
        try {
            $data = cb_verze_overit($_POST, cb_db_verze_moduly(db()));
            $kod = is_string($_POST['kod_pozadavku'] ?? null) ? $_POST['kod_pozadavku'] : '';
            if (preg_match('/^[a-f0-9]{64}$/D', $kod) !== 1
                || !isset($_SESSION['cb_verze_formulare'][$kod])) throw new CbUserVisibleException('Formulář vypršel. Zkontrolujte text a uložte jej znovu.');
            $autor = cb_db_verze_autor(db(), (int)$_SESSION['cb_user']['id_user']);
            $cislo = cb_verze_ulozit(db(), $data, $autor ?? 0, $kod);
            $_SESSION['cb_verze_notice'] = ['ok' => true, 'text' => 'Uložena verze ' . $cislo . '.'];
        } catch (Throwable $error) {
            $_SESSION['cb_verze_notice'] = ['ok' => false, 'text' => $error instanceof CbUserVisibleException ? $error->getMessage() : 'Změnu se nepodařilo uložit. Text zůstal ve formuláři.', 'draft' => $draft];
        }
        header('Location: ' . cb_root_url('index.php?m=administrace&page=zmeny_is'), true, 303);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (empty($_SESSION['login_ok'])) { http_response_code(401); echo json_encode(['ok' => false, 'err' => 'Přihlaste se do IS.']); exit; }
    if (in_array($akce, ['detail', 'upravit', 'viditelnost'], true)) {
        if (!cb_verze_sprava_povolena()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'err' => 'Nemáte právo spravovat změny v IS.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            $metoda = $akce === 'detail' ? 'GET' : 'POST';
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== $metoda) throw new CbUserVisibleException('Neplatná metoda požadavku.');
            if ($metoda === 'POST') cb_crf_vyzaduj();
            $vstup = $metoda === 'POST' ? $_POST : $_GET;
            $id = filter_var($vstup['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || $id === null) throw new CbUserVisibleException('Neplatná novinka.');
            if ($akce === 'detail') {
                $radek = cb_verze_detail(db(), $id);
                $moduly = cb_db_verze_moduly(db(), $radek['id_modul'] === null ? null : (int)$radek['id_modul']);
                ob_start();
                try { require __DIR__ . '/../includes/verze_editor.php'; $html = (string)ob_get_contents(); }
                finally { ob_end_clean(); }
                echo json_encode(['ok' => true, 'html' => $html], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } else {
                $radek = cb_verze_zmenit(db(), $id, $akce, $_POST);
                echo json_encode(['ok' => true, 'revize' => cb_verze_revize($radek), 'zobrazit' => (int)$radek['zobrazit'],
                    'datum' => $radek['datum'], 'html' => cb_verze_prehled_html([$radek], true)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $error) {
            http_response_code($error instanceof CbUserVisibleException ? 409 : 503);
            echo json_encode(['ok' => false, 'err' => $error instanceof CbUserVisibleException ? $error->getMessage() : 'Změnu se nepodařilo uložit. Obnovte přehled a zkontrolujte stav.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
    try {
        if ($akce !== 'seznam' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new CbUserVisibleException('Neplatný požadavek.');
        $strana = filter_var($_GET['strana'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
        if ($strana === false) throw new CbUserVisibleException('Neplatná stránka.');
        $data = cb_verze_nacist(db(), $strana);
        $upozorneni = $data['migrace'] ? '<p class="cb_verze_notice">Editace a skrývání novinek vyžadují spuštění SQL pro sloupec zobrazit.</p>' : '';
        echo json_encode(['ok' => true, 'html' => $upozorneni . cb_verze_prehled_html($data['radky'], $data['sprava']), 'dalsi' => $data['dalsi']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'err' => 'Přehled změn zatím není k dispozici.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
