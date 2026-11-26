<?php
/* Co-Tým eviduje vlastní připojení a vydá doklad pro společnou obnovu, bez změny registrace IS. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
require_once __DIR__.'/../../common/lib/duveryhodne_zarizeni.php';
require_once __DIR__.'/../../common/lib/push_obnova.php';
require_once __DIR__.'/../uk_lib/uk_tym_push_doklad.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try{
    [$db,$a]=uk_tym_http();
    if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new DomainException('Příliš velký požadavek.');
    $d=json_decode(file_get_contents('php://input'),true,16,JSON_THROW_ON_ERROR);$token=(string)($d['token']??'');
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Neplatné zařízení.');
    $sub=$d['subscription']??null;
    if($sub!==null)cb_push_obnova_validace($sub);
    $db->begin_transaction();
    try {
        $row=uk_sql($db,'SELECT id,uzivatel,uzivatel_typ,zruseno FROM uk_zarizeni WHERE token_hash=? FOR UPDATE',[hash('sha256',$token)])->get_result()->fetch_assoc();
        if($row && ((int)$row['uzivatel']!==(int)$a['id'] || (int)$row['uzivatel_typ']!==(int)$a['typ'] || $row['zruseno']!==null)){
            // Změna přihlášeného účtu ukončí pouze staré připojení Co-Týmu, jeho vlastníka nepřepisuje.
            if($row['zruseno']===null){
                uk_sql($db,'UPDATE uk_zarizeni SET zruseno=NOW(6) WHERE id=? AND zruseno IS NULL',[(int)$row['id']]);
                cb_zarizeni_udalost($db,'co_tym',(int)$row['uzivatel'],(int)$row['uzivatel_typ'],(int)$row['id'],'pripojeni_ukonceno','V prohlížeči byl ověřen jiný účet; identita IS zůstává beze změny.');
            }
            $db->commit();http_response_code(409);echo '{"ok":false,"token_obnovit":true}';exit;
        }
        if(!$row){
            $registered=(int)$a['typ']===1 ? cb_duveryhodne_zarizeni_cookie_id($db,(int)$a['id']) : 0;
            uk_sql($db,'INSERT INTO uk_zarizeni(token_hash,uzivatel,uzivatel_typ,is_registrace) VALUES(?,?,?,?)',[hash('sha256',$token),(int)$a['id'],(int)$a['typ'],$registered?:null]);
            $device=(int)$db->insert_id;
            cb_zarizeni_udalost($db,'co_tym',(int)$a['id'],(int)$a['typ'],$device,'pripojeni_vytvoreno','Samostatné připojení Co-Týmu.',(int)$a['id'],$registered?:null);
        }else{$device=(int)$row['id'];uk_sql($db,'UPDATE uk_zarizeni SET naposledy=NOW() WHERE id=?',[$device]);}
        if($sub!==null)cb_zarizeni_push_uloz($db,'co_tym',(int)$a['id'],(int)$a['typ'],$device,$sub);
        cb_zarizeni_opravneni($db,'co_tym',(int)$a['id'],(int)$a['typ'],$device,(string)($d['permission']??'unknown'));
        if(!empty($d['vstup']))cb_zarizeni_udalost($db,'co_tym',(int)$a['id'],(int)$a['typ'],$device,'aplikace_otevrena',
            (int)$a['typ']===1?'Ověřeno vlastní existující session IS.':'Ověřeno vlastní existující externí session Co-Týmu.',(int)$a['id']);
        $db->commit();
    }catch(Throwable $error){$db->rollback();throw $error;}
    uk_tym_push_doklad_vydat($a,$device);
    echo '{"ok":true}';
}catch(Throwable $e){error_log('Co-Tým evidence zařízení: '.get_class($e));http_response_code(400);echo '{"ok":false}';}
