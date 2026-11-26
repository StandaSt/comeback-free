<?php
declare(strict_types=1);
/* Řídí ověřené přidání profilů a výslovnou výměnu telefonu; platné přístupy zachová až do potvrzení nové cookie. */
require_once __DIR__ . '/login_email.php';
require_once __DIR__.'/telefon_vstup.php';
require_once __DIR__ . '/prihlaseni_zabezpeceni.php';
require_once __DIR__.'/zarizeni_historie.php';

/** Chybějící migrace nikdy nesmí otevřít původní párování založené pouze na hesle. */
function cb_parovani_schema(mysqli $db): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $r = $db->query("SHOW COLUMNS FROM push_parovani WHERE Field IN ('poradi','stav','duvod','otevreno','identita_hash','id_zarizeni','zmena_telefonu','nahrazuje_id','prohlizec_overen')");
        $ready = $r->num_rows === 9 && cb_prihlaseni_zamky($db); $r->free();
    } catch (Throwable $error) { $ready = false; }
    return $ready;
}

/** Oprávnění vydává výhradně spotřebovaný e-mailový odkaz a zaniká při změně identity nebo po skutečném termínu e-mailu. */
function cb_parovani_overeno(array $user): bool
{
    $grant = (array)($_SESSION['cb_parovani_overeno'] ?? []);
    return (int)($grant['user'] ?? 0) === (int)$user['id_user'] && (int)($grant['do'] ?? 0) > time()
        && hash_equals(cb_login_email_identita($user), (string)($grant['identita'] ?? ''));
}

/** Vrací jen známé významy; neznámý historický důvod se nesmí domýšlet. */
function cb_parovani_duvod(string $code): string
{
    return [
        'vytvoreno'=>'Registrační odkaz nebyl dokončen; další důvod zatím není znám.',
        'otevreno'=>'Registrační odkaz byl otevřen, zařízení zatím není zaregistrované.',
        'ulozeno'=>'Nový telefon je uložený, čeká na ověření rozpoznání. Původní registrace zůstává platná.',
        'nepovoleno'=>'Oznámení zatím nebyla povolena.',
        'zakazano'=>'Oznámení jsou pro tento web zakázána v prohlížeči.',
        'povoleno'=>'Oznámení byla povolena, dokončení registrace ale zatím neproběhlo.',
        'odber_pripraven'=>'Odběr byl vytvořen v telefonu, dokončení registrace zatím není potvrzené.',
        'nepodporovano'=>'Otevřené prostředí nepodporuje potřebné webové notifikace.',
        'iphone_plocha'=>'Na iPhonu je potřeba přidat aplikaci na plochu a otevřít ji z ikony.',
        'worker_chyba'=>'Nepodařilo se připravit registraci aplikace v prohlížeči.',
        'odber_chyba'=>'Nepodařilo se vytvořit odběr oznámení v prohlížeči.',
        'ulozeni_chyba'=>'Odběr se nepodařilo bezpečně uložit. Opakujte registraci.',
        'vyprselo'=>'Vypršela platnost registračního odkazu.',
        'zruseno'=>'Uživatel párování zrušil.',
        'nahrazeno'=>'Uživatel zahájil nový pokus.',
        'dokonceno'=>'Registrace zařízení byla dokončena.',
    ][$code] ?? 'Důvod předchozího nedokončení nebyl zaznamenán.';
}

/** Načte jen konkrétní pokus téže identity; veřejný klient nikdy nevybírá cizí ID uživatele. */
function cb_parovani_nacti(mysqli $db, int $id, int $user): ?array
{
    if (!cb_parovani_schema($db) || $id <= 0 || $user <= 0) return null;
    $stmt = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND,NOW(),expirace) zbyva_sec FROM push_parovani WHERE id=? AND id_user=? LIMIT 1');
    $stmt->bind_param('ii',$id,$user); $stmt->execute(); $r=$stmt->get_result()->fetch_assoc(); $stmt->close();
    return $r ?: null;
}

/** Refresh používá tentýž pokus; nový pokus vznikne jen jednou po ověření e-mailu nebo výslovném opakování. */
function cb_parovani_priprav(mysqli $db, array $user, bool $novy = false): array
{
    if (!cb_parovani_schema($db) || !cb_telefon_schema($db) || !cb_telefon_profily_schema($db)) throw new RuntimeException('Registrace zařízení čeká na přípravu zabezpečení správcem IS.');
    if (!cb_parovani_overeno($user)) throw new RuntimeException('Nejprve potvrďte registraci odkazem z přihlašovacího e-mailu.');
    $uid=(int)$user['id_user'];
    if(cb_telefon_cizi_vlastnik($db,$uid))throw new DomainException('Tento telefon je registrovaný jinému uživateli.');
    // Ani návrat k rozpracovanému kroku nesmí použít oprávnění jiného účelu nebo již vyměněného telefonu.
    $grant=(array)$_SESSION['cb_parovani_overeno'];
    $grantChange=!empty($grant['zmena_telefonu']);$grantProfile=!empty($grant['pridani_profilu']);
    $grantPhone=($grantChange || $grantProfile)?(int)($grant['nahrazuje_id']??0):0;
    if(($grantChange && $grantProfile) || cb_duveryhodne_zarizeni_aktivni_id($db,$uid)!==$grantPhone)
        throw new DomainException('Registrovaný telefon se od žádosti změnil. Vyžádejte si nový email.');
    $pending=(array)($_SESSION['cb_parovani_pokus']??[]);
    if (!$novy && (int)($pending['user']??0)===$uid) {
        $r=cb_parovani_nacti($db,(int)($pending['id']??0),$uid);
        if ($r && (bool)$r['zmena_telefonu']===$grantChange && (bool)($r['pridani_profilu']??false)===$grantProfile
            && (int)($r['nahrazuje_id']??0)===$grantPhone && $r['stav']!=='nahrazeno' && $r['stav']!=='zruseno' && (int)$r['zbyva_sec']>0) return $r+['token'=>(string)$pending['token']];
    }
    $db->begin_transaction();
    try {
        // Zámek účtu určuje stejné pořadí jako dokončení párování a serializuje čítač i více záložek.
        $stmt=$db->prepare('SELECT id_user FROM user WHERE id_user=? FOR UPDATE');
        $stmt->bind_param('i',$uid); $stmt->execute(); $stmt->get_result()->fetch_assoc(); $stmt->close();
        $stmt=$db->prepare("UPDATE push_parovani SET aktivni=0,stav='nahrazeno',duvod=CASE WHEN duvod IS NULL OR duvod IN ('vytvoreno','otevreno') THEN 'nahrazeno' ELSE duvod END WHERE id_user=? AND aktivni=1 AND pouzito_kdy IS NULL");
        $stmt->bind_param('i',$uid);$stmt->execute();$stmt->close();
        $stmt=$db->prepare('SELECT COALESCE(MAX(poradi),0)+1 poradi FROM push_parovani WHERE id_user=?');
        $stmt->bind_param('i',$uid);$stmt->execute();$number=(int)$stmt->get_result()->fetch_assoc()['poradi'];$stmt->close();
        $token=bin2hex(random_bytes(32));$identity=cb_login_email_identita($user);
        // Souhlas s výměnou pochází jen ze spotřebovaného e-mailu vyžádaného tlačítkem Změna telefonu.
        $change = !empty($_SESSION['cb_parovani_overeno']['zmena_telefonu']) ? 1 : 0;
        $profile=!empty($_SESSION['cb_parovani_overeno']['pridani_profilu']) ? 1 : 0;
        if($change && $profile)throw new DomainException('Neplatný účel registrace.');
        $replace=($change || $profile)?(int)($_SESSION['cb_parovani_overeno']['nahrazuje_id']??0):0;
        $current=cb_duveryhodne_zarizeni_aktivni_id($db,$uid);
        if($current!==$replace || (($change || $profile) && $replace<=0))throw new DomainException('Registrovaný telefon se od žádosti změnil. Vyžádejte si nový email.');
        $deadline=(string)($_SESSION['cb_parovani_overeno']['platnost_do']??'');
        if($deadline==='')throw new DomainException('Vyžádejte si nový registrační email.');
        $proof=bin2hex(random_bytes(32));$proofHash=hash('sha256',$proof);
        $stmt=$db->prepare("INSERT INTO push_parovani (id_user,token_hash,aktivni,vytvoreno,expirace,poradi,stav,duvod,identita_hash,zmena_telefonu,nahrazuje_id,prohlizec_hash,pridani_profilu) VALUES (?,UNHEX(SHA2(?,256)),1,NOW(),?,?,'vytvoreno','vytvoreno',?,?,?,?,?)");
        $stmt->bind_param('issisiisi',$uid,$token,$deadline,$number,$identity,$change,$replace,$proofHash,$profile);$stmt->execute();$id=(int)$db->insert_id;$stmt->close();
        cb_zarizeni_udalost($db,'is',$uid,1,null,$change?'vymena_telefonu_zahajena':($profile?'pridani_profilu_zahajeno':'parovani_zahajeno'),'Ověřeno registračním e-mailem.',$uid,$id);
        $db->commit();
        $_SESSION['cb_parovani_pokus']=['id'=>$id,'token'=>$token,'user'=>$uid];
        $_SESSION['cb_registrace_cil']=['user'=>$uid,'pokus'=>hash('sha256',$token),'doklad'=>$proof];
        return cb_parovani_nacti($db,$id,$uid)+['token'=>$token];
    } catch(Throwable $error){$db->rollback();throw $error;}
}

/** Pro uživatele popíše poslední předchozí nedokončený pokus; historické vytvoření QR není nový čítač. */
function cb_parovani_predchozi(mysqli $db, int $user, int $id): string
{
    $stmt=$db->prepare('SELECT duvod,expirace<NOW() prosly FROM push_parovani WHERE id_user=? AND id<? AND pouzito_kdy IS NULL ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ii',$user,$id);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$r) return '';
    $code=(string)($r['duvod']??'');
    if (in_array($code,['vytvoreno','otevreno'],true) && !empty($r['prosly'])) $code='vyprselo';
    return cb_parovani_duvod($code);
}

/** Mobil hlásí pouze konečný seznam kódů; libovolný text, endpoint ani klíče se do důvodu neukládají. */
function cb_parovani_hlasit(mysqli $db, string $token, string $reason): bool
{
    if (!in_array($reason,['otevreno','nepovoleno','zakazano','povoleno','odber_pripraven','nepodporovano','iphone_plocha','worker_chyba','odber_chyba','ulozeni_chyba'],true)) return false;
    $stmt=$db->prepare("UPDATE push_parovani SET duvod=?,otevreno=COALESCE(otevreno,NOW()),stav='otevreno' WHERE token_hash=UNHEX(SHA2(?,256)) AND poradi IS NOT NULL AND aktivni=1 AND expirace>NOW() AND pouzito_kdy IS NULL");
    $stmt->bind_param('ss',$reason,$token);$stmt->execute();$ok=$stmt->affected_rows>0;$stmt->close();
    if($ok){
        $stmt=cb_zarizeni_sql($db,'SELECT id,id_user FROM push_parovani WHERE token_hash=UNHEX(SHA2(?,256)) LIMIT 1',[$token]);
        $pair=$stmt->get_result()->fetch_assoc();$stmt->close();
        if($pair)cb_zarizeni_udalost($db,'is',(int)$pair['id_user'],1,null,'parovani_stav',$reason,null,(int)$pair['id']);
    }
    return $ok;
}

/** Dokončení vyžaduje konkrétní spotřebovaný pokus této session a zařízení, které právě tento pokus vytvořil. */
function cb_parovani_dokoncene(mysqli $db, array $user): bool
{
    if (!cb_parovani_overeno($user)) return false;
    $pending=(array)($_SESSION['cb_parovani_pokus']??[]);
    $r=cb_parovani_nacti($db,(int)($pending['id']??0),(int)$user['id_user']);
    if (!$r || $r['stav']!=='dokonceno' || empty($r['pouzito_kdy']) || !hash_equals((string)$r['identita_hash'],cb_login_email_identita($user))) return false;
    $device=(int)$r['id_zarizeni'];$uid=(int)$user['id_user'];
    $stmt=$db->prepare("SELECT id FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 AND overeni_stav='potvrzena'");
    $stmt->bind_param('ii',$device,$uid);$stmt->execute();$ok=$stmt->get_result()->fetch_assoc();$stmt->close();return (bool)$ok;
}

/** QR dovolí pouze vyžádat nezávislý e-mail, nikdy nevydá přihlášení, oprávnění párování ani neodpojí zařízení. */
function cb_parovani_email_z_vyzvy(mysqli $db, array $row, bool $zmenaTelefonu = false): string
{
    $token=(string)($row['token']??'');$uid=(int)($row['id_user']??0);
    if ($uid<=0 || !cb_login_email_format($token)) throw new RuntimeException('Nejprve znovu zadejte přihlašovací e-mail a heslo.');
    // Krátká 2FA může mezitím vypršet; obnova z téhož QR je dostupná nejvýše 15 minut od jejího vytvoření.
    $stmt=$db->prepare("SELECT id_user FROM push_login_2fa WHERE token=? AND id_user=? AND vytvoreno>=NOW()-INTERVAL 15 MINUTE AND stav IN ('ceka','exp') LIMIT 1");
    $stmt->bind_param('si',$token,$uid);$stmt->execute();$valid=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$valid) throw new RuntimeException('Tento odkaz už nelze použít. Zahajte novou registraci e-mailem a heslem.');
    require_once __DIR__.'/prvni_vstup.php';
    $user=cb_prvni_vstup_user($db,$uid);
    if (!$user || (int)$user['aktivni']!==1) throw new RuntimeException('Účet nemá povolený přístup do IS. Kontaktujte správce.');
    // Toto volá výslovné tlačítko pro změnu na schvalovací stránce telefonu.
    if(cb_telefon_cizi_vlastnik($db,$uid))throw new DomainException('Tento telefon patří jinému uživateli.');
    return cb_login_email_odeslat($db,$user,'provoz',$zmenaTelefonu ? 'zmena_telefonu' : 'parovani',(int)($row['id']??0));
}

/** Formuláře pro nový odkaz a opakování vycházejí z ověřeného serverového účtu, nikoli z klientského e-mailu. */
function cb_parovani_http(): void
{
    $action=(string)($_POST['cb_action']??'');
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !in_array($action,['registrace_email','registrace_opakovat','zmena_telefonu_email','prihlaseni_email'],true)) return;
    // Staré otevřené formuláře nesmějí používat univerzální zápisovou cestu. Nové obrazovky mají vlastní vstupy.
    $_SESSION['cb_flash']='Použijte tlačítko na obnovené přihlašovací stránce.';
    header('Location: '.cb_login_url(),true,303);exit;
}
