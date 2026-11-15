<?php
declare(strict_types=1);
/* Ukládá a po návratu cookie potvrzuje novou registraci; starý telefon nahradí jen ověřená výměna, transport registraci nemění. */
require_once __DIR__.'/../lib/session_boot.php';
require_once __DIR__.'/../lib/app.php';
require_once __DIR__.'/../lib/system.php';
require_once __DIR__.'/../config/secrets.php';
require_once __DIR__.'/../lib/prvni_vstup.php';
require_once __DIR__.'/../lib/parovani_zarizeni.php';
require_once __DIR__.'/../lib/duveryhodne_zarizeni.php';
require_once __DIR__.'/../lib/zarizeni_historie.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('X-Frame-Options: DENY');

/** Staré odkazy bez nového ověření identity ani dokončený nebo prošlý pokus už registraci neotevřou. */
function cb_find_pair_token(string $token): ?array
{
    if (preg_match('/\A[a-f0-9]{64}\z/D',$token)!==1 || !cb_parovani_schema(db())) return null;
    $stmt=db()->prepare('SELECT *,TIMESTAMPDIFF(SECOND,NOW(),expirace) zbyva_sec FROM push_parovani WHERE token_hash=UNHEX(SHA2(?,256)) AND aktivni=1 AND poradi IS NOT NULL AND pouzito_kdy IS NULL AND expirace>NOW() LIMIT 1');
    $stmt->bind_param('s',$token);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$r) return null;
    $user=cb_prvni_vstup_user(db(),(int)$r['id_user']);
    return $user && (int)$user['aktivni']===1 && hash_equals(cb_login_email_identita($user),(string)$r['identita_hash']) ? $r : null;
}

/** Odběr musí být platný Web Push se známým poskytovatelem; do odpovědí ani diagnostiky jeho tajemství nepatří. */
function cb_pair_subscription(array $sub): array
{
    $endpoint=(string)($sub['endpoint']??'');$url=parse_url($endpoint);$host=strtolower((string)($url['host']??''));
    if (($url['scheme']??'')!=='https' || isset($url['user']) || isset($url['pass']) || isset($url['port'])
        || !preg_match('~^(?:fcm\.googleapis\.com|web\.push\.apple\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com|[a-z0-9-]+\.notify\.windows\.com)$~D',$host) || strlen($endpoint)>2048) {
        throw new DomainException('Prohlížeč neposkytl podporovaný odběr oznámení. Použijte Safari na iPhonu nebo Chrome na Androidu.');
    }
    $keys=(array)($sub['keys']??[]);$public=(string)($keys['p256dh']??'');$auth=(string)($keys['auth']??'');
    $decode=static fn(string $s)=>base64_decode(strtr($s,'-_','+/'),true);
    if (!is_string($decode($public)) || strlen($decode($public))!==65 || !is_string($decode($auth)) || strlen($decode($auth))!==16) throw new DomainException('Prohlížeč neposkytl platný odběr oznámení.');
    return [$endpoint,$public,$auth];
}

/** Před obnovou subscription zkontroluje vlastníka; funkční cizí odběr se nikdy neodhlašuje. */
function cb_pair_odber_priprav(mysqli $db, int $user, string $endpoint): bool
{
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
    $initial=cb_find_pair_token($token);
    if (!$initial) throw new DomainException('Registrační odkaz vypršel, byl již použit nebo již neplatí.');
    [$endpoint,$public,$auth]=cb_pair_subscription($subscription);$uid=(int)$initial['id_user'];$pairId=(int)$initial['id'];
    $db->begin_transaction();
    try {
        $stmt=$db->prepare('SELECT id_user FROM user WHERE id_user=? FOR UPDATE');$stmt->bind_param('i',$uid);$stmt->execute();$stmt->get_result()->fetch_assoc();$stmt->close();
        $stmt=$db->prepare('SELECT *,expirace>NOW() platny FROM push_parovani WHERE id=? AND id_user=? FOR UPDATE');
        $stmt->bind_param('ii',$pairId,$uid);$stmt->execute();$pair=$stmt->get_result()->fetch_assoc();$stmt->close();
        $user=cb_prvni_vstup_user($db,$uid);
        if (!$pair || empty($pair['aktivni']) || empty($pair['platny']) || $pair['pouzito_kdy']!==null || !$user || (int)$user['aktivni']!==1
            || !hash_equals((string)$pair['identita_hash'],cb_login_email_identita($user))) throw new DomainException('Párování už není platné. Ověřte registraci novým e-mailem.');
        // Ani platný registrační odkaz nesmí automaticky zabrat odběr přihlášený na jiného vlastníka.
        cb_pair_odber_priprav($db,$uid,$endpoint);
        // První registrace nesmí odpojit existující telefon, ani když někdo otevře starý párovací e-mail.
        $existing = cb_duveryhodne_zarizeni_aktivni_id($db, $uid);
        if ($existing > 0 && empty($pair['zmena_telefonu'])) {
            throw new DomainException('Telefon již máte zaregistrovaný. Existující registrace zůstala zachovaná. Jiný telefon lze přidat pouze přes Změnu telefonu.');
        }
        if(!empty($pair['zmena_telefonu']) && $existing!==(int)($pair['nahrazuje_id']??0))
            throw new DomainException('Registrovaný telefon se od zahájení výměny změnil. Původní registrace zůstala zachovaná.');
        // Původní telefon zůstává platný až do návratu cookie nového prohlížeče.
        $stmt=$db->prepare("INSERT INTO push_zarizeni (id_user,endpoint,endpoint_hash,klic_public,klic_auth,nazev,aktivni,overeni_stav,vytvoreno,naposledy) VALUES (?,?,UNHEX(SHA2(?,256)),?,?,?,1,'pripravena',NOW(),NOW())");
        $stmt->bind_param('isssss',$uid,$endpoint,$endpoint,$public,$auth,$name);$stmt->execute();$device=(int)$db->insert_id;$stmt->close();
        $stmt=$db->prepare("UPDATE push_parovani SET aktivni=0,pouzito_kdy=NOW(),stav='ulozeno',duvod='ulozeno',id_zarizeni=? WHERE id=? AND id_user=? AND aktivni=1 AND pouzito_kdy IS NULL AND expirace>NOW()");
        $stmt->bind_param('iii',$device,$pairId,$uid);$stmt->execute();$changed=$stmt->affected_rows===1;$stmt->close();
        if (!$changed) throw new DomainException('Párování již bylo dokončeno nebo vypršelo.');
        cb_zarizeni_push_uloz($db,'is',$uid,1,$device,$subscription);
        cb_zarizeni_udalost($db,'is',$uid,1,$device,'registrace_ulozena','Čeká na skutečný návrat cookie.',$uid,$pairId,'','pripravena');
        $db->commit();return $device;
    } catch(Throwable $error){$db->rollback();throw $error;}
}

/** Výměna se dokončí až po důkazu uložení cookie; chyba auditu nebo souběh ponechá původní telefon. */
function cb_pair_potvrd(mysqli $db, int $user, int $device): void
{
    $proof=(array)($_SESSION['cb_registrace_prokazana']??[]);
    if((int)($proof['user']??0)!==$user || (int)($proof['zarizeni']??0)!==$device || (int)($proof['do']??0)<=time())
        throw new DomainException('Nejprve je nutné ověřit skutečný návrat cookie tohoto telefonu.');
    $db->begin_transaction();
    try {
        cb_zarizeni_sql($db,'SELECT id_user FROM user WHERE id_user=? FOR UPDATE',[$user])->close();
        $stmt=cb_zarizeni_sql($db,"SELECT * FROM push_parovani WHERE id_user=? AND id_zarizeni=? AND stav IN ('ulozeno','dokonceno') FOR UPDATE",[$user,$device]);
        $pair=$stmt->get_result()->fetch_assoc();$stmt->close();
        if (!$pair) throw new DomainException('Chybí ověřené párování telefonu.');
        $stmt=cb_zarizeni_sql($db,'SELECT overeni_stav FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 FOR UPDATE',[$device,$user]);
        $row=$stmt->get_result()->fetch_assoc();$stmt->close();
        if (!$row) throw new DomainException('Registrace není dostupná.');
        if ($row['overeni_stav']==='potvrzena') {$db->commit();unset($_SESSION['cb_registrace_prokazana']);return;}
        // Mezitím mohl uspět jiný pokus; staré ověření nesmí nahradit nově zaregistrovaný telefon.
        $current=cb_duveryhodne_zarizeni_aktivni_id($db,$user);
        $expected=!empty($pair['zmena_telefonu'])?(int)($pair['nahrazuje_id']??0):0;
        if($current!==$expected)throw new DomainException('Jiný pokus mezitím změnil registrovaný telefon. Jeho registrace zůstala zachovaná.');
        cb_zarizeni_sql($db,"UPDATE push_parovani SET prohlizec_overen=NOW(6),stav='dokonceno',duvod='dokonceno' WHERE id=? AND id_user=? AND id_zarizeni=?",[(int)$pair['id'],$user,$device])->close();
        cb_zarizeni_sql($db,"UPDATE push_zarizeni SET overeni_stav='potvrzena' WHERE id=? AND id_user=? AND aktivni=1",[$device,$user])->close();
        if (!empty($pair['zmena_telefonu']) && $expected>0) {
            cb_zarizeni_sql($db,'UPDATE push_zarizeni SET aktivni=0,zrusil_user=?,zruseni_parovani=?,nahrazeno_id=? WHERE id_user=? AND id=? AND aktivni=1 AND overeni_stav=\'potvrzena\'',[$user,(int)$pair['id'],$device,$user,$expected])->close();
        }
        cb_zarizeni_udalost($db,'is',$user,1,$device,'registrace_potvrzena',empty($pair['zmena_telefonu'])?'První registrace ověřena.':'Uživatel dokončil Mám nový telefon.',$user,(int)$pair['id'],'pripravena','potvrzena');
        $db->commit();
        unset($_SESSION['cb_registrace_prokazana']);
    } catch(Throwable $error) {$db->rollback();throw $error;}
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
            unset($_SESSION['cb_registrace_cookie']);
            if ($token==='' || !hash_equals((string)($saved['pokus']??''),hash('sha256',$token))
                || !cb_duveryhodne_zarizeni_potvrd_cookie(db(),(int)($saved['user']??0),(int)($saved['zarizeni']??0),'registrace')) {
                http_response_code(409);
                echo json_encode(['ok'=>false,'registrace_ulozena'=>true,'err'=>cb_duveryhodne_zarizeni_chyba_ulozeni()],JSON_UNESCAPED_UNICODE);exit;
            }
            cb_pair_potvrd(db(),(int)$saved['user'],(int)$saved['zarizeni']);
            try {
                // Správci oznámíme až skutečně potvrzenou registraci; výpadek oznámení ji nezmění.
                require_once __DIR__.'/../notifikace/notifikace_2fa.php';
                $person=cb_osoby_nacist(db(),[(int)$saved['user']])[(int)$saved['user']]??[];
                cb_push_send_first_entry_admin(cb_osoba_jmeno($person),1);
            } catch(Throwable $notifyError) { error_log('Registrace zařízení: oznámení správci se nepodařilo odeslat.'); }
            echo json_encode(['ok'=>true,'cookie'=>true,'cil'=>cb_root_url('')],JSON_UNESCAPED_UNICODE);exit;
        }
        $pair=cb_find_pair_token($token);
        if (!$pair) throw new DomainException('Registrační odkaz vypršel, byl již použit nebo již neplatí.');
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
            echo json_encode(['ok'=>false,'registrace_ulozena'=>true,'err'=>cb_duveryhodne_zarizeni_chyba_ulozeni()],JSON_UNESCAPED_UNICODE);exit;
        }
        $_SESSION['cb_registrace_cookie']=['user'=>(int)$pair['id_user'],'zarizeni'=>$device,'pokus'=>hash('sha256',$token)];
        echo json_encode(['ok'=>true,'potvrdit_prohlizec'=>true],JSON_UNESCAPED_UNICODE);exit;
    } catch(DomainException $error){http_response_code(409);echo json_encode(['ok'=>false,'err'=>$error->getMessage()],JSON_UNESCAPED_UNICODE);exit;}
    catch(Throwable $error){
        error_log('Dokončení registrace telefonu: '.get_class($error).' v '.basename($error->getFile()).':'.$error->getLine());
        http_response_code(503);
        echo json_encode(['ok'=>false,'registrace_ulozena'=>$registrationSaved,
            'err'=>$registrationSaved?cb_duveryhodne_zarizeni_chyba_ulozeni():'Omlouváme se, registraci se nepodařilo bezpečně dokončit. Kontaktujte správce IS.'],JSON_UNESCAPED_UNICODE);exit;
    }
}
$pair=cb_find_pair_token($token);$tokenOk=is_array($pair);
// Nainstalovaná ikona může obsahovat již spotřebovaný startovací odkaz; ověřený prohlížeč pak otevře běžný IS.
if (!$tokenOk && cb_duveryhodne_zarizeni_vlastnik(db())>0) {header('Location: '.cb_root_url(''),true,303);exit;}
// Relativní cesta zachová origin stránky pro POST i manifest, také u dříve otevřeného odkazu s www.
$self=cb_root_url('common/mobil/mobil_registrace.php');
if (isset($_GET['manifest']) && $tokenOk) {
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
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="apple-mobile-web-app-capable" content="yes"><title>Registrace telefonu do IS</title>
<link rel="stylesheet" href="<?= h(cb_public_url('style/modal_alert.css')) ?>">
<?php if($tokenOk): ?><link rel="manifest" href="<?= h($self.'?t='.rawurlencode($token).'&manifest=1') ?>"><?php endif; ?>
<style>.modal-device-register{width:min(440px,100%)}.pair-guide{font-size:14px;text-align:left}.pair-guide li{margin:8px 0}.pair-guide summary{cursor:pointer;font-weight:700}.pair-status{overflow-wrap:anywhere}.pair-actions{display:grid;gap:10px}</style></head>
<body class="modal-page"><div class="modal modal-device-register" role="dialog" aria-modal="true" aria-label="Registrace telefonu"><div class="modal-head"><div class="modal-logo"><img src="<?= h(cb_public_url('img/logo_comeback.png')) ?>" alt="Comeback"></div><p class="modal-title">Registrace telefonu</p></div>
<?php if(!$tokenOk): ?><p>Odkaz pro registraci vypršel nebo již neplatí. Vraťte se do přihlášení a vyžádejte si nový ověřovací e-mail.</p><a class="modal-btn" href="<?= h(cb_root_url('')) ?>">Otevřít přihlášení</a>
<?php elseif($vapidPublic===''): ?><p>Registraci nyní nelze připravit. Kontaktujte správce IS.</p>
<?php else: ?>
<p><strong><?= h($pairName) ?> — pokus č. <?= (int)$pair['poradi'] ?></strong></p>
<div class="pair-guide">
<details id="guideIphone"><summary>Podrobný postup pro iPhone / iPad</summary><ol><li>Otevřete tuto registrační stránku v Safari. Pokud jste uvnitř e-mailové nebo jiné aplikace, použijte její nabídku pro otevření v Safari.</li><li>V nabídce Safari zvolte Sdílet a Přidat na plochu. Pokud volbu nevidíte, rozbalte další akce. Potvrďte přidání aplikace Comeback.</li><li>Zavřete Safari a otevřete Comeback pomocí nově přidané ikony. Rozpracovaný registrační krok se otevře znovu; odkaz platí 15 minut.</li><li>V aplikaci klepněte na Povolit oznámení a potvrďte systémovou žádost. Potom klepněte na Dokončit registraci.</li><li>Jsou-li oznámení zakázaná, otevřete Nastavení telefonu → Oznámení → Comeback a povolte oznámení. Názvy nabídek se mohou lišit. Pokud Comeback v seznamu není, nejprve jej otevřete z ikony a vyžádejte povolení.</li><li>Vstupujte nadále přes tutéž ikonu. Safari, jiný prohlížeč a soukromé okno mohou mít jiné úložiště. Podpora vyžaduje iOS/iPadOS 16.4 nebo novější.</li></ol></details>
<details id="guideAndroid"><summary>Podrobný postup pro Android</summary><ol><li>Otevřete stránku v běžném Chrome na telefonu, mimo anonymní režim a mimo prohlížeč uvnitř e-mailové aplikace.</li><li>Klepněte na Povolit oznámení a potvrďte systémovou žádost.</li><li>Pokud jste oznámení dříve zakázali, klepněte na informace o webu u adresy → Oprávnění → Oznámení a nastavte Povolit. Případně v Chrome: Nastavení → Nastavení webu → Oznámení → tento web.</li><li>Pokud povolení webu nestačí, otevřete Nastavení telefonu → Aplikace → Chrome → Oznámení a povolte je i pro prohlížeč. Názvy nabídek se liší podle telefonu.</li><li>Vraťte se sem a klepněte na Dokončit registraci. Poté používejte stejný prohlížeč; vymazání jeho dat odstraní důkaz zařízení.</li><li>Volitelně přidejte Comeback na plochu přes nabídku Chrome → Přidat na plochu / Instalovat aplikaci.</li></ol></details>
</div>
<p id="pairHint">Povolte oznámení a dokončete registraci tohoto telefonu.</p><div class="pair-actions"><button type="button" class="modal-btn primary" id="btnPerm">Povolit oznámení</button><button type="button" class="modal-btn primary" id="btnPair" disabled>Dokončit registraci</button></div>
<p class="pair-status" id="out" role="status">Připravuji registraci…</p><p id="countdownTxt"></p><div id="done" hidden><p>Telefon je zaregistrovaný. Při dalším přihlášení z tohoto ověřeného prohlížeče není potřeba QR ani další potvrzování.</p><a class="modal-btn primary" href="<?= h(cb_root_url('')) ?>">Otevřít IS Comeback</a></div>
<script>
(function(){
 'use strict';
 /* Průvodce předává pouze bezpečné kódy stavů; nikdy neodesílá chybové výpisy s tokeny nebo klíči. */
 var token=<?= json_encode($token) ?>,vapid=<?= json_encode($vapidPublic) ?>,endpoint=<?= json_encode($self.'?t='.rawurlencode($token),JSON_UNESCAPED_SLASHES) ?>;
 var iphone=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
 var standalone=!!navigator.standalone||window.matchMedia('(display-mode: standalone)').matches;
 var android=/Android/.test(navigator.userAgent),reg=null,finished=false,stage='worker_chyba';
 var perm=document.getElementById('btnPerm'),pair=document.getElementById('btnPair'),out=document.getElementById('out');
 var deadline=Date.now()+<?= max(0,(int)$pair['zbyva_sec'])*1000 ?>;
 document.getElementById(iphone?'guideIphone':'guideAndroid').open=true;
 /* Registraci odesílá jen na origin otevřené stránky; přechod jinam nesmí přenést token ani odběr. */
 function send(data){data.token=token;return fetch(endpoint,{method:'POST',mode:'same-origin',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),cache:'no-store'}).then(function(r){return r.json().then(function(j){if(!r.ok||!j.ok){var error=Error(j.err||'Registraci nelze dokončit.');error.registraceUlozena=!!j.registrace_ulozena;throw error;}return j;});});}
 /* Uchová jen bezpečný kód důvodu; uživatelský text ani tajemství se do diagnostiky nepřenášejí. */
 function status(message,code){out.textContent=message;if(code)send({action:'stav',duvod:code}).catch(function(){});}
 /* Dokončení dovolí až připravenému prohlížeči s povolenými oznámeními. */
 function available(){var granted='Notification'in window&&Notification.permission==='granted';pair.disabled=!reg||!granted||finished||(iphone&&!standalone);perm.hidden=granted;if(granted)document.getElementById('pairHint').textContent='Oznámení jsou povolena. Dokončete registraci.';}
 /* Odpočet používá zbývající platnost ze serveru; po vypršení zakáže zápis. */
 function update(){if(finished)return;var s=Math.max(0,Math.ceil((deadline-Date.now())/1000));document.getElementById('countdownTxt').textContent='Zbývá '+Math.floor(s/60)+':'+String(s%60).padStart(2,'0');if(s===0){pair.disabled=true;perm.disabled=true;out.textContent='Platnost tohoto pokusu vypršela. Vraťte se k ověřenému párování a zahajte nový pokus.';}}
 update();setInterval(update,1000);
 if(iphone&&!standalone){perm.disabled=true;status('Nejprve přidejte Comeback na plochu podle postupu pro iPhone a otevřete jej z ikony.','iphone_plocha');return;}
 if(!('Notification'in window)||!('serviceWorker'in navigator)||!('PushManager'in window)){perm.disabled=true;status('Toto prostředí nepodporuje potřebná oznámení. Použijte postup pro svůj telefon.','nepodporovano');return;}
 if(Notification.permission==='denied')status('Oznámení jsou zakázaná. Povolte je v nastavení podle postupu výše.','zakazano');
 else if(Notification.permission!=='granted')status('Oznámení zatím nejsou povolená.','nepovoleno');
 navigator.serviceWorker.register(<?= json_encode(cb_root_url('sw.js'),JSON_UNESCAPED_SLASHES) ?>).then(function(r){return Promise.race([navigator.serviceWorker.ready.then(function(){return r;}),new Promise(function(_,reject){setTimeout(function(){reject(Error());},15000);})]);}).then(function(r){reg=r;available();if(Notification.permission==='granted')status('Oznámení jsou povolena. Klepněte na Dokončit registraci.','povoleno');}).catch(function(){status('Příprava aplikace selhala. Zkontrolujte připojení a obnovte stránku.','worker_chyba');});
 perm.addEventListener('click',function(){Notification.requestPermission().then(function(value){status(value==='granted'?'Oznámení jsou povolena. Dokončete registraci.':'Oznámení nebyla povolena. Použijte postup pro svůj telefon.',value==='granted'?'povoleno':(value==='denied'?'zakazano':'nepovoleno'));available();}).catch(function(){status('Povolení oznámení se nepodařilo vyžádat.','nepodporovano');});});
 /* Funkční subscription se nepřerušuje; obnoví se jen serverem potvrzený neaktivní odběr téhož účtu. */
 pair.addEventListener('click',function(){
  if(!reg||Notification.permission!=='granted'||Date.now()>=deadline)return;
  pair.disabled=true;stage='ulozeni_chyba';
  reg.pushManager.getSubscription().then(function(old){
   return send({action:'priprava_odberu',endpoint:old?old.endpoint:''}).then(function(preflight){
    if(old&&!preflight.obnovit)return old;
    stage='odber_chyba';
    return Promise.resolve().then(function(){
     var b=vapid.replace(/-/g,'+').replace(/_/g,'/');
     var raw=atob(b+'='.repeat((4-b.length%4)%4));
     return reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:Uint8Array.from(raw,function(c){return c.charCodeAt(0);})});
    });
   });
  }).then(function(sub){
   stage='ulozeni_chyba';status('Ukládám registraci telefonu…','odber_pripraven');
   return send({subscription:sub.toJSON(),nazev:iphone?'iPhone':android?'Android':'Prohlížeč'});
  }).then(function(result){
   // Úspěch se zobrazí až po dalším skutečném požadavku s cookie uloženou prohlížečem.
   finished=true;perm.hidden=true;pair.hidden=true;document.getElementById('countdownTxt').textContent='';
   status('Ověřuji uložené rozpoznání telefonu…');
   return send({action:'potvrdit_prohlizec'});
  }).then(function(result){
   finished=true;perm.hidden=true;pair.hidden=true;document.getElementById('countdownTxt').textContent='';
   document.getElementById('done').hidden=false;
   status('Telefon je zaregistrovaný a jeho rozpoznání je ověřené.');
   history.replaceState(null,'',result.cil);
  }).catch(function(error){
   if(finished||error.registraceUlozena){finished=true;perm.hidden=true;pair.hidden=true;document.getElementById('countdownTxt').textContent='';status(error.registraceUlozena?error.message:'Omlouváme se, dokončení rozpoznání telefonu se nepodařilo ověřit. Registraci prosím neopakujte a kontaktujte správce IS.');return;}
   status(stage==='ulozeni_chyba'?error.message:'Odběr oznámení se nepodařilo vytvořit. Zkontrolujte povolení a připojení.',stage);available();
  });
 });
})();
</script>
<?php endif; ?></div></body></html>
