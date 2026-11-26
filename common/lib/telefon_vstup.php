<?php
declare(strict_types=1);
/* Odděluje vstup, profily a výměnu telefonu; pro QR odmítnutí a registraci pojmenuje prokázaného cizího vlastníka. */
require_once __DIR__.'/login_email.php';
require_once __DIR__.'/duveryhodne_zarizeni.php';

/** Jednotný skutečný konec platnosti v českém čase, přes půlnoc také s datem. */
function cb_odkaz_plati_do(string $deadline): string
{
    $zone=new DateTimeZone('Europe/Prague');
    $date=new DateTimeImmutable($deadline,$zone);
    return $date->format($date->format('Y-m-d')===(new DateTimeImmutable('now',$zone))->format('Y-m-d')?'H:i':'j. n. Y H:i');
}

/** Typ zařízení slouží pouze k nabídce; nikdy nenahrazuje důkaz vlastníka cookie nebo odběru. */
function cb_telefon_je_mobil(): bool
{
    return preg_match('/Android|iPhone|iPad|iPod/i',(string)($_SERVER['HTTP_USER_AGENT']??''))===1
        || ($_SERVER['HTTP_SEC_CH_UA_MOBILE']??'')==='?1';
}

/** Prokázaný cizí vlastník zakazuje registraci i tehdy, když klient neposlal svou cookie. */
function cb_telefon_cizi_vlastnik(mysqli $db, int $user, string $endpoint='', ?int &$ownerId=null): bool
{
    $ownerId=0;
    $owner=cb_duveryhodne_zarizeni_vlastnik($db);
    // Prošlý podepsaný doklad stále prokazuje vlastníka platné registrace a nesmí dovolit převzetí.
    if($owner===0){
        $parts=explode('.',(string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]??''));
        if(count($parts)===4 && in_array($parts[0],['v2','v3'],true) && ctype_digit($parts[1])){
            $id=(int)$parts[1];$stmt=$db->prepare('SELECT id_user FROM push_zarizeni WHERE id=? AND aktivni=1 LIMIT 1');
            $stmt->bind_param('i',$id);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
            $candidate=(int)($row['id_user']??0);
            if($candidate>0 && cb_duveryhodne_zarizeni_cookie_id($db,$candidate,$reason,true)===$id)$owner=$candidate;
        }
    }
    if($owner>0 && $owner!==$user){$ownerId=$owner;return true;}
    if($endpoint==='')return false;
    if(strlen($endpoint)>2048)throw new DomainException('Neplatný odběr oznámení.');
    $stmt=$db->prepare("SELECT z.id_user FROM push_zarizeni z WHERE z.endpoint_hash=UNHEX(SHA2(?,256)) AND z.aktivni=1 AND z.overeni_stav='potvrzena' UNION SELECT z.id_user FROM zarizeni_push_odber o JOIN push_zarizeni z ON z.id=o.id_zarizeni AND z.id_user=o.id_user WHERE o.aplikace='is' AND o.stav='aktivni' AND o.endpoint_hash=UNHEX(SHA2(?,256)) AND z.aktivni=1 AND z.overeni_stav='potvrzena'");
    $stmt->bind_param('ss',$endpoint,$endpoint);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    foreach($rows as $row)if((int)$row['id_user']!==$user){$ownerId=(int)$row['id_user'];return true;}
    return false;
}

/** Pouze sestaví odmítnutí QR/registrace; běžné přihlášení ani metody ověřování nemění. */
function cb_telefon_cizi_zprava(mysqli $db, int $user, bool $registrace=false, string $endpoint=''): string
{
    if(!cb_telefon_cizi_vlastnik($db,$user,$endpoint,$owner))return '';
    require_once __DIR__.'/osoba_jmeno.php';
    $person=cb_osoby_nacist($db,[$owner])[$owner]??[];
    $name=cb_osoba_jmeno($person);
    return 'Toto zařízení je registrováno na jiného uživatele'.($name!==''?' ('.$name.')':'').'. '
        .($registrace?'Novou registraci pro jiný účet nelze provést.':'Nelze jej použít pro ověření vstupu na jiný účet.');
}

/** Omezené oprávnění po správném hesle pouze nabízí volby; nedává přihlášení ani párování. */
function cb_telefon_volba_priprav(array $user, string $module, string $endpoint=''): void
{
    cb_session_forget_auth();
    $_SESSION['cb_vstup_volba']=['user'=>(int)$user['id_user'],'identita'=>cb_login_email_identita($user),
        'do'=>time()+900,'module'=>$module,'endpoint'=>$endpoint];
}

/** Čte jen čerstvý kontext po hesle nebo přesnou čekající QR výzvu; klient nikdy neurčuje příjemce e-mailu. */
function cb_telefon_zadatel(mysqli $db, string $challenge=''): array
{
    require_once __DIR__.'/prvni_vstup.php';
    $pending=(array)($_SESSION['cb_vstup_volba']??$_SESSION['cb_email_opakovat']['pending']??[]);
    if($challenge==='')$challenge=(string)($_SESSION['cb_2fa_token']??$_SESSION['cb_telefon_cekani']??$_SESSION['cb_email_opakovat']['vyzva']??'');
    $challengeId=0;
    if($challenge!==''){
        if(!cb_login_email_format($challenge))throw new DomainException('Neplatný ověřovací odkaz.');
        $stmt=$db->prepare("SELECT id,id_user FROM push_login_2fa WHERE token=? AND vytvoreno>=NOW()-INTERVAL 15 MINUTE AND stav IN ('ceka','exp') LIMIT 1");
        $stmt->bind_param('s',$challenge);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(!$row)throw new DomainException('Platnost ověřovacího odkazu vypršela. Přihlaste se znovu.');
        $uid=(int)$row['id_user'];$challengeId=(int)$row['id'];
    }else{
        if((int)($pending['do']??0)<=time())throw new DomainException('Platnost přihlášení vypršela. Zadejte znovu e-mail a heslo.');
        $uid=(int)($pending['user']??0);
    }
    $user=cb_prvni_vstup_user($db,$uid);
    if(!$user || (int)$user['aktivni']!==1 || ($challengeId===0 && !hash_equals(cb_login_email_identita($user),(string)($pending['identita']??''))))
        throw new DomainException('Přihlašovací údaje se změnily. Přihlaste se znovu.');
    return ['user'=>$user,'vyzva'=>$challengeId,'module'=>(string)($pending['module']??$_SESSION['cb_login_target_module']??'provoz'),
        'endpoint'=>$challengeId===0?(string)($pending['endpoint']??''):''];
}

/** Registrační novinky vyžadují pouze doplňující sloupce; jejich absence neblokuje běžné 2FA ani e-mailový vstup. */
function cb_telefon_schema(mysqli $db): bool
{
    $r=$db->query("SHOW COLUMNS FROM user_login_email_token WHERE Field IN ('registrace_puvodni_id','registrace_vyzva_id')");
    $ok=$r->num_rows===2;$r->free();
    $r=$db->query("SHOW COLUMNS FROM push_parovani WHERE Field='prohlizec_hash'");
    $ok=$ok && $r->num_rows===1;$r->free();return $ok;
}

/** Existující platný odkaz se při dalším zadání hesla pouze připomene, neposílá znovu. */
function cb_telefon_posledni_email(mysqli $db, array $user, string $purpose): ?array
{
    if($purpose!=='login' && !cb_telefon_schema($db))return null;
    $uid=(int)$user['id_user'];$identity=cb_login_email_identita($user);
    $extra=$purpose==='login'?'':' AND registrace_puvodni_id IS NOT NULL';
    $stmt=$db->prepare('SELECT id_token,ucel,platnost_do FROM user_login_email_token WHERE id_user=? AND identita_hash=? AND ucel=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW()'.$extra.' ORDER BY id_token DESC LIMIT 1');
    $stmt->bind_param('iss',$uid,$identity,$purpose);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    if($row && $purpose==='profil')$row['prohlizec']=cb_telefon_email_prohlizec($db,$uid,(int)$row['id_token']);
    return $row ? $row+['email'=>(string)$user['email'],'user'=>$uid] : null;
}

/** Vlastní handler předá pevný účel; registrace cizího telefonu je odmítnutá ještě před vydáním e-mailu. */
function cb_telefon_odeslat_pozadavek(string $purpose): void
{
    require_once __DIR__.'/ochrana_crf.php';
    try{
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST' || !cb_crf_platny())throw new DomainException('Platnost formuláře vypršela. Přihlaste se znovu.');
        $context=cb_telefon_zadatel(db(),is_string($_POST['vyzva']??null)?$_POST['vyzva']:'');
        $user=$context['user'];
        if($purpose!=='login' && cb_telefon_cizi_vlastnik(db(),(int)$user['id_user'],$context['endpoint']))
            throw new DomainException('Tento telefon je registrované zařízení jiného uživatele a nelze ho použít pro Váš vstup. Použijte přihlášení e-mailem.');
        cb_login_email_odeslat(db(),$user,$context['module'],$purpose,$context['vyzva']);
        $sent=cb_telefon_posledni_email(db(),$user,$purpose);
        if(!$sent)throw new RuntimeException('Odeslaný odkaz se nepodařilo ověřit.');
        $repeat=['pending'=>(array)($_SESSION['cb_vstup_volba']??$_SESSION['cb_email_opakovat']['pending']??[]),
            'vyzva'=>(string)($_POST['vyzva']??$_SESSION['cb_2fa_token']??$_SESSION['cb_telefon_cekani']??$_SESSION['cb_email_opakovat']['vyzva']??'')];
        cb_session_forget_auth();unset($_SESSION['cb_vstup_volba']);
        $_SESSION['cb_email_opakovat']=$repeat;
        $_SESSION['cb_login_email_odeslan']=$sent;
    }catch(Throwable $error){
        $_SESSION['cb_flash']=$error instanceof DomainException || $error instanceof CbUserVisibleException
            ?$error->getMessage():'E-mail se nepodařilo odeslat. Zkuste to znovu nebo kontaktujte správce IS.';
    }
    header('Location: '.cb_login_url(),true,303);exit;
}

/** Stejný odběr nesmějí souběžně získat dva účty; pořadí zámků je endpoint a pak účet. */
function cb_telefon_odber_zamek(mysqli $db,string $endpoint): string
{
    $key=hash('sha256','is-registrace|'.$endpoint);
    $stmt=$db->prepare('SELECT GET_LOCK(?,5) zamceno');$stmt->bind_param('s',$key);$stmt->execute();$ok=(int)($stmt->get_result()->fetch_assoc()['zamceno']??0)===1;$stmt->close();
    if(!$ok)throw new DomainException('Registrace se právě zpracovává. Zkuste dokončení znovu.');
    return $key;
}

/** Pojmenovaný zámek se uvolní také při rollbacku nebo opakovaném dokončení. */
function cb_telefon_odber_odemkni(mysqli $db,string $key): void
{
    $stmt=$db->prepare('SELECT RELEASE_LOCK(?)');$stmt->bind_param('s',$key);$stmt->execute();$stmt->close();
}

/** PC pouze převezme informaci o e-mailu vyžádaném z jeho QR; tato informace nikoho nepřihlašuje. */
function cb_telefon_email_z_qr(mysqli $db, string $challenge): ?array
{
    if(!cb_telefon_schema($db))return null;
    $stmt=$db->prepare("SELECT e.id_token,e.id_user,e.ucel,e.platnost_do,e.identita_hash FROM user_login_email_token e JOIN push_login_2fa p ON p.id=e.registrace_vyzva_id AND p.id_user=e.id_user WHERE p.token=? AND e.zruseno IS NULL AND e.platnost_do>NOW() ORDER BY e.id_token DESC LIMIT 1");
    $stmt->bind_param('s',$challenge);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$row)return null;
    require_once __DIR__.'/prvni_vstup.php';$user=cb_prvni_vstup_user($db,(int)$row['id_user']);
    if(!$user || (int)$user['aktivni']!==1 || !hash_equals(cb_login_email_identita($user),(string)$row['identita_hash']))return null;
    if($row['ucel']==='profil')$row['prohlizec']=cb_telefon_email_prohlizec($db,(int)$row['id_user'],(int)$row['id_token']);
    return $row+['email'=>(string)$user['email'],'user'=>(int)$user['id_user']];
}
