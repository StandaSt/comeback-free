<?php
declare(strict_types=1);
/* Ověřuje 2FA profily stejného telefonu a návrat jejich vlastních cookies; cizí účet ani ukončený telefon přístup nezíská. */
require_once __DIR__.'/zarizeni_historie.php';

/** Výslovné potvrzení na oprávněném telefonu nejdřív připraví cookie, nikoli hotové schválení pro polling. */
function cb_2fa_potvrzeni_priprav(mysqli $db, array $row, array $delivery): bool
{
    unset($_SESSION['cb_2fa_potvrzeni_cookie']);
    $user=(int)($row['id_user']??0);$device=(int)($row['id_zarizeni']??0);
    if (($row['stav']??'')!=='ceka' || (int)($row['zbyva_sec']??0)<=0
        || !cb_2fa_zarizeni_opravnene($row,cb_duveryhodne_zarizeni_cookie_id($db,$user),$delivery)) return false;
    // Zachováme identitu právě schvalujícího profilu; jeho cookie nesmí být přepsána cookie jiného prohlížeče.
    $cookieProfile=cb_duveryhodne_zarizeni_cookie_id($db,$user);
    $candidate=$cookieProfile>0?$cookieProfile:(int)($delivery['profil']??$device);
    if(!cb_telefon_profily_shodne($db,$user,$candidate,$device))return false;
    $device=$candidate;
    if (!cb_duveryhodne_zarizeni_uloz_cookie($db,$user,$device,'prihlaseni')) return false;
    $_SESSION['cb_2fa_potvrzeni_cookie']=['vyzva'=>hash('sha256',(string)$row['token']),
        'user'=>$user,'zarizeni'=>$device,'do'=>time()+min(120,(int)$row['zbyva_sec'])];
    return true;
}

/** Až další požadavek telefonu s vrácenou cookie dokončí původní schválení; PC tím žádnou důvěru nezíská. */
function cb_2fa_potvrzeni_dokonci(mysqli $db, array $row, array $delivery, ?string &$duvod = null): bool
{
    $duvod='vyzva';
    $pending=(array)($_SESSION['cb_2fa_potvrzeni_cookie']??[]);
    unset($_SESSION['cb_2fa_potvrzeni_cookie']);
    $user=(int)($row['id_user']??0);$device=(int)($pending['zarizeni']??0);
    if ((int)($pending['user']??0)!==$user || !cb_telefon_profily_shodne($db,$user,$device,(int)($row['id_zarizeni']??0))
        || (int)($pending['do']??0)<=time()
        || !hash_equals((string)($pending['vyzva']??''),hash('sha256',(string)$row['token']))
        || ($row['stav']??'')!=='ceka' || (int)($row['zbyva_sec']??0)<=0) return false;
    if (!cb_duveryhodne_zarizeni_potvrd_cookie($db,$user,$device,'prihlaseni')) {$duvod='ulozeni';return false;}
    $done=cb_2fa_rozhodni($db,(string)$row['token'],'ok',$delivery);
    if($done)$duvod=null;
    return $done;
}

/** Transakční kontrola se nesmí spoléhat na FOR UPDATE nad tabulkou bez skutečných řádkových zámků. */
function cb_prihlaseni_zamky(mysqli $db): bool
{
    static $ready=null;
    if($ready!==null)return $ready;
    $r=$db->query("SELECT COUNT(*) pocet FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('user','push_login_2fa','push_zarizeni','push_parovani','user_login_email_token') AND ENGINE='InnoDB'");
    $ready=(int)$r->fetch_assoc()['pocet']===5;$r->free();return $ready;
}

/** Bez připravených sloupců se nový způsob ověření nesmí vrátit ke starému nezabezpečenému QR. */
function cb_prihlaseni_schema(mysqli $db): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $result = $db->query("SHOW COLUMNS FROM push_login_2fa WHERE Field IN ('zarizeni_token_hash','overeno_zarizeni')");
        $ready = $result->num_rows === 2 && cb_prihlaseni_zamky($db);
        $result->free();
    } catch (Throwable $error) { $ready = false; }
    return $ready;
}

/** Rozhodnutí a kontrola zařízení proběhnou pod zámkem; telefon nesmí být mezitím nahrazen. */
function cb_2fa_rozhodni(mysqli $db, string $token, string $decision, array $delivery): bool
{
    if (!in_array($decision, ['ok','ne'], true) || !cb_prihlaseni_schema($db)) return false;
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND,NOW(),vyprsi) zbyva_sec FROM push_login_2fa WHERE token=? FOR UPDATE');
        $stmt->bind_param('s', $token); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$row || $row['stav'] !== 'ceka' || (int)$row['zbyva_sec'] <= 0) { $db->rollback(); return false; }
        $device = (int)$row['id_zarizeni']; $user = (int)$row['id_user'];
        $stmt = $db->prepare('SELECT id FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 FOR UPDATE');
        $stmt->bind_param('ii', $device, $user); $stmt->execute(); $active = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$active || !cb_2fa_zarizeni_opravnene($row, cb_duveryhodne_zarizeni_cookie_id($db,$user), $delivery)) {
            $db->rollback(); return false;
        }
        $stmt = $db->prepare("UPDATE push_login_2fa SET stav=?, rozhodnuto=NOW(), overeno_zarizeni=? WHERE id=? AND stav='ceka' AND vyprsi>NOW()");
        $id = (int)$row['id']; $stmt->bind_param('sii', $decision, $device, $id); $stmt->execute();
        $ok = $stmt->affected_rows === 1; $stmt->close();
        if($ok)cb_zarizeni_udalost($db,'is',$user,1,$device,$decision==='ok'?'prihlaseni_schvaleno':'prihlaseni_zamitnuto',
            cb_2fa_zarizeni_opravnene($row,0,$delivery)?'Ověřeno doručenou push výzvou.':'Ověřeno registrovaným telefonem přes QR.',$user,$id);
        $db->commit();
        cb_2fa_neoverene_vyrid($db);
        return $ok;
    } catch (Throwable $error) { $db->rollback(); throw $error; }
}

/** Polling přijme jen výsledek bezpečného schválení vlastní výzvy dosud aktivním zařízením. */
function cb_2fa_schvaleni_platne(mysqli $db, string $token, int $user): bool
{
    if (!cb_prihlaseni_schema($db)) return false;
    $stmt = $db->prepare("SELECT p.id FROM push_login_2fa p JOIN push_zarizeni z ON z.id=p.id_zarizeni AND z.id_user=p.id_user AND z.aktivni=1 WHERE p.token=? AND p.id_user=? AND p.stav='ok' AND p.vyprsi>NOW() AND p.overeno_zarizeni=p.id_zarizeni LIMIT 1");
    $stmt->bind_param('si', $token, $user); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    return is_array($row);
}

/** Doručovací tajemství musí patřit této výzvě; QR obsahuje pouze její veřejný identifikátor. */
function cb_2fa_doruceni_platne(array $row, string $secret): bool
{
    $hash = (string)($row['zarizeni_token_hash'] ?? '');
    return preg_match('/\A[a-f0-9]{64}\z/D', $secret) === 1
        && strlen($hash) === 64 && hash_equals($hash, hash('sha256', $secret));
}

/** Uložené potvrzení doručení platí jen pro jednu dosud platnou výzvu a její konkrétní zařízení. */
function cb_2fa_zarizeni_opravnene(array $row, int $cookieDevice, array $delivery): bool
{
    if ((int)($row['id_user'] ?? 0) <= 0 || (int)($row['id_zarizeni'] ?? 0) <= 0) return false;
    // Ani přeposlané doručovací tajemství nesmí převzít prohlížeč s platnou cizí registrací.
    require_once __DIR__.'/telefon_vstup.php';
    if(cb_telefon_cizi_vlastnik(db(),(int)$row['id_user']))return false;
    if (cb_telefon_profily_shodne(db(),(int)$row['id_user'],$cookieDevice,(int)$row['id_zarizeni'])) return true;
    $hash = (string)($row['zarizeni_token_hash'] ?? '');
    return $hash !== '' && (int)($delivery['do'] ?? 0) > time()
        && (int)($delivery['uzivatel'] ?? 0) === (int)$row['id_user']
        && (int)($delivery['zarizeni'] ?? 0) === (int)$row['id_zarizeni']
        && hash_equals(hash('sha256', (string)$row['token']), (string)($delivery['vyzva'] ?? ''))
        && hash_equals($hash, (string)($delivery['doruceni'] ?? ''));
}

/** Dočasná fronta leží pod společným zákazem HTTP přístupu; neobsahuje tokeny, endpointy ani jména. */
function cb_2fa_neoverene_adresar(): string
{
    return __DIR__.'/../tmp/2fa_otevreni';
}

/** Odloží pouze identifikátor nerozpoznaného otevření; jiná PHP session pak může vyhodnotit výsledek výzvy. */
function cb_2fa_neoverene_odloz(array $row): void
{
    $id=(int)($row['id']??0);$user=(int)($row['id_user']??0);
    if ($id<=0 || $user<=0) return;
    $dir=cb_2fa_neoverene_adresar();
    if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Nelze připravit odložené vyhodnocení 2FA.');
    if (file_put_contents($dir.'/'.$id.'.json',json_encode(['id'=>$id,'user'=>$user],JSON_THROW_ON_ERROR),LOCK_EX)===false) {
        throw new RuntimeException('Nelze odložit vyhodnocení 2FA.');
    }
}

/** Stručná zpráva pojmenuje vlastníka pouze z ověřené registrace, nikdy z IP nebo podobnosti adresy. */
function cb_2fa_incident_odesli(mysqli $db, array $row, int $owner): bool
{
    require_once __DIR__.'/osoba_jmeno.php';
    require_once __DIR__.'/../notifikace/notifikace_info.php';
    $label=static function(int $id) use($db): string {
        $stmt=$db->prepare('SELECT '.cb_osoba_jmeno_sql('u.id_user').' jmeno FROM user u WHERE u.id_user=?');
        $stmt->bind_param('i',$id);$stmt->execute();$person=$stmt->get_result()->fetch_assoc();$stmt->close();
        $name=trim((string)($person['jmeno']??''));return $name!==''?$name:'Uživatel #'.$id;
    };
    $target=(int)$row['id_user'];
    $text='Přihlašoval se: '.$label($target).'.'."\n"
        . ($owner>0 ? 'Použitý telefon: '.$label($owner).'.' : 'Telefon nerozpoznán, vlastník neznámý. Přihlášení nebylo schváleno.');
    $result=cb_info_posli_jednou([1],'2fa_cizi_zarizeni',$owner>0?'Cizí telefon při přihlášení':'Neschválené přihlášení',$text,
        '2fa-telefon:'.(int)$row['id'].':'.$owner,
        ['id_vyzvy'=>(int)$row['id'],'id_prihlasovaneho'=>$target,'id_vlastnika_zarizeni'=>$owner?:null]);
    return !empty($result['ok']) || (int)($result['id_admin_info']??0)>0;
}

/** Polling a další 2FA požadavky vyřídí i odložené výzvy z jiných prohlížečů; SMTP běží až po rozhodnutí. */
function cb_2fa_neoverene_vyrid(mysqli $db): void
{
    if ((string)($GLOBALS['PROSTREDI']??'')!=='SERVER') return;
    $files=glob(cb_2fa_neoverene_adresar().'/*.json')?:[];
    foreach(array_slice($files,0,30) as $file) {
        $handle=@fopen($file,'r+');if($handle===false) continue;
        $remove=false;$attempted=false;
        try {
            if (!flock($handle,LOCK_EX|LOCK_NB)) continue;
            $event=json_decode((string)stream_get_contents($handle),true);
            $id=(int)($event['id']??0);$user=(int)($event['user']??0);
            if ($id<=0 || $user<=0) { $remove=true;continue; }
            $stmt=$db->prepare('SELECT p.*,TIMESTAMPDIFF(SECOND,NOW(),p.vyprsi) zbyva_sec,
                EXISTS(SELECT 1 FROM user_login l WHERE l.id_user=p.id_user AND l.akce=1 AND l.kdy>=p.vytvoreno) nasledny_login
                FROM push_login_2fa p WHERE p.id=? LIMIT 1');
            $stmt->bind_param('i',$id);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
            // Úspěch téže výzvy nebo následné řádné přihlášení jinou povolenou cestou potlačí neurčitý poplach.
            if (!$row || (int)$row['id_user']!==$user || $row['stav']==='ok' || !empty($row['nasledny_login'])) { $remove=true;continue; }
            if ($row['stav']==='ceka' && (int)$row['zbyva_sec']>0) continue;
            if (!in_array($row['stav'],['ceka','ne','exp'],true)) { $remove=true;continue; }
            // Jeden požadavek smí spustit nanejvýš jeden vedlejší push; starší fronta nesmí brzdit přihlašování.
            $attempted=true;
            $remove=cb_2fa_incident_odesli($db,$row,0);
        } catch(Throwable $error) {
            error_log('2FA: odložené upozornění se nepodařilo vyhodnotit.');
        } finally {
            flock($handle,LOCK_UN);fclose($handle);
            if ($remove) @unlink($file);
        }
        if ($attempted) break;
    }
}

/** Známý cizí vlastník se hlásí hned; pouhé nerozpoznané otevření až podle konečného výsledku. */
function cb_2fa_cizi_zarizeni_oznamit(mysqli $db, array $row): void
{
    if ((string)($GLOBALS['PROSTREDI'] ?? '') !== 'SERVER') return;
    try {
        // Původní snímek mohl mezitím schválit správný telefon. Uzavřenou výzvu už nehlásíme jako nový incident.
        $token = (string)($row['token'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) return;
        $stmt = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND,NOW(),vyprsi) zbyva_sec FROM push_login_2fa WHERE token=? LIMIT 1');
        $stmt->bind_param('s', $token); $stmt->execute(); $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$current || $current['stav'] !== 'ceka' || (int)$current['zbyva_sec'] <= 0) return;
        $row = $current;
        require_once __DIR__ . '/duveryhodne_zarizeni.php';
        $owner = cb_duveryhodne_zarizeni_vlastnik($db);
        $target = (int)$row['id_user'];
        // I důkaz prohlížeče mohl vzniknout v souběžném požadavku; před upozorněním jej znovu ověříme.
        if (cb_2fa_zarizeni_opravnene($row, cb_duveryhodne_zarizeni_cookie_id($db,$target),
            (array)($_SESSION['cb_2fa_doruceni'] ?? []))) return;
        if ($owner>0 && $owner!==$target) cb_2fa_incident_odesli($db,$row,$owner);
        else cb_2fa_neoverene_odloz($row);
    } catch (Throwable $error) {
        // Selhání notifikace nikdy nesmí povolit odmítnuté přihlášení ani zveřejnit token.
        error_log('2FA: upozornění na cizí zařízení se nepodařilo odeslat.');
    }
}
