<?php
declare(strict_types=1);
/* Přidává e-mailem ověřené profily telefonu; cizího vlastníka odmítne před průvodcem a výslovná výměna ruší staré profily až po návratu cookie. */
require_once __DIR__.'/../lib/session_boot.php';
require_once __DIR__.'/../lib/app.php';
require_once __DIR__.'/../lib/system.php';
require_once __DIR__.'/../config/secrets.php';
require_once __DIR__.'/../lib/prvni_vstup.php';
require_once __DIR__.'/../lib/parovani_zarizeni.php';
require_once __DIR__.'/../lib/duveryhodne_zarizeni.php';
require_once __DIR__.'/../lib/zarizeni_historie.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('X-Frame-Options: DENY');

/** Samotný přeposlaný párovací token neprokazuje cílový prohlížeč; doklad vznikl při ověření e-mailu. */
function cb_pair_cil_overen(array $pair,string $token): bool
{
    $proof=(array)($_SESSION['cb_registrace_cil']??[]);
    return (int)($proof['user']??0)===(int)$pair['id_user'] && !empty($pair['prohlizec_hash'])
        && hash_equals((string)($proof['pokus']??''),hash('sha256',$token))
        && hash_equals((string)$pair['prohlizec_hash'],hash('sha256',(string)($proof['doklad']??'')));
}

/** Uložený krok smí opakovat pouze původní cílová session; nový záznam se při ztracené odpovědi nevytváří. */
function cb_pair_rozpracovany(string $token): ?array
{
    $saved=(array)($_SESSION['cb_registrace_cookie']??[]);
    if(!cb_login_email_format($token) || !hash_equals((string)($saved['pokus']??''),hash('sha256',$token)))return null;
    $stmt=db()->prepare("SELECT *,TIMESTAMPDIFF(SECOND,NOW(),expirace) zbyva_sec FROM push_parovani WHERE token_hash=UNHEX(SHA2(?,256)) AND id_user=? AND id_zarizeni=? AND stav IN ('ulozeno','dokonceno') AND expirace>NOW() LIMIT 1");
    $uid=(int)($saved['user']??0);$device=(int)($saved['zarizeni']??0);
    $stmt->bind_param('sii',$token,$uid,$device);$stmt->execute();$pair=$stmt->get_result()->fetch_assoc();$stmt->close();
    $user=$pair?cb_prvni_vstup_user(db(),(int)$pair['id_user']):null;
    return $pair && $user && (int)$user['aktivni']===1 && hash_equals(cb_login_email_identita($user),(string)$pair['identita_hash']) && cb_pair_cil_overen($pair,$token)?$pair:null;
}

/** Staré odkazy bez nového ověření identity ani dokončený nebo prošlý pokus už registraci neotevřou. */
function cb_find_pair_token(string $token): ?array
{
    if (preg_match('/\A[a-f0-9]{64}\z/D',$token)!==1 || !cb_parovani_schema(db())) return null;
    $stmt=db()->prepare('SELECT *,TIMESTAMPDIFF(SECOND,NOW(),expirace) zbyva_sec FROM push_parovani WHERE token_hash=UNHEX(SHA2(?,256)) AND aktivni=1 AND poradi IS NOT NULL AND pouzito_kdy IS NULL AND expirace>NOW() LIMIT 1');
    $stmt->bind_param('s',$token);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$r || !cb_pair_cil_overen($r,$token)) return null;
    $user=cb_prvni_vstup_user(db(),(int)$r['id_user']);
    return $user && (int)$user['aktivni']===1 && hash_equals(cb_login_email_identita($user),(string)$r['identita_hash']) ? $r : null;
}

/** Přenesený platný QR smí pouze vysvětlit cizího vlastníka; bez cílového dokladu tím nevydává právo registrovat. */
function cb_pair_cizi_zprava(string $token): string
{
    if(!cb_login_email_format($token) || !cb_parovani_schema(db()))return '';
    $stmt=db()->prepare('SELECT *,TIMESTAMPDIFF(SECOND,NOW(),expirace) zbyva_sec FROM push_parovani WHERE token_hash=UNHEX(SHA2(?,256)) AND aktivni=1 AND poradi IS NOT NULL AND pouzito_kdy IS NULL AND expirace>NOW() LIMIT 1');
    $stmt->bind_param('s',$token);$stmt->execute();$pair=$stmt->get_result()->fetch_assoc();$stmt->close();
    return $pair?cb_telefon_cizi_zprava(db(),(int)$pair['id_user'],true):'';
}

/** Odběr musí být platný Web Push se známým poskytovatelem; do odpovědí ani diagnostiky jeho tajemství nepatří. */
function cb_pair_subscription(array $sub): array
{
    $endpoint=(string)($sub['endpoint']??'');$url=parse_url($endpoint);$host=strtolower((string)($url['host']??''));
    if (($url['scheme']??'')!=='https' || isset($url['user']) || isset($url['pass']) || isset($url['port'])
        || !preg_match('~^(?:fcm\.googleapis\.com|web\.push\.apple\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com|[a-z0-9-]+\.notify\.windows\.com)$~D',$host) || strlen($endpoint)>2048) {
        throw new DomainException('Prohlížeč neposkytl podporovaný odběr oznámení. Otevřete registraci v prohlížeči s podporou oznámení.');
    }
    $keys=(array)($sub['keys']??[]);$public=(string)($keys['p256dh']??'');$auth=(string)($keys['auth']??'');
    $decode=static fn(string $s)=>base64_decode(strtr($s,'-_','+/'),true);
    if (!is_string($decode($public)) || strlen($decode($public))!==65 || !is_string($decode($auth)) || strlen($decode($auth))!==16) throw new DomainException('Prohlížeč neposkytl platný odběr oznámení.');
    return [$endpoint,$public,$auth];
}

/** Před obnovou subscription zkontroluje vlastníka; funkční cizí odběr se nikdy neodhlašuje. */
function cb_pair_odber_priprav(mysqli $db, int $user, string $endpoint): bool
{
    if(cb_telefon_cizi_vlastnik($db,$user,$endpoint))throw new DomainException(cb_telefon_cizi_zprava($db,$user,true,$endpoint));
    $owner=cb_duveryhodne_zarizeni_vlastnik($db);
    if ($owner>0 && $owner!==$user) throw new DomainException('Tento prohlížeč je registrovaný jinému uživateli. Jeho registraci nelze převzít. Použijte vlastní telefon.');
    if ($endpoint==='') return false;
    $stmt=$db->prepare('SELECT id_user,aktivni FROM push_zarizeni WHERE endpoint_hash=UNHEX(SHA2(?,256))');
    $stmt->bind_param('s',$endpoint);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    $stale=false;$active=false;
    foreach($rows as $r){
        if ((int)$r['aktivni']===1 && (int)$r['id_user']!==$user) throw new DomainException('Tento prohlížeč má platnou registraci jiného uživatele. Použijte vlastní telefon; původní registrace zůstala zachovaná.');
        if ((int)$r['id_user']===$user){$stale=$stale||(int)$r['aktivni']===0;$active=$active||(int)$r['aktivni']===1;}
    }
    // Historický odběr není důvod odhlásit funkční subscription; nová registrace má vlastní nové ID.
    return false;
}

/** Pořadí zámků účet → párování → zařízení brání dvojímu použití a přepsání zařízení souběžným požadavkem. */
function cb_pair_complete(mysqli $db, string $token, array $subscription, string $name): int
{
    $initial=cb_find_pair_token($token)??cb_pair_rozpracovany($token);
    if (!$initial) throw new DomainException('Registrační odkaz vypršel, byl již použit nebo již neplatí.');
    [$endpoint,$public,$auth]=cb_pair_subscription($subscription);$uid=(int)$initial['id_user'];$pairId=(int)$initial['id'];
    $lock=cb_telefon_odber_zamek($db,$endpoint);
    $db->begin_transaction();
    try {
        $stmt=$db->prepare('SELECT id_user FROM user WHERE id_user=? FOR UPDATE');$stmt->bind_param('i',$uid);$stmt->execute();$stmt->get_result()->fetch_assoc();$stmt->close();
        $stmt=$db->prepare('SELECT *,expirace>NOW() platny FROM push_parovani WHERE id=? AND id_user=? FOR UPDATE');
        $stmt->bind_param('ii',$pairId,$uid);$stmt->execute();$pair=$stmt->get_result()->fetch_assoc();$stmt->close();
        $user=cb_prvni_vstup_user($db,$uid);
        if(!$user || (int)$user['aktivni']!==1 || !hash_equals((string)$initial['identita_hash'],cb_login_email_identita($user)))throw new DomainException('Přihlašovací údaje se změnily.');
        if($pair && in_array($pair['stav'],['ulozeno','dokonceno'],true) && !empty($pair['platny']) && cb_pair_cil_overen($pair,$token)){
            $saved=(array)($_SESSION['cb_registrace_cookie']??[]);
            $fingerprint=hash('sha256',$endpoint."\0".$public."\0".$auth);
            if(!hash_equals((string)($saved['odber']??''),$fingerprint))throw new DomainException('Rozpracovaný odběr se změnil. Původní telefon zůstává platný.');
            $device=(int)$pair['id_zarizeni'];$db->commit();return $device;
        }
        if (!$pair || empty($pair['aktivni']) || empty($pair['platny']) || $pair['pouzito_kdy']!==null || !$user || (int)$user['aktivni']!==1
            || !hash_equals((string)$pair['identita_hash'],cb_login_email_identita($user)) || !cb_pair_cil_overen($pair,$token)) throw new DomainException('Párování už není platné. Ověřte registraci novým e-mailem.');
        // Ani platný registrační odkaz nesmí automaticky zabrat odběr přihlášený na jiného vlastníka.
        cb_pair_odber_priprav($db,$uid,$endpoint);
        // První registrace nesmí odpojit existující telefon, ani když někdo otevře starý párovací e-mail.
        $existing = cb_duveryhodne_zarizeni_aktivni_id($db, $uid);
        $profile=!empty($pair['pridani_profilu']);$change=!empty($pair['zmena_telefonu']);
        if($profile && $change)throw new DomainException('Neplatný účel registrace.');
        if ($existing > 0 && !$change && !$profile) {
            throw new DomainException('Telefon již máte zaregistrovaný. Přidejte prohlížeč nebo výslovně zvolte Mám nový telefon.');
        }
        if(($change || $profile) && ($existing<=0 || $existing!==(int)($pair['nahrazuje_id']??0)))
            throw new DomainException('Registrovaný telefon se od zahájení výměny změnil. Původní registrace zůstala zachovaná.');
        $device=0;
        // Opětovné ověření téhož profilu nevytváří další registraci a nemění jeho dosavadní klíče.
        if($profile){
            $stmt=cb_zarizeni_sql($db,"SELECT id FROM push_zarizeni WHERE id_user=? AND endpoint_hash=UNHEX(SHA2(?,256)) AND aktivni=1 AND overeni_stav='potvrzena' AND COALESCE(telefon_id,id)=? ORDER BY id DESC LIMIT 1 FOR UPDATE",[$uid,$endpoint,$existing]);
            $device=(int)($stmt->get_result()->fetch_assoc()['id']??0);$stmt->close();
        }
        if($device===0){
            // Připravený profil nemá přístup, dokud další požadavek nevrátí jeho vlastní podepsanou cookie.
            $phone=$profile?$existing:null;
            $stmt=$db->prepare("INSERT INTO push_zarizeni (id_user,endpoint,endpoint_hash,klic_public,klic_auth,nazev,aktivni,overeni_stav,vytvoreno,naposledy,telefon_id) VALUES (?,?,UNHEX(SHA2(?,256)),?,?,?,1,'pripravena',NOW(),NOW(),?)");
            $stmt->bind_param('isssssi',$uid,$endpoint,$endpoint,$public,$auth,$name,$phone);$stmt->execute();$device=(int)$db->insert_id;$stmt->close();
        }
        $stmt=$db->prepare("UPDATE push_parovani SET aktivni=0,pouzito_kdy=NOW(),stav='ulozeno',duvod='ulozeno',id_zarizeni=? WHERE id=? AND id_user=? AND aktivni=1 AND pouzito_kdy IS NULL AND expirace>NOW()");
        $stmt->bind_param('iii',$device,$pairId,$uid);$stmt->execute();$changed=$stmt->affected_rows===1;$stmt->close();
        if (!$changed) throw new DomainException('Párování již bylo dokončeno nebo vypršelo.');
        cb_zarizeni_push_uloz($db,'is',$uid,1,$device,$subscription);
        cb_zarizeni_udalost($db,'is',$uid,1,$device,'registrace_ulozena','Čeká na skutečný návrat cookie.',$uid,$pairId,'','pripravena');
        $db->commit();
        $_SESSION['cb_registrace_cookie']=['user'=>$uid,'zarizeni'=>$device,'pokus'=>hash('sha256',$token),'odber'=>hash('sha256',$endpoint."\0".$public."\0".$auth)];
        return $device;
    } catch(Throwable $error){$db->rollback();throw $error;}
    finally{cb_telefon_odber_odemkni($db,$lock);}
}

/** Přidání zachová všechny profily; výměna po důkazu cookie atomicky odvolá každou předchozí registraci. */
function cb_pair_potvrd(mysqli $db, int $user, int $device): void
{
    $proof=(array)($_SESSION['cb_registrace_prokazana']??[]);
    if((int)($proof['user']??0)!==$user || (int)($proof['zarizeni']??0)!==$device || (int)($proof['do']??0)<=time())
        throw new DomainException('Nejprve je nutné ověřit skutečný návrat cookie tohoto telefonu.');
    $stmt=$db->prepare('SELECT endpoint FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1');
    $stmt->bind_param('ii',$device,$user);$stmt->execute();$endpoint=(string)($stmt->get_result()->fetch_assoc()['endpoint']??'');$stmt->close();
    if($endpoint==='')throw new DomainException('Chybí připravený odběr telefonu.');
    $lock=cb_telefon_odber_zamek($db,$endpoint);
    $db->begin_transaction();
    try {
        cb_zarizeni_sql($db,'SELECT id_user FROM user WHERE id_user=? FOR UPDATE',[$user])->close();
        $stmt=cb_zarizeni_sql($db,"SELECT * FROM push_parovani WHERE id_user=? AND id_zarizeni=? AND stav IN ('ulozeno','dokonceno') ORDER BY id DESC LIMIT 1 FOR UPDATE",[$user,$device]);
        $pair=$stmt->get_result()->fetch_assoc();$stmt->close();
        if (!$pair) throw new DomainException('Chybí ověřené párování telefonu.');
        $person=cb_prvni_vstup_user($db,$user);
        if(!$person || (int)$person['aktivni']!==1 || !hash_equals(cb_login_email_identita($person),(string)$pair['identita_hash']))throw new DomainException('Přihlašovací údaje se změnily. Původní registrace zůstává platná.');
        if($pair['stav']!=='dokonceno' && (new DateTimeImmutable((string)$pair['expirace'],new DateTimeZone('Europe/Prague')))->getTimestamp()<=time())throw new DomainException('Platnost registrace vypršela. Původní telefon zůstává platný.');
        cb_pair_odber_priprav($db,$user,$endpoint);
        $stmt=cb_zarizeni_sql($db,'SELECT overeni_stav FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 FOR UPDATE',[$device,$user]);
        $row=$stmt->get_result()->fetch_assoc();$stmt->close();
        if (!$row) throw new DomainException('Registrace není dostupná.');
        if ($pair['stav']==='dokonceno' && $row['overeni_stav']==='potvrzena') {$db->commit();unset($_SESSION['cb_registrace_prokazana']);return;}
        // Mezitím mohl uspět jiný pokus; staré ověření nesmí nahradit nově zaregistrovaný telefon.
        $current=cb_duveryhodne_zarizeni_aktivni_id($db,$user);
        $expected=(!empty($pair['zmena_telefonu']) || !empty($pair['pridani_profilu']))?(int)($pair['nahrazuje_id']??0):0;
        if($current!==$expected)throw new DomainException('Jiný pokus mezitím změnil registrovaný telefon. Jeho registrace zůstala zachovaná.');
        cb_zarizeni_sql($db,"UPDATE push_parovani SET prohlizec_overen=NOW(6),stav='dokonceno',duvod='dokonceno' WHERE id=? AND id_user=? AND id_zarizeni=?",[(int)$pair['id'],$user,$device])->close();
        if($row['overeni_stav']!=='potvrzena')cb_zarizeni_sql($db,"UPDATE push_zarizeni SET overeni_stav='potvrzena' WHERE id=? AND id_user=? AND aktivni=1",[$device,$user])->close();
        cb_telefon_prohlizec_zaznamenej($db,$user,$device);
        if (!empty($pair['zmena_telefonu']) && $expected>0) {
            // Zneplatnění v DB okamžitě odmítne i stále uložené v2/v3 cookies všech starých prohlížečů.
            cb_zarizeni_sql($db,'UPDATE push_zarizeni SET aktivni=0,zrusil_user=?,zruseni_parovani=?,nahrazeno_id=? WHERE id_user=? AND id<>? AND aktivni=1',[$user,(int)$pair['id'],$device,$user,$device])->close();
        }
        cb_zarizeni_sql($db,"UPDATE push_parovani SET aktivni=0,stav='nahrazeno',duvod='nahrazeno' WHERE id_user=? AND id<>? AND (stav IS NULL OR stav NOT IN ('dokonceno','zruseno','nahrazeno'))",[$user,(int)$pair['id']])->close();
        cb_zarizeni_sql($db,"UPDATE user_login_email_token SET zruseno=NOW() WHERE id_user=? AND ucel IN ('parovani','profil','zmena_telefonu') AND pouzito IS NULL AND zruseno IS NULL",[$user])->close();
        cb_zarizeni_udalost($db,'is',$user,1,$device,'registrace_potvrzena',!empty($pair['zmena_telefonu'])?'Uživatel dokončil Mám nový telefon; všechny předchozí profily byly ukončeny.':(!empty($pair['pridani_profilu'])?'Ověřen další profil; dosavadní registrace zůstaly platné.':'První registrace ověřena.'),$user,(int)$pair['id'],$row['overeni_stav'],'potvrzena');
        $db->commit();
        unset($_SESSION['cb_registrace_prokazana']);
    } catch(Throwable $error) {$db->rollback();throw $error;}
    finally{cb_telefon_odber_odemkni($db,$lock);}
}

$token=is_string($_GET['t']??null)?$_GET['t']:'';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    // Cizí web nemůže ani formulářem podstrčit odběr do již otevřené registrace.
    $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
    if (!str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE']??'')),'application/json')
        || (int)($_SERVER['CONTENT_LENGTH']??0)>16384 || ($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site'
        || ($origin!=='' && rtrim($origin,'/')!==rtrim(preg_replace('~^(https?://[^/]+).*$~','$1',cb_url_abs('')),'/'))) {
        http_response_code(403);echo '{"ok":false,"err":"Neplatný požadavek."}';exit;
    }
    $registrationSaved=false;
    try {
        $data=json_decode((string)file_get_contents('php://input'),true,16,JSON_THROW_ON_ERROR);
        $token=is_array($data)&&is_string($data['token']??null)?$data['token']:'';
        // Párovací token je již spotřebovaný; potvrzení patří jen původní session a jejímu dokončenému pokusu.
        if (($data['action']??'')==='potvrdit_prohlizec') {
            $saved=(array)($_SESSION['cb_registrace_cookie']??[]);
            $registrationSaved=(int)($saved['zarizeni']??0)>0;
            // Kontext se spotřebuje až úspěchem; opakovaný požadavek po síťové chybě musí být bezpečný.
            $savedPair=cb_pair_rozpracovany($token);
            if(!$savedPair || (bool)$savedPair['zmena_telefonu']!==(defined('CB_REGISTRACE_VYMENA')&&CB_REGISTRACE_VYMENA))throw new DomainException('Tento registrační krok není platný.');
            $uid=(int)$saved['user'];$device=(int)$saved['zarizeni'];
            // Opakování po ztracené odpovědi smí potvrdit jen již vrácenou podepsanou cookie stejné session.
            $cookieDevice=cb_duveryhodne_zarizeni_cookie_id(db(),$uid,$cookieReason,false,true);
            if($cookieDevice!==$device)throw new DomainException('Rozpoznání se nevrátilo z tohoto telefonu. Obnovte stránku a zkuste dokončení znovu.');
            if($savedPair['stav']!=='dokonceno')cb_zarizeni_udalost(db(),'is',$uid,1,$device,'cookie_potvrzena','registrace',$uid);
            $_SESSION['cb_registrace_prokazana']=['user'=>$uid,'zarizeni'=>$device,'do'=>time()+60];
            cb_pair_potvrd(db(),(int)$saved['user'],(int)$saved['zarizeni']);
            try {
                // Správci oznámíme až skutečně potvrzenou registraci; výpadek oznámení ji nezmění.
                require_once __DIR__.'/../notifikace/notifikace_2fa.php';
                $person=cb_osoby_nacist(db(),[(int)$saved['user']])[(int)$saved['user']]??[];
                cb_push_send_first_entry_admin(cb_osoba_jmeno($person),1);
            } catch(Throwable $notifyError) { error_log('Registrace zařízení: oznámení správci se nepodařilo odeslat.'); }
            echo json_encode(['ok'=>true,'cookie'=>true,'cil'=>cb_root_url('')],JSON_UNESCAPED_UNICODE);exit;
        }
        $pair=cb_find_pair_token($token)??cb_pair_rozpracovany($token);
        if (!$pair || (bool)$pair['zmena_telefonu']!==(defined('CB_REGISTRACE_VYMENA')&&CB_REGISTRACE_VYMENA)) throw new DomainException('Registrační odkaz vypršel nebo neodpovídá tomuto kroku.');
        if (($data['action']??'')==='stav') {
            cb_parovani_hlasit(db(),$token,is_string($data['duvod']??null)?$data['duvod']:'');echo '{"ok":true}';exit;
        }
        if (($data['action']??'')==='priprava_odberu') {
            $endpoint=is_string($data['endpoint']??null)?$data['endpoint']:'';
            if(strlen($endpoint)>2048) throw new DomainException('Neplatný odběr.');
            $renew=cb_pair_odber_priprav(db(),(int)$pair['id_user'],$endpoint);
            echo json_encode(['ok'=>true,'obnovit'=>$renew]);exit;
        }
        $subscription=$data['subscription']??null;
        if (!is_array($subscription)) throw new DomainException('Chybí odběr oznámení.');
        $name=in_array($data['nazev']??'',['iPhone','Android','Prohlížeč'],true)?$data['nazev']:'Prohlížeč';
        $device=cb_pair_complete(db(),$token,$subscription,$name);
        $registrationSaved=true;
        if (!cb_duveryhodne_zarizeni_uloz_cookie(db(),(int)$pair['id_user'],$device,'registrace')) {
            http_response_code(409);
            echo json_encode(['ok'=>false,'registrace_ulozena'=>true,'err'=>'Rozpoznání nového telefonu se nepodařilo uložit. Původní registrace zůstává platná. Obnovte stránku a zkuste dokončení znovu.'],JSON_UNESCAPED_UNICODE);exit;
        }
        // Doklad uložený v cb_pair_complete se zachová i pro opakované dokončení.
        echo json_encode(['ok'=>true,'potvrdit_prohlizec'=>true],JSON_UNESCAPED_UNICODE);exit;
    } catch(DomainException $error){http_response_code(409);echo json_encode(['ok'=>false,'err'=>$error->getMessage()],JSON_UNESCAPED_UNICODE);exit;}
    catch(Throwable $error){
        error_log('Dokončení registrace telefonu: '.get_class($error).' v '.basename($error->getFile()).':'.$error->getLine());
        http_response_code(503);
        echo json_encode(['ok'=>false,'registrace_ulozena'=>$registrationSaved,
            'err'=>$registrationSaved?'Novou registraci se nepodařilo dokončit. Původní registrace zůstává platná. Obnovte stránku a zkuste dokončení znovu.':'Omlouváme se, registraci se nepodařilo bezpečně dokončit. Kontaktujte správce IS.'],JSON_UNESCAPED_UNICODE);exit;
    }
}
$pair=cb_find_pair_token($token)??cb_pair_rozpracovany($token);
$tokenOk=is_array($pair) && (bool)$pair['zmena_telefonu']===(defined('CB_REGISTRACE_VYMENA')&&CB_REGISTRACE_VYMENA);
// Na cizím registrovaném telefonu nenabízíme souhlas ani dokončení nové registrace.
$foreignMessage=$tokenOk?cb_telefon_cizi_zprava(db(),(int)$pair['id_user'],true):cb_pair_cizi_zprava($token);
// Nainstalovaná ikona může obsahovat již spotřebovaný startovací odkaz; ověřený prohlížeč pak otevře běžný IS.
if (!$tokenOk && $foreignMessage==='' && cb_duveryhodne_zarizeni_vlastnik(db())>0) {header('Location: '.cb_root_url(''),true,303);exit;}
// Relativní cesta zachová origin stránky pro POST i manifest, také u dříve otevřeného odkazu s www.
$self=cb_root_url('common/mobil/'.(defined('CB_REGISTRACE_VYMENA')&&CB_REGISTRACE_VYMENA?'mobil_vymena.php':'mobil_registrace.php'));
if (isset($_GET['manifest']) && $tokenOk && $foreignMessage==='') {
    header('Content-Type: application/manifest+json; charset=utf-8');
    // Stabilní ID aplikace zabrání duplicitním instalacím, start_url zachová tento krátkodobý krok přes přidání na plochu.
    echo json_encode(['id'=>cb_root_url(''),'name'=>'IS Comeback','short_name'=>'Comeback','start_url'=>$self.'?t='.rawurlencode($token),
        'scope'=>cb_root_url(''),'display'=>'standalone','theme_color'=>'#e30613','background_color'=>'#ffffff',
        'icons'=>[['src'=>cb_public_url('img/logo_comeback.png'),'sizes'=>'any','type'=>'image/png']]],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
}
$pairPerson=$tokenOk?(cb_osoby_nacist(db(),[(int)$pair['id_user']])[(int)$pair['id_user']]??[]):[];
$pairName=cb_osoba_jmeno($pairPerson);
$vapidPublic=defined('CB_VAPID_PUBLIC')?(string)CB_VAPID_PUBLIC:'';
?>
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="apple-mobile-web-app-capable" content="yes"><title><?= !empty($pair['pridani_profilu'])?'Přidání prohlížeče do IS':'Registrace telefonu do IS' ?></title>
<link rel="stylesheet" href="<?= h(cb_public_url('style/modal_alert.css?v='.filemtime(__DIR__.'/../style/modal_alert.css'))) ?>">
<?php if($tokenOk && $foreignMessage===''): ?><link rel="manifest" crossorigin="use-credentials" href="<?= h($self.'?t='.rawurlencode($token).'&manifest=1') ?>"><?php endif; ?>
<style>.modal-device-register{width:min(440px,100%)}.pair-guide{font-size:14px;text-align:left}.pair-guide li{margin:8px 0}.pair-guide summary{cursor:pointer;font-weight:700}.pair-status{overflow-wrap:anywhere}.pair-actions{display:grid;gap:10px}</style></head>
<body class="modal-page"><div class="modal modal-device-register" role="dialog" aria-modal="true" aria-label="Registrace telefonu"><div class="modal-head"><div class="modal-logo"><img src="<?= h(cb_public_url('img/logo_comeback.png')) ?>" alt="Comeback"></div><p class="modal-title"><?= !empty($pair['pridani_profilu'])?'Přidání prohlížeče':'Registrace telefonu' ?></p></div>
<?php if($foreignMessage!==''): ?><p role="alert"><?= h($foreignMessage) ?></p><a class="modal-btn" href="<?= h(cb_root_url('')) ?>">Zpět k přihlášení</a>
<?php elseif(!$tokenOk): ?><p>Odkaz pro registraci vypršel nebo již neplatí. Vraťte se do přihlášení a vyžádejte si nový ověřovací e-mail.</p><a class="modal-btn" href="<?= h(cb_root_url('')) ?>">Otevřít přihlášení</a>
<?php elseif($vapidPublic===''): ?><p>Registraci nyní nelze připravit. Kontaktujte správce IS.</p>
<?php else: ?>
<p><strong><?= h($pairName) ?></strong></p>
<?php if(!empty($pair['pridani_profilu'])): ?><p>Ověřujete právě tento prohlížeč. Dosavadní profily zůstanou platné.</p><?php elseif(!empty($pair['zmena_telefonu'])): ?><p>Po dokončení se zneplatní všechny předchozí registrace a jejich cookies.</p><?php endif; ?>
<p id="pairHint">Pro vstup do IS je nutné povolit notifikace pro comebacks.cz</p>
<div class="pair-guide"><details id="guideIphone"><summary>Postup pro iPhone / iPad</summary><p>Pokud ještě nepoužíváte ikonu Comeback, přidejte aplikaci na plochu pomocí nabídky prohlížeče a otevřete ji z ikony. Oznámení musí být povolena také v nastavení telefonu.</p></details>
<details id="guideAndroid"><summary>Postup pro Android</summary><p>Povolte oznámení pro comebacks.cz v prohlížeči i v nastavení telefonu. Používejte stejný prohlížeč.</p></details></div>
<div class="pair-actions"><button type="button" class="modal-btn primary" id="btnPerm">Povolit oznámení</button><button type="button" class="modal-btn" id="btnRetry" hidden>Zkusit dokončení znovu</button></div>
<p class="pair-status" id="out" role="status">Připravuji registraci…</p>
<p id="countdownTxt">Odkaz platí do <strong><?= h(cb_odkaz_plati_do((string)$pair['expirace'])) ?></strong>.</p>
<div id="done" hidden><p><?= !empty($pair['zmena_telefonu'])?'Nový telefon je registrovaný. Všechny předchozí registrace byly ukončeny.':(!empty($pair['pridani_profilu'])?'Tento prohlížeč je ověřený. Ostatní profily zůstávají platné.':'Telefon je zaregistrovaný.') ?></p><a class="modal-btn primary" href="<?= h(cb_root_url('')) ?>">Otevřít IS Comeback</a></div>
<script>
(function(){
 'use strict';
 /* Průvodce předává pouze bezpečné kódy stavů; nikdy neodesílá chybové výpisy s tokeny nebo klíči. */
 var token=<?= json_encode($token) ?>,vapid=<?= json_encode($vapidPublic) ?>,endpoint=<?= json_encode($self.'?t='.rawurlencode($token),JSON_UNESCAPED_SLASHES) ?>;
 var iphone=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
 var standalone=!!navigator.standalone||window.matchMedia('(display-mode: standalone)').matches;
 var android=/Android/.test(navigator.userAgent),reg=null,finished=false,stage='worker_chyba';
 var perm=document.getElementById('btnPerm'),retry=document.getElementById('btnRetry'),out=document.getElementById('out'),busy=false;
 var saved=<?= $pair['stav']==='ulozeno' || $pair['stav']==='dokonceno'?'true':'false' ?>;
 var deadline=Date.now()+<?= max(0,(int)$pair['zbyva_sec'])*1000 ?>;
 document.getElementById(iphone?'guideIphone':'guideAndroid').hidden=false;
 /* Všechny kroky míří na stejný origin; odpověď bez potvrzení se nikdy nevydává za dokončenou registraci. */
 function send(data){data.token=token;return fetch(endpoint,{method:'POST',mode:'same-origin',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),cache:'no-store'}).then(function(r){return r.json().then(function(j){if(!r.ok||!j.ok){var e=Error(j.err||'Registraci nelze dokončit.');throw e;}return j;});});}
 /* Stav se zaznamená bezpečným kódem bez technických výpisů. */
 function status(message,code){out.textContent=message;if(code)send({action:'stav',duvod:code}).catch(function(){});}
 /* Opakování je dostupné jen po chybě, nezakládá další registraci ani nevyžaduje další souhlas. */
 function failed(error){busy=false;retry.hidden=false;status((error.name==='Error'&&error.message)||'Dokončení se nepodařilo ověřit. Zkontrolujte připojení a zkuste to znovu.');}
 /* Teprve potvrzený serverový výsledek zobrazí úspěch a odstraní token z adresy. */
 function confirmed(result){finished=true;busy=false;perm.hidden=true;retry.hidden=true;document.getElementById('done').hidden=false;status('Registrace telefonu je dokončená.');history.replaceState(null,'',result.cil);}
 /* Samostatný požadavek musí vrátit skutečnou novou cookie. */
 function confirm(){return send({action:'potvrdit_prohlizec'}).then(confirmed);}
 /* Po povolení oznámení následuje automatické uložení, pak samostatný HTTP požadavek s novou cookie. */
 function complete(){
  if(busy||finished||!reg||Notification.permission!=='granted')return;
  if(Date.now()>=deadline){status('Platnost odkazu vypršela. Vyžádejte si nový registrační email.');return;}
  busy=true;retry.hidden=true;perm.hidden=true;
  if(saved){confirm().catch(function(){saved=false;busy=false;complete();});return;}
  reg.pushManager.getSubscription().then(function(old){return send({action:'priprava_odberu',endpoint:old?old.endpoint:''}).then(function(){
   if(old)return old;
   var b=vapid.replace(/-/g,'+').replace(/_/g,'/'),raw=atob(b+'='.repeat((4-b.length%4)%4));
   return reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:Uint8Array.from(raw,function(c){return c.charCodeAt(0);})});
  });}).then(function(sub){status('Ukládám registraci telefonu…','odber_pripraven');return send({subscription:sub.toJSON(),nazev:iphone?'iPhone':android?'Android':'Prohlížeč'});})
  .then(function(){saved=true;status('Ověřuji rozpoznání telefonu…');return confirm();}).catch(failed);
 }
 if(iphone&&!standalone){perm.disabled=true;document.getElementById('guideIphone').open=true;status('Přidejte Comeback na plochu pomocí nabídky prohlížeče a otevřete jej z ikony.','iphone_plocha');return;}
 if(!('Notification'in window)||!('serviceWorker'in navigator)||!('PushManager'in window)){perm.disabled=true;status('Toto prostředí nepodporuje potřebná oznámení.','nepodporovano');return;}
 navigator.serviceWorker.register(<?= json_encode(cb_root_url('sw.js'),JSON_UNESCAPED_SLASHES) ?>).then(function(){return navigator.serviceWorker.ready;}).then(function(r){reg=r;if(Notification.permission==='granted')complete();else if(Notification.permission==='denied')status('Povolte oznámení pro comebacks.cz v nastavení prohlížeče a telefonu.','zakazano');}).catch(failed);
 perm.addEventListener('click',function(){Notification.requestPermission().then(function(value){if(value==='granted')complete();else status('Pro vstup do IS je nutné povolit notifikace pro comebacks.cz',value==='denied'?'zakazano':'nepovoleno');}).catch(failed);});
 retry.addEventListener('click',complete);

})();
</script>
<?php endif; ?></div></body></html>
