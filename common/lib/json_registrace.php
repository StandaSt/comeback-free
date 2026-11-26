<?php
declare(strict_types=1);
/* Zpracuje stav a zrušení vlastního pokusu; dokončená registrace nikdy sama nepřihlásí čekající PC. */
require_once __DIR__.'/parovani_zarizeni.php';
cb_parovani_http();
$pairAction=(string)($_GET['action']??'');
if (!in_array($pairAction,['registrace_check','registrace_abort'],true)) return;
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__.'/prvni_vstup.php';
require_once __DIR__.'/ochrana_crf.php';
$idUser=(int)($_SESSION['cb_user']['id_user']??0);
if ($idUser<=0 || (empty($_SESSION['login_ok']) && empty($_SESSION['cb_auth_ok']))) {
    http_response_code(401);echo '{"ok":false}';exit;
}
if ($pairAction==='registrace_abort') {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !cb_crf_platny()) {http_response_code(403);echo '{"ok":false}';exit;}
    // Zrušení patří jen pokusu této session, nikoli všem rozpracovaným telefonům uživatele.
    $id=(int)($_SESSION['cb_parovani_pokus']['id']??0);
    if ($id>0 && cb_parovani_schema(db())) {
        db()->begin_transaction();
        try{
        $stmt=db()->prepare("UPDATE push_parovani SET aktivni=0,stav='zruseno',duvod='zruseno' WHERE id=? AND id_user=? AND pouzito_kdy IS NULL");
        $stmt->bind_param('ii',$id,$idUser);$stmt->execute();$stmt->close();
        cb_zarizeni_udalost(db(),'is',$idUser,1,null,'parovani_zruseno','Uživatel ukončil pouze nedokončený pokus.',$idUser,$id);
        db()->commit();
        }catch(Throwable $error){db()->rollback();throw $error;}
    }
    cb_session_forget_auth();unset($_SESSION['cb_local_login_user_id']);
    echo '{"ok":true}';exit;
}
$user=cb_prvni_vstup_user(db(),$idUser);
if (!$user) {http_response_code(401);echo '{"ok":false}';exit;}
$paired=cb_parovani_dokoncene(db(),$user);
$r=cb_parovani_nacti(db(),(int)($_SESSION['cb_parovani_pokus']['id']??0),$idUser);
$reason=$r ? (string)$r['duvod'] : '';
$seconds=$r ? max(0,(int)$r['zbyva_sec']) : 0;
if ($r && !$paired && $seconds===0 && in_array($reason,['vytvoreno','otevreno'],true)) $reason='vyprselo';
// Párování neposkytuje přihlášení PC; jeho vstup vyžaduje vlastní dokončení 2FA nebo přihlašovací e-mail.
echo json_encode(['ok'=>true,'paired'=>$paired,'poradi'=>(int)($r['poradi']??0),'zbyva_sec'=>$seconds,
    'duvod'=>cb_parovani_duvod($reason),'cil'=>!empty($_SESSION['login_ok'])?cb_login_target_url():cb_login_url()],JSON_UNESCAPED_UNICODE);
exit;
