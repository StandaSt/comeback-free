<?php
declare(strict_types=1);
/* HTTP obnova IS pro stránku i worker ověří podpis cookie a předá diagnostiku; registraci nemění. */
if (($_GET['cb_push_obnova']??'')!=='1') return;
require_once __DIR__.'/duveryhodne_zarizeni.php';
require_once __DIR__.'/push_obnova.php';
require_once __DIR__.'/push_obnova_dohled.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {http_response_code(405);echo '{"ok":false}';exit;}
$sessionUser=(int)($_SESSION['cb_user']['id_user']??0);
if ($method==='POST') {
    cb_crf_vyzaduj();
    // Po ověření tokenu už obnova session nemění. Dlouhým čekáním nemá blokovat běžnou práci.
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
}
try {
    $db=db();$user=cb_duveryhodne_zarizeni_vlastnik($db);
    // Znalost ID ani přihlášená session PC nenahrazuje důkaz konkrétního telefonu.
    if ($user<=0 || ($sessionUser>0 && $sessionUser!==$user)) {
        echo '{"ok":true,"registered":false}';exit;
    }
    $device=cb_duveryhodne_zarizeni_cookie_id($db,$user);
    if ($device<=0) {echo '{"ok":true,"registered":false}';exit;}
    // Worker si načte čerstvý CSRF až po ověření cookie. GET nemění odběr a odpověď chrání stejný původ.
    if ($method==='GET') {
        echo json_encode(['ok'=>true,'registered'=>true,'csrf'=>cb_crf_token(),
            'vapid'=>defined('CB_VAPID_PUBLIC')?(string)CB_VAPID_PUBLIC:''],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        exit;
    }
    $raw=file_get_contents('php://input',false,null,0,8193);
    if ($raw===false || strlen($raw)>8192) throw new DomainException('Požadavek je příliš velký.');
    $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new DomainException('Neplatná data.');
    $out=cb_push_obnova_merit($db,'is',$user,1,$device,$data,static function() use($db,$user,$device,$data): array {
        $db->begin_transaction();
        try {
            $stmt=cb_push_obnova_zamknout(static fn()=>cb_zarizeni_sql($db,
                "SELECT id FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 AND overeni_stav='potvrzena' FOR UPDATE",[$device,$user]));
            $owned=$stmt->get_result()->fetch_assoc();$stmt->close();
            if (!$owned) throw new RuntimeException('Registrace telefonu již není aktivní.',401);
            $out=cb_push_obnova_vyrid($db,'is',$user,$device,$data);
            $db->commit();return $out;
        } catch (Throwable $error) {$db->rollback();throw $error;}
    });
    echo json_encode(['ok'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $code=(int)$error->getCode();http_response_code(in_array($code,[401,409],true)?$code:($error instanceof DomainException?400:500));
    $message=$error instanceof DomainException || in_array($code,[401,409],true)?$error->getMessage():'Obnovu oznámení se nepodařilo uložit. Zkuste to znovu.';
    if (http_response_code()===500) error_log('Obnova push IS: '.get_class($error));
    echo json_encode(['ok'=>false,'err'=>$message],JSON_UNESCAPED_UNICODE);
}
exit;
