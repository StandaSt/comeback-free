<?php
declare(strict_types=1);
/* Účel: Autorizovaný společný vstup osobních sdělení a evidence jejich zobrazení a přečtení.
 * Správu příjemců, editaci a ukončení platnosti předává knihovně Veřejného info v Provozu, nepoužívá push oznámení.
 * Osobní čtecí seznam po ověření identity uvolní session; potvrzení a správa zachovávají původní zámek.
 */
require_once __DIR__.'/../db/db_admin_sdeleni.php';

/** Identita příjemce pochází výhradně z platného přihlášení. */
function cb_sdeleni_user(): int
{
    $id=(int)($_SESSION['cb_user']['id_user']??0);
    if (empty($_SESSION['login_ok']) || $id<=0) { throw new CbUserVisibleException('Přihlaste se do IS.',401); }
    return $id;
}

/** Převod datumů používá společný formát stejně jako ostatní části IS. */
function cb_sdeleni_cas(?string $value): string
{
    return $value ? cb_format('dc',$value) : '—';
}

/** Seznam obsahuje pouze sdělení určená přihlášenému příjemci bez ohledu na jeho roli. */
function cb_sdeleni_osobni_odpoved(mysqli $db, int $user): array
{
    $rows=cb_sdeleni_osobni($db,$user);
    foreach ($rows as &$row) { $row['odeslano_text']=cb_sdeleni_cas($row['odeslano']); }
    unset($row);
    return ['zpravy'=>$rows,'server_ts'=>time()];
}

/** JSON vstup je nezávislý na aktuálním modulu a chráněný společnou session a CRF. */
function cb_sdeleni_vstup(): void
{
    $action=(string)($_GET['cb_sdeleni']??'');
    if ($action==='') { return; }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $user=cb_sdeleni_user();
        if (in_array($action,['ciselniky','nahled','zverejnit','upravit','ukoncit'],true)) {
            require_once __DIR__.'/../../provoz/lib/verejne_info.php';
            $data=cb_provoz_sdeleni_vstup($action,$user);
        } elseif ($action==='seznam' && ($_SERVER['REQUEST_METHOD']??'GET')==='GET') {
            // Společný vstup už dokončil ověření relace a práv; čtení sdělení nezapisuje do session.
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $data=cb_sdeleni_osobni_odpoved(db(),$user);
        } elseif (in_array($action,['zobrazeno','precteno'],true) && ($_SERVER['REQUEST_METHOD']??'')==='POST') {
            cb_crf_vyzaduj();
            $id=filter_var($_POST['id_sdeleni']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($id===false) { throw new CbUserVisibleException('Neplatné sdělení.'); }
            cb_sdeleni_zaznamenej(db(),$user,$id,$action==='precteno');
            $data=cb_sdeleni_osobni_odpoved(db(),$user);
        } else { throw new CbUserVisibleException('Neplatný požadavek na sdělení.'); }
        echo json_encode(['ok'=>true]+$data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code($error instanceof CbUserVisibleException ? (in_array($error->getCode(),[401,403],true)?$error->getCode():400) : 500);
        echo json_encode(['ok'=>false,'err'=>cb_chyba_uzivatel($error,['module'=>'SYSTEM','action'=>'Veřejné info'])],JSON_UNESCAPED_UNICODE);
    }
    exit;
}
