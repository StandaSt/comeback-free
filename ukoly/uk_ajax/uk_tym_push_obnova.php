<?php
declare(strict_types=1);
/* Ověří zařízení Co-Týmu a předá kontrolu, uložení a diagnostiku společné obnově. */
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
require_once __DIR__.'/../uk_lib/uk_tym_push_doklad.php';
require_once __DIR__.'/../../common/lib/push_obnova.php';
require_once __DIR__.'/../../common/lib/push_obnova_dohled.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method,['GET','POST'],true)) { http_response_code(405); echo '{"ok":false}'; exit; }
if ($method==='POST') cb_crf_vyzaduj();
try {
    $db=db_connect();
    $proof=uk_tym_push_doklad_nacist($db);
    if (!$proof) { echo '{"ok":true,"registered":false}'; exit; }
    $select='SELECT id FROM uk_zarizeni WHERE id=? AND uzivatel=? AND uzivatel_typ=? AND zruseno IS NULL';
    $params=[$proof['device'],$proof['user'],$proof['type']];
    if ($method==='GET') {
        $stmt=cb_zarizeni_sql($db,$select,$params);
        $owned=$stmt->get_result()->fetch_assoc();$stmt->close();
        $out=$owned?['registered'=>true,'csrf'=>cb_crf_token(),'vapid'=>CB_VAPID_PUBLIC]:['registered'=>false];
        echo json_encode(['ok'=>true]+$out,JSON_THROW_ON_ERROR);exit;
    }
    // Token a účet už jsou ověřené; technický požadavek nemusí držet relaci aplikace.
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $raw=file_get_contents('php://input',false,null,0,8193);
    if ($raw===false || strlen($raw)>8192) throw new DomainException('Příliš velký požadavek.');
    $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new DomainException('Neplatná data.');
    if (($data['action']??'')==='report') {
        $stmt=cb_zarizeni_sql($db,$select,$params);
        $owned=$stmt->get_result()->fetch_assoc();$stmt->close();
        if (!$owned) {echo '{"ok":true,"registered":false}';exit;}
    }
    $out=cb_push_obnova_merit($db,'co_tym',$proof['user'],$proof['type'],$proof['device'],$data,
        static function() use($db,$proof,$select,$params,$data): array {
            $db->begin_transaction();
            try {
                $stmt=cb_push_obnova_zamknout(static fn()=>cb_zarizeni_sql($db,$select.' FOR UPDATE',$params));
                $owned=$stmt->get_result()->fetch_assoc();$stmt->close();
                $out=$owned?cb_push_obnova_vyrid($db,'co_tym',$proof['user'],$proof['device'],$data,$proof['type']):['registered'=>false];
                $db->commit();return $out;
            } catch (Throwable $error) {$db->rollback();throw $error;}
        });
    echo json_encode(['ok'=>true]+$out,JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $status=$error instanceof DomainException ? ($error->getCode()===409?409:400) : 500;
    http_response_code($status);
    if ($status===500) error_log('Obnova push Co-Tým: '.get_class($error));
    echo json_encode(['ok'=>false,'err'=>$status<500?$error->getMessage():'Obnovu oznámení se nepodařilo dokončit.'],JSON_THROW_ON_ERROR);
}
