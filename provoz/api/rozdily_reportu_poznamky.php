<?php
// Cte a pridava spolecne poznamky polozek; autora a cas urcuje server, puvodni reporty se nemeni.
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/session_boot.php';
require_once __DIR__.'/../../common/config/secrets.php';
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../lib/rozdily_reportu_data.php';
require_once __DIR__.'/../lib/rozdily_reportu_poznamky.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (!empty($_SESSION['login_ok'])&&!cb_session_validate_after_login()) { cb_session_forget_auth(); }
    if (empty($_SESSION['login_ok'])) { throw new RuntimeException('Přihlaste se znovu.',401); }
    if (!cb_rr_ma_pravo()) { throw new RuntimeException('Nemáte právo na rozdíly reportů.',403); }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if (!in_array($method,['GET','POST'],true)) { throw new RuntimeException('Nepovolená metoda.',405); }
    $input=$method==='POST'?$_POST:$_GET;
    $item=$input['item']??'';
    if (!is_string($item)||!array_key_exists($item,cb_rr_polozky())) { throw new InvalidArgumentException('Neplatná položka.'); }
    $db=db();
    if (!cb_rr_poznamky_stav($db)['ready']) { throw new RuntimeException('Poznámky čekají na instalaci připraveného SQL.'); }
    if ($method==='POST') {
        $token=$input['token']??null;
        if (!is_string($token)||empty($_SESSION['rr_note_token'])||!hash_equals($_SESSION['rr_note_token'],$token)) { throw new RuntimeException('Neplatný bezpečnostní token. Obnovte přehled.',403); }
        $request=$input['request']??'';
        if (!is_string($request)||!preg_match('/^[a-f0-9-]{36}$/D',$request)) { throw new InvalidArgumentException('Neplatné označení požadavku.'); }
        if (!is_string($input['html']??null)) { throw new InvalidArgumentException('Chybí text poznámky.'); }
        $html=cb_rr_poznamka_html($input['html']);
        $user=(int)($_SESSION['cb_user']['id_user']??0);
        $author=cb_osoba_jmeno($_SESSION['cb_user']??[]);
        if ($user<=0||$author==='') { throw new RuntimeException('Nelze určit autora poznámky.',403); }
        $now=(new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')))->format('Y-m-d H:i:s');
        // Kazdy prispevek je samostatny INSERT; soubezne odpovedi se neztrati a opakovany pozadavek nevytvori kopii.
        $stmt=$db->prepare('INSERT INTO report_rozdily_poznamky(polozka,id_user,autor,zadano,obsah,pozadavek) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id_poznamky=id_poznamky');
        $stmt->bind_param('sissss',$item,$user,$author,$now,$html,$request);$stmt->execute();$stmt->close();
    }
    $stmt=$db->prepare('SELECT autor,zadano,obsah FROM report_rozdily_poznamky WHERE polozka=? ORDER BY id_poznamky');
    $stmt->bind_param('s',$item);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    echo json_encode(['ok'=>true,'html'=>cb_rr_poznamky_zobraz($rows),'count'=>count($rows)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $code=in_array($e->getCode(),[401,403,405],true)?$e->getCode():400;http_response_code($code);
    echo json_encode(['ok'=>false,'message'=>$e instanceof mysqli_sql_exception?'Poznámky se nepodařilo načíst nebo uložit.':$e->getMessage()],JSON_UNESCAPED_UNICODE);
}
