<?php
declare(strict_types=1);

/*
 * Ucel souboru: Bezpecne rozpoznani registrovaneho zarizeni pri prihlaseni.
 * Cookie v3 používá vlastní náhodný klíč registrace, nezávislý na push. Platné v2 se bezpečně převádějí.
 * Stare v1 cookies vytvorene pouhym schvalenim QR nejsou dukazem zarizeni.
 * Novou cookie smi volajici vystavit az po overenem parovani nebo dukazu doruceni push.
 * Platnost cookie se vzdy overuje proti aktualnimu zaznamu v push_zarizeni.
 * Kontrola vrací také bezpečný důvod odmítnutí; obsah cookie ani podpis se do diagnostiky nepředává.
 * Vydání cookie není důkazem uložení: dokončení vyžaduje její skutečný návrat v dalším požadavku.
 */
require_once __DIR__.'/zarizeni_historie.php';
require_once __DIR__.'/telefon_profily.php';

/** Klíč existuje pouze u aktivní registrace; jeho doplnění po ověření nemění historickou identitu. */
function cb_duveryhodne_zarizeni_klic(mysqli $db, int $user, int $device, bool $create = false, bool $pending = false): string
{
    if($create){
        $key=random_bytes(32);
        cb_zarizeni_sql($db,'UPDATE push_zarizeni SET overeni_klic=? WHERE id=? AND id_user=? AND aktivni=1 AND overeni_klic IS NULL',[$key,$device,$user])->close();
    }
    $stmt=cb_zarizeni_sql($db,'SELECT HEX(overeni_klic) klic,overeni_stav FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 LIMIT 1',[$device,$user]);
    $row=$stmt->get_result()->fetch_assoc();$stmt->close();
    return $row && ($pending || $row['overeni_stav']==='potvrzena') ? (string)($row['klic']??'') : '';
}

/* Vrati host-only nazev cookie; na HTTPS pouzije bezpecnostni prefix __Host. */
function cb_duveryhodne_zarizeni_cookie_nazev(): string
{
    $sessionCookie = session_get_cookie_params();
    return !empty($sessionCookie['secure'])
        ? '__Host-cb_duveryhodne_zarizeni'
        : 'cb_duveryhodne_zarizeni';
}

/* Odvodi samostatny podpisovy klic z existujiciho serveroveho VAPID klice. */
function cb_duveryhodne_zarizeni_podpisovy_klic(): string
{
    if (!defined('CB_VAPID_PRIVATE') || trim((string)CB_VAPID_PRIVATE) === '') {
        return '';
    }

    return hash_hmac('sha256', 'comeback-duveryhodne-zarizeni-v2', (string)CB_VAPID_PRIVATE, true);
}

/* Vytvori podpis cookie svazany s uzivatelem, zarizenim, expiraci a push endpointem. */
function cb_duveryhodne_zarizeni_podpis(int $idUser, int $idZarizeni, int $expirace, string $endpointHash): string
{
    $klic = cb_duveryhodne_zarizeni_podpisovy_klic();
    if ($klic === '') {
        return '';
    }

    $data = $idUser . '|' . $idZarizeni . '|' . $expirace . '|' . strtoupper($endpointHash);
    return hash_hmac('sha256', $data, $klic);
}

/* Najde aktivni zarizeni uzivatele podle push endpointu z aktualniho prohlizece. */
function cb_duveryhodne_zarizeni_podle_endpointu(mysqli $db, int $idUser, string $endpoint): int
{
    $endpoint = trim($endpoint);
    if ($idUser <= 0 || strlen($endpoint) < 20 || strlen($endpoint) > 2048) {
        return 0;
    }

    $stmt = $db->prepare("SELECT id FROM push_zarizeni WHERE id_user=? AND endpoint_hash=UNHEX(SHA2(?,256)) AND aktivni=1 AND overeni_stav='potvrzena' LIMIT 1");
    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param('is', $idUser, $endpoint);
    $stmt->execute();
    $stmt->bind_result($idZarizeni);
    $nalezeno = $stmt->fetch();
    $stmt->close();

    return $nalezeno ? (int)$idZarizeni : 0;
}

/* Vrátí stabilní kořen telefonu; přidání prohlížeče nezmění identitu výměny ani rozepsaných odkazů. */
function cb_duveryhodne_zarizeni_aktivni_id(mysqli $db, int $idUser): int
{
    if ($idUser <= 0) {
        return 0;
    }

    $column=cb_telefon_profily_schema($db)?'COALESCE(telefon_id,id)':'id';
    $stmt = $db->prepare("SELECT $column AS id FROM push_zarizeni WHERE id_user=? AND aktivni=1 AND overeni_stav='potvrzena' ORDER BY id DESC LIMIT 1");
    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $stmt->bind_result($idZarizeni);
    $nalezeno = $stmt->fetch();
    $stmt->close();

    return $nalezeno ? (int)$idZarizeni : 0;
}

/* Nacte hash endpointu konkretniho aktivniho zarizeni. */
function cb_duveryhodne_zarizeni_endpoint_hash(mysqli $db, int $idUser, int $idZarizeni): string
{
    if ($idUser <= 0 || $idZarizeni <= 0) {
        return '';
    }

    $stmt = $db->prepare('SELECT HEX(endpoint_hash) FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 LIMIT 1');
    if (!$stmt) {
        return '';
    }

    $stmt->bind_param('ii', $idZarizeni, $idUser);
    $stmt->execute();
    $stmt->bind_result($endpointHash);
    $nalezeno = $stmt->fetch();
    $stmt->close();

    return $nalezeno ? strtoupper((string)$endpointHash) : '';
}

/* Vydá cookie pro ověřené zařízení; účel oddělí dokončení registrace od potvrzení přihlášení. */
function cb_duveryhodne_zarizeni_uloz_cookie(mysqli $db, int $idUser, int $idZarizeni, string $ucel): bool
{
    if (!in_array($ucel, ['registrace', 'prihlaseni'], true)) throw new InvalidArgumentException('Neplatný účel potvrzení telefonu.');
    unset($_SESSION['cb_zarizeni_potvrzeni'][$ucel]);
    $endpointHash = cb_duveryhodne_zarizeni_endpoint_hash($db, $idUser, $idZarizeni);
    if ($endpointHash === '') {
        error_log('Rozpoznání telefonu: nelze vydat cookie pro neaktivní nebo cizí registraci; user='.$idUser.'; device='.$idZarizeni);
        return false;
    }

    $expirace = time() + (365 * 24 * 60 * 60);
    $key=cb_duveryhodne_zarizeni_klic($db,$idUser,$idZarizeni,true,true);
    $podpis = $key!=='' ? hash_hmac('sha256',$idUser.'|'.$idZarizeni.'|'.$expirace,hex2bin($key)) : '';
    if ($podpis === '') {
        error_log('Rozpoznání telefonu: podpisový klíč není dostupný.');
        return false;
    }

    if (headers_sent($headerFile,$headerLine)) {
        error_log('Rozpoznání telefonu: hlavičky již byly odeslány v '.basename($headerFile).':'.$headerLine);
        return false;
    }

    $sessionCookie = session_get_cookie_params();
    $hodnota = 'v3.' . $idZarizeni . '.' . $expirace . '.' . $podpis;
    $ulozeno = setcookie(cb_duveryhodne_zarizeni_cookie_nazev(), $hodnota, [
        'expires' => $expirace,
        'path' => '/',
        'domain' => '',
        'secure' => !empty($sessionCookie['secure']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if ($ulozeno) {
        cb_zarizeni_udalost($db,'is',$idUser,1,$idZarizeni,'cookie_vydana',$ucel,$idUser);
        // Otisk slouží jen jako potvrzení návratu právě vydané cookie, nikoli jako další způsob přihlášení.
        $_SESSION['cb_zarizeni_potvrzeni'][$ucel] = ['user'=>$idUser, 'zarizeni'=>$idZarizeni,
            'otisk'=>hash('sha256', $hodnota), 'do'=>time()+120];
    } else error_log('Rozpoznání telefonu: vydání cookie selhalo; user='.$idUser.'; device='.$idZarizeni);

    return $ulozeno;
}

/** Potvrdí skutečný návrat právě vydané cookie a znovu ověří aktivitu i vlastníka registrace. */
function cb_duveryhodne_zarizeni_potvrd_cookie(mysqli $db, int $idUser, int $idZarizeni, string $ucel): bool
{
    $pending = (array)($_SESSION['cb_zarizeni_potvrzeni'][$ucel] ?? []);
    unset($_SESSION['cb_zarizeni_potvrzeni'][$ucel]);
    $cookie = (string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()] ?? '');
    if ((int)($pending['user'] ?? 0) !== $idUser || (int)($pending['zarizeni'] ?? 0) !== $idZarizeni
        || (int)($pending['do'] ?? 0) <= time() || $cookie === ''
        || !hash_equals((string)($pending['otisk'] ?? ''), hash('sha256', $cookie))
        || cb_duveryhodne_zarizeni_cookie_id($db, $idUser, $reason, false, $ucel==='registrace') !== $idZarizeni) {
        cb_zarizeni_udalost($db,'is',$idUser,1,$idZarizeni,'cookie_potvrzeni_selhalo',$ucel,$idUser);
        error_log('Rozpoznání telefonu: právě vydaná cookie se nevrátila v platném potvrzení; user='.$idUser.'; device='.$idZarizeni.'; ucel='.$ucel);
        return false;
    }

    $stmt = $db->prepare('UPDATE push_zarizeni SET naposledy=NOW() WHERE id=? AND id_user=? AND aktivni=1');
    $stmt->bind_param('ii', $idZarizeni, $idUser);
    $stmt->execute();
    $stmt->close();
    cb_zarizeni_udalost($db,'is',$idUser,1,$idZarizeni,'cookie_potvrzena',$ucel,$idUser);
    cb_telefon_prohlizec_zaznamenej($db,$idUser,$idZarizeni);
    if($ucel==='registrace')$_SESSION['cb_registrace_prokazana']=['user'=>$idUser,'zarizeni'=>$idZarizeni,'do'=>time()+60];
    return true;
}

/** Selhání uložení nesmí uživatele poslat do další registrace ani předstírat úspěch. */
function cb_duveryhodne_zarizeni_chyba_ulozeni(): string
{
    return 'Omlouváme se, rozpoznání tohoto telefonu se nepodařilo uložit. Telefon zůstává zaregistrovaný, registraci prosím neopakujte. Kontaktujte správce IS, aby mohl problém dořešit.';
}

/* Overi podepsanou cookie a vrati id aktivniho zarizeni daneho uzivatele. */
function cb_duveryhodne_zarizeni_cookie_id(mysqli $db, int $idUser, ?string &$reason = null, bool $expired = false, bool $pending = false): int
{
    $reason = 'chybi';
    $cookie = trim((string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()] ?? ''));
    if ($idUser <= 0 || $cookie === '') {
        return 0;
    }

    $casti = explode('.', $cookie);
    if (count($casti) !== 4 || !ctype_digit($casti[1]) || !ctype_digit($casti[2]) || !preg_match('/^[a-f0-9]{64}$/i', $casti[3])) {
        $reason = 'format';
        return 0;
    }
    if (!in_array($casti[0],['v2','v3'],true)) {
        $reason = 'stara_verze';
        return 0;
    }

    $idZarizeni = (int)$casti[1];
    $expirace = (int)$casti[2];
    if ($idZarizeni <= 0 || (!$expired && $expirace < time())) {
        $reason = 'expirace_nebo_id';
        return 0;
    }

    $endpointHash = cb_duveryhodne_zarizeni_endpoint_hash($db, $idUser, $idZarizeni);
    if ($endpointHash === '') {
        $reason = 'zarizeni_neaktivni_nebo_jiny_ucet';
        return 0;
    }

    $key=cb_duveryhodne_zarizeni_klic($db,$idUser,$idZarizeni,false,$pending);
    // Stav potvrzení kontrolujeme i pro v2; nepřipravený nový telefon není platný druhý faktor.
    $stmt=cb_zarizeni_sql($db,'SELECT overeni_stav FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 LIMIT 1',[$idZarizeni,$idUser]);
    $state=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$state || (!$pending && $state['overeni_stav']!=='potvrzena')) {$reason='registrace_nepotvrzena';return 0;}
    $ocekavanyPodpis = $casti[0]==='v2' ? cb_duveryhodne_zarizeni_podpis($idUser, $idZarizeni, $expirace, $endpointHash)
        : ($key!=='' ? hash_hmac('sha256',$idUser.'|'.$idZarizeni.'|'.$expirace,hex2bin($key)) : '');
    if ($ocekavanyPodpis === '' || !hash_equals($ocekavanyPodpis, strtolower($casti[3]))) {
        $reason = 'podpis';
        return 0;
    }

    $reason = 'platna';
    return $idZarizeni;
}

/** Vlastníka smíme pojmenovat jen po kontrole podpisu v2 vůči jeho skutečnému aktivnímu odběru. */
function cb_duveryhodne_zarizeni_vlastnik(mysqli $db): int
{
    $cookie = (string)($_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()] ?? '');
    $parts = explode('.', $cookie);
    if (count($parts) !== 4 || !in_array($parts[0],['v2','v3'],true) || !ctype_digit($parts[1])) return 0;
    $device = (int)$parts[1];
    $stmt = $db->prepare('SELECT id_user FROM push_zarizeni WHERE id=? AND aktivni=1 LIMIT 1');
    $stmt->bind_param('i', $device); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $user = (int)($row['id_user'] ?? 0);
    return $user > 0 && cb_duveryhodne_zarizeni_cookie_id($db, $user) === $device ? $user : 0;
}
