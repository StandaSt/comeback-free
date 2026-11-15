<?php
declare(strict_types=1);

/*
 * Účel souboru: Vydává a jednorázově spotřebovává přihlašovací
 * e-mailové tokeny na 15 minut včetně samostatného oprávnění k párování. Vydání vyžaduje ověřené heslo.
 * Příjemcem je výhradně platný hlavní e-mail HR; user.email slouží pouze k identifikaci účtu.
 * Po ověření hesla rozliší první registraci od přihlášení; výslovné Přihlásit bez mobilu vždy zůstává přihlášením.
 * Změna existujícího telefonu má vlastní výslovný účel.
 * Tokeny jsou oddělené od obnovy hesla; historie zaznamenává i přesný důvod odmítnutí bez hodnoty tokenu.
 */
require_once __DIR__.'/zarizeni_historie.php';

/* Oddělená verze váže odkaz také na HR schránku; staré odkazy na user.email již nejsou platné. */
function cb_login_email_identita(array $user): string
{
    return hash('sha256', 'hr-email-v1' . "\0" . (string)($user['hr_email'] ?? '') . "\0" . (string)$user['email'] . "\0" . (string)$user['heslo_hash']);
}

/* Rozpozna pouze nahodny 256bitovy token v presne ocekavanem formatu. */
function cb_login_email_format(string $token): bool
{
    return preg_match('/\A[a-f0-9]{64}\z/', $token) === 1;
}

/** Volá se až po ověření hesla a aktivity; výslovný e-mailový vstup neblokuje chybějící registrace telefonu. */
function cb_login_email_po_hesle(mysqli $db, array $user, string $module, bool $emailLogin = false): bool
{
    require_once __DIR__.'/duveryhodne_zarizeni.php';
    // Náhradní vstup přes heslo a HR schránku nesmí uživatele uvěznit v nedokončené registraci telefonu.
    $registration = !$emailLogin && (string)($GLOBALS['PROSTREDI'] ?? '') !== 'LOCAL'
        && (int)cb_system_setting('on_2fa',1) === 1
        && cb_duveryhodne_zarizeni_aktivni_id($db,(int)$user['id_user']) <= 0;
    if (!$registration && !$emailLogin) return false;
    $purpose = $registration ? 'parovani' : 'login';
    $email = cb_login_email_odeslat($db,$user,$module,$purpose);
    // Odeslání samo nepřihlašuje ani neuděluje oprávnění k párování; pokračuje až spotřebovaný odkaz.
    cb_session_forget_auth();
    unset($_SESSION['cb_local_login_user_id'],$_SESSION['cb_prvni_vstup_user_id'],$_SESSION['cb_obnoveni_hesla_user_id'],$_SESSION['cb_flash']);
    $_SESSION['cb_login_email_odeslan'] = ['email'=>$email,'ucel'=>$purpose,'bez_zarizeni'=>$registration];
    return true;
}

/* Vytvori odkaz; zamek uzivatele serializuje soubezne zadosti i limit odesilani. */
function cb_login_email_odeslat(mysqli $db, array $user, string $module, string $ucel = 'login'): string
{
    require_once __DIR__.'/prihlaseni_zabezpeceni.php';
    if (!cb_prihlaseni_zamky($db)) throw new RuntimeException('Přihlášení e-mailem čeká na bezpečnou přípravu databáze správcem IS.');
    if (!in_array($ucel, ['login','parovani','zmena_telefonu'], true)) throw new InvalidArgumentException('Neplatný účel přihlašovacího odkazu.');
    $idUser = (int)$user['id_user'];
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $identita = cb_login_email_identita($user);
    $module = in_array($module, ['provoz', 'hr', 'smeny'], true) ? $module : 'provoz';
    $db->begin_transaction();
    try {
        // HR adresu načteme znovu při vydání odkazu; vstupní formulář ani user.email ji nesmí nahradit.
        $stmt = $db->prepare('SELECT email, heslo_hash,
            (SELECT e.email FROM hr_email e WHERE e.id_person=user.id_user AND e.platny=1 AND e.hlavni=1 ORDER BY e.id_email DESC LIMIT 1) AS hr_email
            FROM user WHERE id_user=? FOR UPDATE');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $aktualni = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $recipient = trim((string)($aktualni['hr_email'] ?? ''));
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new CbUserVisibleException('V HR nemáte platný hlavní e-mail. Ověřovací odkaz nebyl odeslán. Požádejte správce o doplnění e-mailu v HR.');
        }
        if (!is_array($aktualni) || !hash_equals($identita, cb_login_email_identita($aktualni))) {
            throw new CbUserVisibleException('Přihlašovací údaje se změnily. Přihlaste se znovu.');
        }
        $stmt = $db->prepare('SELECT COUNT(*) AS pocet, COALESCE(MAX(vytvoreno > NOW() - INTERVAL 60 SECOND), 0) AS nedavno FROM user_login_email_token WHERE id_user=? AND vytvoreno > NOW() - INTERVAL 15 MINUTE');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $limit = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int)$limit['nedavno'] > 0 || (int)$limit['pocet'] >= 5) {
            // Opakované kliknutí nesmí uživatele zablokovat: dosud platný e-mail stejného účelu zůstává použitelný.
            $stmt = $db->prepare('SELECT id_token FROM user_login_email_token WHERE id_user=? AND identita_hash=? AND ucel=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW() ORDER BY vytvoreno DESC LIMIT 1');
            $stmt->bind_param('iss', $idUser, $identita, $ucel);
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
        $stmt = $db->prepare('UPDATE user_login_email_token SET zruseno=NOW() WHERE id_user=? AND pouzito IS NULL AND zruseno IS NULL');
        $stmt->bind_param('i', $idUser);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('INSERT INTO user_login_email_token (id_user, token_hash, identita_hash, cil_modul, ucel, vytvoreno, platnost_do) VALUES (?, ?, ?, ?, ?, NOW(), NOW() + INTERVAL 15 MINUTE)');
        $stmt->bind_param('issss', $idUser, $hash, $identita, $module, $ucel);
        $stmt->execute();
        $stmt->close();
        cb_zarizeni_udalost($db,'is',$idUser,1,null,'email_odkaz_vydan','Příjemce: '.$recipient.'; účel: '.$ucel,$idUser);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    // SMTP probiha mimo transakci; pri chybe zustane odkaz zneplatneny a limit zachovany.
    try {
        require_once __DIR__ . '/email_login.php';
        // Produkcni odkaz nesmi prevzit podvrzenou Host hlavicku prihlasovaciho pozadavku.
        $path = 'common/lib/login_email_vstup.php?t=' . $token;
        $url = ($GLOBALS['PROSTREDI'] ?? '') === 'SERVER'
            ? 'https://comebacks.cz/' . $path : cb_url_abs($path);
        cb_email_login_odeslat($recipient, $url, $ucel,['aplikace'=>'is','user'=>$idUser,'typ'=>1,'puvodce'=>$idUser]);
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
        'vyprsel'=>'Platnost tohoto přihlašovacího odkazu skutečně vypršela. Platí 15 minut od vyžádání. Vyžádejte si nový přes Přihlásit bez mobilu.',
        'pouzit'=>'Tento přihlašovací odkaz už byl použit. Pro další přihlášení si vyžádejte nový přes Přihlásit bez mobilu.',
        'zrusen'=>'Tento přihlašovací odkaz byl zrušen. Použijte odkaz z nejnovějšího ověřovacího e-mailu.',
        'identita_zmenena'=>'Od vydání odkazu se změnily přihlašovací údaje nebo hlavní e-mail v HR. Vyžádejte si nový přihlašovací odkaz.',
        'ucet_neaktivni'=>'Účet nemá povolený přístup do IS. Kontaktujte správce.',
        'schema'=>'Přihlášení e-mailem čeká na přípravu databáze správcem IS.',
        default=>'Přihlašovací odkaz není platný. Použijte celý odkaz z ověřovacího e-mailu nebo si vyžádejte nový přes Přihlásit bez mobilu.',
    };
}

/* Atomicky spotřebuje platný odkaz; důvod odmítnutí loguje bez tokenu a plnou session smí vytvořit jen volající po úspěchu. */
function cb_login_email_spotrebuj(mysqli $db, string $token, ?string &$reason = null): ?array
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
        return $ok ? ['user' => $user, 'module' => (string)$row['cil_modul'], 'ucel'=>(string)$row['ucel']] : null;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
