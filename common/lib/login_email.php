<?php
declare(strict_types=1);

/*
 * Účel souboru: Vydává a jednorázově spotřebovává přihlašovací
 * e-mailové tokeny na 15 minut včetně samostatného oprávnění k párování. Vydání vyžaduje ověřené heslo.
 * Příjemcem ověřovacích zpráv je výhradně přihlašovací adresa účtu user.email.
 * Po hesle nabídne samostatné volby; registrační zprávy vznikají pouze výslovným stisknutím tlačítka.
 * Přidání profilu zachovává telefon; výslovná výměna po ověření nového ukončí všechny předchozí profily.
 * Tokeny jsou oddělené od obnovy hesla; historie zaznamenává i přesný důvod odmítnutí bez hodnoty tokenu.
 */
require_once __DIR__.'/zarizeni_historie.php';

/* Nová verze váže odkaz na účet a heslo; odkazy vydané pro HR schránku se nepřevezmou. */
function cb_login_email_identita(array $user): string
{
    return hash('sha256', 'user-email-v2' . "\0" . (string)$user['email'] . "\0" . (string)$user['heslo_hash']);
}

/* Rozpozna pouze nahodny 256bitovy token v presne ocekavanem formatu. */
function cb_login_email_format(string $token): bool
{
    return preg_match('/\A[a-f0-9]{64}\z/', $token) === 1;
}

/** Volá se až po ověření hesla a aktivity; výslovný e-mailový vstup neblokuje chybějící registrace telefonu. */
function cb_login_email_po_hesle(mysqli $db, array $user, string $module, bool $emailLogin = false): bool
{
    require_once __DIR__.'/telefon_vstup.php';
    $protected=(string)($GLOBALS['PROSTREDI']??'')!=='LOCAL' && (int)cb_system_setting('on_2fa',1)===1;
    if(!$emailLogin && $protected){
        $uid=(int)$user['id_user'];
        $known=cb_duveryhodne_zarizeni_cookie_id($db,$uid,$reason,true);
        if(cb_duveryhodne_zarizeni_aktivni_id($db,$uid)<=0 || (cb_telefon_je_mobil() && $known<=0)){
            cb_telefon_volba_priprav($user,$module,is_string($_POST['device_endpoint']??null)?$_POST['device_endpoint']:'');
            $purpose=cb_duveryhodne_zarizeni_aktivni_id($db,$uid)>0?'profil':'parovani';
            $sent=cb_telefon_posledni_email($db,$user,$purpose);
            if($sent)$_SESSION['cb_login_email_odeslan']=$sent;
            return true;
        }
    }
    if(!$emailLogin)return false;
    // Výslovné tlačítko přihlašuje pouze přes e-mail, nezakládá registraci.
    cb_login_email_odeslat($db,$user,$module,'login');
    $sent=cb_telefon_posledni_email($db,$user,'login');
    cb_session_forget_auth();unset($_SESSION['cb_vstup_volba']);
    $_SESSION['cb_login_email_odeslan']=$sent;
    $_SESSION['cb_email_opakovat']=['pending'=>['user'=>(int)$user['id_user'],'identita'=>cb_login_email_identita($user),
        'do'=>time()+900,'module'=>$module,'endpoint'=>''],'vyzva'=>''];
    return true;
}

/* Vytvori odkaz; zamek uzivatele serializuje soubezne zadosti i limit odesilani. */
function cb_login_email_odeslat(mysqli $db, array $user, string $module, string $ucel = 'login', int $vyzvaId = 0): string
{
    require_once __DIR__.'/prihlaseni_zabezpeceni.php';
    if (!cb_prihlaseni_zamky($db)) throw new RuntimeException('Přihlášení e-mailem čeká na bezpečnou přípravu databáze správcem IS.');
    if (!in_array($ucel, ['login','parovani','profil','zmena_telefonu'], true)) throw new InvalidArgumentException('Neplatný účel přihlašovacího odkazu.');
    require_once __DIR__.'/telefon_vstup.php';
    if($ucel!=='login' && !cb_telefon_schema($db))throw new CbUserVisibleException('Registrace telefonu čeká na přípravu databáze. Přihlášení přes e-mail zůstává dostupné.');
    if($ucel!=='login' && !cb_telefon_profily_schema($db))throw new CbUserVisibleException('Registrace telefonu čeká na přípravu profilů databáze. Přihlášení zůstává dostupné.');
    $idUser = (int)$user['id_user'];
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $identita = cb_login_email_identita($user);
    $module = in_array($module, ['provoz', 'hr', 'smeny'], true) ? $module : 'provoz';
    $db->begin_transaction();
    try {
        // Adresu účtu načteme znovu pod zámkem, aby odkaz neodešel na mezitím změněný e-mail.
        $stmt = $db->prepare('SELECT email, heslo_hash FROM user WHERE id_user=? FOR UPDATE');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $aktualni = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $recipient = trim((string)($aktualni['email'] ?? ''));
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new CbUserVisibleException('Účet nemá platný přihlašovací e-mail. Ověřovací odkaz nebyl odeslán. Požádejte správce o opravu e-mailu účtu.');
        }
        if (!is_array($aktualni) || !hash_equals($identita, cb_login_email_identita($aktualni))) {
            throw new CbUserVisibleException('Přihlašovací údaje se změnily. Přihlaste se znovu.');
        }
        // Stav původního telefonu zachytíme pod zámkem účtu již při žádosti, nikoli až po otevření e-mailu.
        $original=cb_duveryhodne_zarizeni_aktivni_id($db,$idUser);
        if($ucel==='parovani' && $original>0)throw new CbUserVisibleException('Telefon již máte registrovaný. Použijte Přidat tento prohlížeč nebo Mám nový telefon.');
        if(in_array($ucel,['profil','zmena_telefonu'],true) && $original<=0)throw new CbUserVisibleException('Nemáte registrovaný telefon. Použijte první registraci.');
        if($ucel!=='login' && cb_telefon_cizi_vlastnik($db,$idUser))throw new CbUserVisibleException('Tento telefon patří jinému uživateli. Registrace není možná.');
        $stmt = $db->prepare('SELECT COUNT(*) AS pocet, COALESCE(MAX(vytvoreno > NOW() - INTERVAL 60 SECOND), 0) AS nedavno FROM user_login_email_token WHERE id_user=? AND vytvoreno > NOW() - INTERVAL 15 MINUTE');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $limit = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int)$limit['nedavno'] > 0 || (int)$limit['pocet'] >= 5) {
            // Opakované kliknutí nesmí uživatele zablokovat: dosud platný e-mail stejného účelu zůstává použitelný.
            $sameOriginal=$ucel==='login'?'':' AND registrace_puvodni_id=?';
            $stmt = $db->prepare('SELECT id_token FROM user_login_email_token WHERE id_user=? AND identita_hash=? AND ucel=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW()'.$sameOriginal.' ORDER BY vytvoreno DESC LIMIT 1');
            if($ucel==='login')$stmt->bind_param('iss', $idUser, $identita, $ucel);
            else $stmt->bind_param('issi', $idUser, $identita, $ucel, $original);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($existing) {
                cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_opakovany_pozadavek','Příjemce: '.$recipient.'; zachován dříve vydaný odkaz účelu '.$ucel,$idUser);
                $db->commit(); return $recipient;
            }
            $limitReason=(int)$limit['pocet']>=5?'pet_za_15_minut':'odstup_jedna_minuta';
            cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_pozadavek_omezen',$limitReason.'; účel: '.$ucel,$idUser);
            // Záznam omezení musí přežít odmítnutí požadavku; žádný nový token se nevydal.
            $db->commit();
            throw new CbUserVisibleException($limitReason==='pet_za_15_minut'
                ?'Za posledních 15 minut už bylo vyžádáno 5 ověřovacích e-mailů. Použijte poslední platný odkaz nebo vyčkejte na uvolnění limitu.'
                :'Od posledního požadavku ještě neuplynula jedna minuta. Další e-mail můžete vyžádat po jejím uplynutí.');
        }
        $stmt = $db->prepare('UPDATE user_login_email_token SET zruseno=NOW() WHERE id_user=? AND ucel=? AND pouzito IS NULL AND zruseno IS NULL');
        $stmt->bind_param('is', $idUser, $ucel);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('INSERT INTO user_login_email_token (id_user, token_hash, identita_hash, cil_modul, ucel, vytvoreno, platnost_do) VALUES (?, ?, ?, ?, ?, NOW(), NOW() + INTERVAL 15 MINUTE)');
        $stmt->bind_param('issss', $idUser, $hash, $identita, $module, $ucel);
        $stmt->execute();
        $issuedTokenId=(int)$db->insert_id;
        $stmt->close();
        if($ucel!=='login' || ($vyzvaId>0 && cb_telefon_schema($db))){
            $original=in_array($ucel,['profil','zmena_telefonu'],true)?$original:0;
            $stmt=$db->prepare('UPDATE user_login_email_token SET registrace_puvodni_id=?,registrace_vyzva_id=? WHERE token_hash=?');
            $stmt->bind_param('iis',$original,$vyzvaId,$hash);$stmt->execute();$stmt->close();
        }
        $stmt=$db->prepare('SELECT platnost_do FROM user_login_email_token WHERE token_hash=?');
        $stmt->bind_param('s',$hash);$stmt->execute();$deadline=(string)$stmt->get_result()->fetch_assoc()['platnost_do'];$stmt->close();
        cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_odkaz_vydan','Příjemce: '.$recipient.'; účel: '.$ucel,$idUser);
        // Jméno cílového prohlížeče je metadata tohoto konkrétního e-mailu, nikdy důkaz registrace.
        $requestedBrowser=cb_prohlizec_aktualni();
        if($ucel==='profil' && $requestedBrowser!=='')cb_zarizeni_udalost($db,'is',$idUser,1,null,'profil_email_prohlizec',$requestedBrowser,$idUser,$issuedTokenId);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    // SMTP probiha mimo transakci; pri chybe zustane odkaz zneplatneny a limit zachovany.
    try {
        require_once __DIR__ . '/email_login.php';
        // Produkcni odkaz nesmi prevzit podvrzenou Host hlavicku prihlasovaciho pozadavku.
        $entry=match($ucel){'parovani'=>'registrace_email_vstup.php','zmena_telefonu'=>'vymena_email_vstup.php','profil'=>'profil_email_vstup.php',default=>'login_email_vstup.php'};
        $path = 'common/lib/'.$entry.'?t=' . $token;
        $url = ($GLOBALS['PROSTREDI'] ?? '') === 'SERVER'
            ? 'https://comebacks.cz/' . $path : cb_url_abs($path);
        $audit=['aplikace'=>'is','user'=>$idUser,'typ'=>1,'puvodce'=>$idUser];
        if($ucel==='parovani'){
            require_once __DIR__.'/email_registrace_telefonu.php';cb_email_registrace_telefonu($recipient,$url,$deadline,$audit);
        }elseif($ucel==='zmena_telefonu'){
            require_once __DIR__.'/email_vymena_telefonu.php';cb_email_vymena_telefonu($recipient,$url,$deadline,$audit);
        }elseif($ucel==='profil'){
            require_once __DIR__.'/email_profil_telefonu.php';cb_email_profil_telefonu($recipient,$url,$deadline,$audit,$requestedBrowser);
        }else cb_email_login_odeslat($recipient,$url,'login',$audit,$deadline);
        cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_odkaz_odeslan','Příjemce: '.$recipient.'; SMTP přijal zprávu účelu '.$ucel,$idUser);
    } catch (Throwable $e) {
        $stmt = $db->prepare('UPDATE user_login_email_token SET zruseno=NOW() WHERE token_hash=? AND pouzito IS NULL');
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $stmt->close();
        cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_odkaz_selhal',$ucel.'; '.cb_zarizeni_bezpecny_duvod($e->getMessage()),$idUser);
        throw $e;
    }
    return $recipient;
}

/** Uživatelský důvod odpovídá skutečnému stavu; použitý či zrušený odkaz nevydáváme za vypršelý. */
function cb_login_email_chyba(string $reason): string
{
    return match($reason){
        'vyprsel'=>'Platnost tohoto přihlašovacího odkazu vypršela. Vyžádejte si nový přes Přihlásit bez mobilu.',
        'pouzit'=>'Tento přihlašovací odkaz už byl použit. Pro další přihlášení si vyžádejte nový přes Přihlásit bez mobilu.',
        'zrusen'=>'Tento přihlašovací odkaz byl zrušen. Použijte odkaz z nejnovějšího ověřovacího e-mailu.',
        'identita_zmenena'=>'Od vydání odkazu se změnily přihlašovací údaje účtu. Vyžádejte si nový přihlašovací odkaz.',
        'ucet_neaktivni'=>'Účet nemá povolený přístup do IS. Kontaktujte správce.',
        'schema'=>'Přihlášení e-mailem čeká na přípravu databáze správcem IS.',
        default=>'Přihlašovací odkaz není platný. Použijte celý odkaz z ověřovacího e-mailu nebo si vyžádejte nový přes Přihlásit bez mobilu.',
    };
}

/* Atomicky spotřebuje platný odkaz; důvod odmítnutí loguje bez tokenu a plnou session smí vytvořit jen volající po úspěchu. */
function cb_login_email_spotrebuj(mysqli $db, string $token, ?string &$reason = null, string $expectedPurpose = 'login'): ?array
{
    require_once __DIR__.'/prihlaseni_zabezpeceni.php';
    $reason='schema';
    if (!cb_prihlaseni_zamky($db)) return null;
    $reason='format';
    if (!cb_login_email_format($token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT id_user, identita_hash, cil_modul, ucel FROM user_login_email_token WHERE token_hash=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW() FOR UPDATE');
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            // Zvláštní čtení vysvětlí odmítnutí; původní podmínky bezpečného spotřebování zůstávají beze změny.
            $stmt=$db->prepare('SELECT id_token,id_user,pouzito,zruseno,platnost_do<=NOW() AS prosly FROM user_login_email_token WHERE token_hash=? LIMIT 1');
            $stmt->bind_param('s',$hash);$stmt->execute();$rejected=$stmt->get_result()->fetch_assoc();$stmt->close();
            $reason=!is_array($rejected)?'nenalezen':($rejected['pouzito']!==null?'pouzit':($rejected['zruseno']!==null?'zrusen':(!empty($rejected['prosly'])?'vyprsel':'neplatny')));
            if(is_array($rejected)){
                cb_zarizeni_udalost($db,'is',(int)$rejected['id_user'],1,null,'email_odkaz_odmitnut',$reason,null,(int)$rejected['id_token']);
                $db->commit();return null;
            }
            $db->rollback();
            return null;
        }
        if($row['ucel']!==$expectedPurpose){$reason='jiny_ucel';$db->rollback();return null;}
        $stmt=$db->prepare('SELECT platnost_do FROM user_login_email_token WHERE token_hash=?');
        $stmt->bind_param('s',$hash);$stmt->execute();$deadline=(string)$stmt->get_result()->fetch_assoc()['platnost_do'];$stmt->close();
        $original=null;
        if($row['ucel']!=='login'){
            if(!cb_telefon_schema($db)){$reason='schema';$db->rollback();return null;}
            $stmt=$db->prepare('SELECT registrace_puvodni_id FROM user_login_email_token WHERE token_hash=?');
            $stmt->bind_param('s',$hash);$stmt->execute();$original=$stmt->get_result()->fetch_assoc()['registrace_puvodni_id'];$stmt->close();
            // Starý odkaz bez zachyceného původního ID nesmí převzít jinou registraci.
            if($original===null){$reason='stary_registracni_odkaz';$db->rollback();return null;}
        }
        require_once __DIR__ . '/prvni_vstup.php';
        $user = cb_prvni_vstup_user($db, (int)$row['id_user']);
        if (!is_array($user) || (int)$user['aktivni'] !== 1 || !hash_equals((string)$row['identita_hash'], cb_login_email_identita($user))) {
            $reason=!is_array($user)||(int)$user['aktivni']!==1?'ucet_neaktivni':'identita_zmenena';
            cb_zarizeni_udalost($db,'is',(int)$row['id_user'],1,null,'email_odkaz_odmitnut',$reason);
            $db->commit();
            return null;
        }
        $stmt = $db->prepare('UPDATE user_login_email_token SET pouzito=NOW() WHERE token_hash=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW()');
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if($ok)cb_zarizeni_udalost($db,'is',(int)$row['id_user'],1,null,'email_odkaz_overen',(string)$row['ucel'],(int)$row['id_user']);
        $reason=$ok?'overen':'soubezna_zmena';
        $db->commit();
        return $ok ? ['user' => $user, 'module' => (string)$row['cil_modul'], 'ucel'=>(string)$row['ucel'],'platnost_do'=>$deadline,'nahrazuje_id'=>(int)$original] : null;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
