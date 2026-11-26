<?php
declare(strict_types=1);
// Merime take bootstrap; zaznam je povolen az po overeni identity.
require_once __DIR__.'/../../common/lib/diagnostika_vykonu.php';
cb_diag_server_start('co_link');
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';
/* Co-Link: ověřené HTTP akce včetně přeposlání zprávy, obnovy vlastního odběru a diagnostiky. */
require_once __DIR__ . '/../co_lib/co_data.php';
require_once __DIR__ . '/../co_lib/co_vyrizeni.php';
require_once __DIR__ . '/../co_lib/co_ukoly.php';
// QR sluzby nacitaji jednotlive DB operace; pri samotnem include zadny QR dotaz neprobehne.
require_once __DIR__ . '/../co_lib/co_qr_vytvoreni.php';
require_once __DIR__ . '/../co_lib/co_qr_pripojeni.php';
// Souvisejici sluzby nacitaji definice; pri samotnem include se zadna operace ani dotaz neprovadi.
require_once __DIR__ . '/../co_lib/co_sprava_kanalu.php';
require_once __DIR__ . '/../co_lib/co_sprava_zarizeni.php';
require_once __DIR__ . '/../co_lib/co_nastaveni.php';
require_once __DIR__ . '/../co_lib/co_vyuziti.php';
require_once __DIR__ . '/../co_lib/co_podrobnosti_konverzace.php';
// Zmenu clenstvi skupiny overuje samostatna sluzba podle skutecneho zakladatele.
require_once __DIR__ . '/../co_lib/co_skupina_clenove.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$pushMessage=0;

try {
    if(!co_pripraveno()) co_chyba('Co-Link zatím není připravený k používání.',503);
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if(!in_array($method,['GET','POST'],true)) co_chyba('Nepodporovaná metoda.',405);
    $action=(string)($_GET['akce']??'stav');
    $d=[];
    if($method==='POST') {
        co_puvod();
        if(str_contains($_SERVER['CONTENT_TYPE']??'','application/json')) {
            $raw=file_get_contents('php://input',false,null,0,1048577);
            if($raw===false || strlen($raw)>1048576) co_chyba('Požadavek je příliš velký.',413);
            $d=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($d)) co_chyba('Neplatná data.');
        } else $d=$_POST;
    }
    if(in_array($action,['is_pripojit','qr_pripojit'],true)) {
        if($method!=='POST') co_chyba('Připojení vyžaduje potvrzení.',405);
        if($action==='is_pripojit') {
            require_once __DIR__.'/../../common/lib/session_boot.php';
            require_once __DIR__.'/../../common/lib/ochrana_crf.php';
            require_once __DIR__.'/../../common/lib/prebrani_prav.php';
            if(empty($_SESSION['login_ok']) || !cb_session_validate_after_login() || cb_prebrani_prav_profil()!==null) co_chyba('Přihlaste se do IS pod vlastním účtem.',401);
            cb_crf_vyzaduj();
            $pcToken=cb_pc_cookie_token(false);
            if($pcToken==='') co_chyba('Nelze ověřit zařízení IS.',401);
            $out=co_transakce(static function() use ($d,$pcToken): array {
                $user=(int)$_SESSION['cb_user']['id_user'];
                $out=co_pripoj($user,(string)($d['nazev']??'Počítač'),hash('sha256',$pcToken));
                co_audit($user,'zarizeni_pripojeno',(int)$out['zarizeni'],['zarizeni'=>(int)$out['zarizeni'],'prostredi'=>'IS']);
                return $out;
            });
        } else {
            $out=co_qr_pripoj((string)($d['token']??''),(string)($d['nazev']??'Telefon'));
        }
        echo json_encode(['ok'=>true]+$out,JSON_UNESCAPED_UNICODE); exit;
    }
    $identity=co_identita();
    if(!$identity) co_chyba('Připojení vypršelo nebo bylo odvoláno. Připojte zařízení znovu přes IS.',401);
    // Stejně jako identita: čtecí bootstrap vlastního workeru; všechny zápisy nadále ověřují původ i CSRF.
    if($action==='push_boot'&&$method==='GET') {
        echo json_encode(['ok'=>true,'registered'=>true,'csrf'=>$identity['csrf'],
            'vapid'=>defined('CB_VAPID_PUBLIC')?(string)CB_VAPID_PUBLIC:''],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        exit;
    }
    // Stejne udaje jako v HTML bootu. GET pouze overi existujici cookie; ostatni akce dale vyzaduji CSRF.
    if($action==='identita'&&$method==='GET') {
        echo json_encode(['ok'=>true,'identita'=>['id'=>(int)$identity['id_user'],'jmeno'=>$identity['jmeno'],'csrf'=>$identity['csrf']]],JSON_UNESCAPED_UNICODE);
        exit;
    }
    $user=(int)$identity['id_user'];
    cb_diag_bind($user,['device'=>(int)$identity['zarizeni'],'conversation'=>(int)($_GET['konverzace']??$d['konverzace']??0),'search_chars'=>mb_strlen((string)($_GET['hledat']??''))]);
    // Vazba plati i pro cteni: stare okno po zmene uctu nesmi nacist konverzace nove identity.
    co_csrf($identity);
    require_once __DIR__.'/../co_lib/co_cinnost.php';
    co_cinnost_identita_pred_operaci();
    $readActions=['stav','zpravy','lide','precteni','nastaveni','kanaly','zarizeni','clenove','k_vyrizeni','vyuziti'];
    if($method==='GET' && !in_array($action,$readActions,true)) co_chyba('Tato akce vyžaduje POST.',405);
    $out=[];
    switch($action) {
        // Samostatny Co-Link predava svoji overenou identitu; nikoli ID z formulare.
        case 'ukol_prijemci':
            $out=['people'=>co_ukoly_prijemci($user)];break;
        case 'ukol_vytvorit':
            $out=['id'=>co_ukol_vytvorit($user,$d,$_FILES['prilohy']??[])];break;
        case 'vyuziti':
            $out=co_vyuziti_nacist($user,(string)($_GET['obdobi']??'30dni'),max(0,(int)($_GET['uzivatel']??0))); break;
        case 'vyuziti_aktivita':
            co_vyuziti_aktivita($user,(int)$identity['zarizeni'],$d); break;
        case 'otevreno':
            cb_zarizeni_udalost(db(),'co_link',$user,1,(int)$identity['zarizeni'],'prihlaseni_dokonceno',($d['prostredi']??'')==='is'?'Otevřeno z vlastní session IS.':'Otevřeno ověřeným vlastním připojením Co-Linku.',$user);
            co_audit($user,'co_link_otevren',null,['prostredi'=>($d['prostredi']??'')==='is'?'IS':'Samostatný Co-Link','zarizeni'=>(int)$identity['zarizeni']]); break;
        case 'stav':
            $out=['ja'=>['id'=>$user,'jmeno'=>$identity['jmeno']],'prava'=>co_prava($user),'konverzace'=>co_seznam($user),'vyrizeni'=>co_vyrizeni_stav($user),'ukoly'=>co_ukoly_dostupne($user)]; break;
        case 'lide':
            // Ciselniky maji vlastni DB operace; jejich pole a poradi zustavaji zachovany.
            require_once __DIR__ . '/../co_db/co_sloty_nacist.php';
            require_once __DIR__ . '/../co_db/co_funkce_nacist.php';
            $out=co_adresar()+['sloty'=>co_sloty_nacist(),
                'funkce'=>co_funkce_nacist()]; break;
        case 'zpravy':
            $out=co_zpravy($user,(int)($_GET['konverzace']??0),(int)($_GET['pred']??0),trim((string)($_GET['hledat']??'')),(int)($_GET['okolo']??0),(int)($_GET['vlakno']??0)); break;
        case 'clenove':
            $out=co_konverzace_clenove($user,(int)($_GET['konverzace']??0)); break;
        case 'odeslat': $out=co_odeslat($user,$d); break;
        case 'preposlat':
            require_once __DIR__.'/../co_lib/co_preposlani.php';
            $out=co_preposlat($user,$d); break;
        case 'upravit': case 'smazat': $out=co_men_zpravu($user,array_replace($d,['akce'=>$action])); break;
        case 'precteno':
            // Otevření potvrzuje celou konverzaci; starší klientský seznam zpráv už rozsah neomezuje.
            co_precteno($user,(int)($d['konverzace']??0));
            $out=['konverzace'=>co_seznam($user)]; break;
        case 'k_vyrizeni':
            co_vyrizeni_vyzadovat();
            $out=['zpravy'=>co_vyrizeni_seznam_nacist($user)]; break;
        case 'vyrizeni':
            $out=['vyrizeni'=>co_vyrizeni_zmenit($user,(int)($d['zprava']??0),!empty($d['oznaceno']))]; break;
        case 'precteni':
            $out=co_zprava_precteni($user,(int)($_GET['zprava']??0)); break;
        case 'reakce': co_reakce($user,(int)($d['zprava']??0),(string)($d['emoji']??'')); break;
        case 'soukroma': $out=co_soukroma($user,$d); break;
        case 'skupina_clenove': co_skupina_clenove_ulozit($user,$d); break;
        case 'kanal_ulozit': $out=co_kanal_uloz($user,$d); break;
        case 'kanaly':
            $out=co_kanaly_sprava($user); break;
        case 'ztisit':
            co_konverzace_ztisit($user,$d); break;
        case 'qr':
            $out=co_qr_vytvor($user); break;
        case 'zarizeni':
            $out=co_zarizeni_seznam($user,$identity['zarizeni']); break;
        case 'odvolat':
            co_zarizeni_odvolat($user,(int)($d['id']??0)); break;
        case 'odhlasit':
            co_zarizeni_odhlasit($identity['zarizeni'],$user); break;
        case 'push':
            co_zarizeni_push_ulozit($identity['zarizeni'],$d,$user); break;
        case 'push_obnova':
            require_once __DIR__.'/../../common/lib/push_obnova_dohled.php';
            $device=(int)$identity['zarizeni'];
            // Obnovu a hlášení vážeme na tutéž identitu, kterou už ověřil token Co-Linku.
            $out=cb_push_obnova_merit(db(),'co_link',$user,1,$device,$d,
                static fn()=>co_zarizeni_push_obnovit($device,$d,$user)); break;
        case 'push_opravneni':
            cb_zarizeni_opravneni(db(),'co_link',$user,1,(int)$identity['zarizeni'],(string)($d['permission']??'unknown')); break;
        case 'nastaveni':
            $out=co_nastaveni_nacist(); break;
        case 'nastaveni_ulozit':
            co_nastaveni_ulozit($user,$d); break;
        case 'nahrat':
            // Nahravaci sluzba sklada samostatne overeni, ulozeni a jednotlive DB operace.
            require_once __DIR__.'/../co_lib/co_priloha_nahrat.php';
            $out=co_nahrat($user); break;
        default: co_chyba('Neznámá akce.',404);
    }
    if($method==='POST') co_zarizeni_aktivitu_obnovit($identity['zarizeni']);
    $response=json_encode(['ok'=>true]+$out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    // Síťové doručení smí začít až po uzavření transakce běžné nebo přeposlané zprávy.
    if(in_array($action,['odeslat','preposlat'],true)) $pushMessage=(int)$out['id'];
    cb_diag_response(strlen($response));
    echo $response;
} catch(DomainException $e) {
    http_response_code(in_array($e->getCode(),[400,401,403,404,405,409,410,413,503],true)?$e->getCode():400);
    cb_diag_response();
    echo json_encode(['ok'=>false,'err'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
} catch(Throwable $e) {
    error_log('Co-Link API: '.get_class($e).' / '.$e->getCode());
    http_response_code(500);
    cb_diag_response();
    echo json_encode(['ok'=>false,'err'=>'Požadavek se nepodařilo dokončit. Zkuste ho znovu.'],JSON_UNESCAPED_UNICODE);
}

// PHP-FPM vrati potvrzeni pred sitovym cekanim. Zadny CRON ani dalsi pozadavek neni potreba.
if($pushMessage>0) {
    if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if(function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try {
        // Okamzity push pouziva samostatne sluzby a jednotlive DB operace.
        require_once __DIR__.'/../co_lib/co_push_ihned.php';
        co_push_ihned($pushMessage);
    } catch(Throwable $error) {
        // Ani chyba nacitani odesilace nesmi pridat chybovy JSON k jiz potvrzene zprave.
        error_log('Co-Link push inicializace: '.get_class($error).' / '.$error->getCode());
    }
}
