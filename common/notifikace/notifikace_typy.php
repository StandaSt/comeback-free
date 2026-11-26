<?php
declare(strict_types=1);
/* Sestavuje obálku a kontroluje platnost zdrojové události při každém doručení. */

/** Společný katalog určuje cíl podle účelu. Některé obecné informace používají svůj existující detail. */
function cb_notifikace_detail(string $type, array $query = [], string $detail = ''): string
{
    $path = match ($type) {
        '2fa' => 'provoz/mobil/mobil_overeni.php',
        'informace' => 'provoz/mobil/admin_info.php',
        'helpdesk' => 'provoz/mobil/mobil_helpdesk.php',
        'co_link' => 'co_link/',
        'co_tym' => 'ukoly/index.php',
        'smeny', 'login' => 'index.php',
        default => throw new InvalidArgumentException('Neznámý cíl oznámení.'),
    };
    $url = $type==='informace' && $detail!=='' ? $detail
        : (($GLOBALS['PROSTREDI'] ?? '')==='SERVER' ? 'https://comebacks.cz/'.$path : cb_root_url($path));
    // U starších detailů může URL už obsahovat filtry a kotvu. Nový ověřovací parametr patří před kotvu.
    if (!$query) return $url;
    [$base,$fragment] = array_pad(explode('#',$url,2),2,null);
    return $base.(str_contains($base,'?')?'&':'?').http_build_query($query,'','&',PHP_QUERY_RFC3986)
        .($fragment===null?'':'#'.$fragment);
}

/** Stávající moduly předají již autorizovaný detail; nové odkazy směřují pouze na stejný web. */
function cb_notifikace_obalka(array $payload): array
{
    $url = (string)($payload['url'] ?? '');
    if ($url === '' || preg_match('~[\\\\\x00-\x20]~', $url) || str_starts_with($url, '//')) {
        throw new InvalidArgumentException('Neplatný cíl notifikace.');
    }
    $parts = parse_url($url);
    if ($parts === false || isset($parts['user']) || isset($parts['pass'])
        || (isset($parts['scheme']) && ($parts['scheme'] !== 'https'
            || strcasecmp((string)($parts['host'] ?? ''), 'comebacks.cz') !== 0
            || (isset($parts['port']) && $parts['port'] !== 443)))) {
        throw new InvalidArgumentException('Notifikace musí směřovat na vlastní web.');
    }
    // Technické chyby nesmí na zamčené obrazovce odhalit interní text ani při starším klientovi.
    if (in_array($payload['type'] ?? '', ['SYSTEM_ERROR_ADMIN','HELPDESK_CREATE_ERROR_ADMIN'], true)) $payload['body'] = '';
    return $payload;
}

/** Tajné odkazy a soukromý obsah čekají na opakování pouze šifrované, mimo historii a administraci. */
function cb_notifikace_sifra(array|string $value): array|string
{
    if (!defined('CB_VAPID_PRIVATE') || CB_VAPID_PRIVATE==='') throw new RuntimeException('Chybí klíč pro frontu Web Push.');
    $key = hash_hmac('sha256', 'comeback-notifikace-obalka-v1', CB_VAPID_PRIVATE, true);
    if (is_array($value)) {
        $iv = random_bytes(12);
        $raw = openssl_encrypt(json_encode($value, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($raw === false) throw new RuntimeException('Obálku oznámení nelze uložit.');
        return base64_encode($iv.$tag.$raw);
    }
    $raw = base64_decode($value, true);
    $json = $raw !== false && strlen($raw) > 28
        ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) : false;
    if ($json === false) throw new RuntimeException('Obálku oznámení nelze přečíst.');
    return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
}

/** Modulové podmínky se ověřují i při dalším pokusu; zařízení se vybírá vždy podle aktuální verze. */
function cb_notifikace_platna(mysqli $db, array $row, array $data): bool
{
    $user = (int)$row['prijemce'];
    $device = (int)$row['zarizeni'];
    $ref = (int)$row['id_zdroje'];
    if ($row['druh'] === '2fa_login') {
        require_once __DIR__.'/../lib/telefon_profily.php';
        $challenge = cb_notifikace_radky($db, "SELECT id_zarizeni FROM push_login_2fa
            WHERE id=? AND id_user=? AND stav='ceka' AND vyprsi>NOW() AND zarizeni_token_hash=?",
            [$ref,$user,$data['kontrola'] ?? ''])[0] ?? null;
        return $challenge && cb_telefon_profily_shodne($db, $user, $device, (int)$challenge['id_zarizeni']);
    }
    if ($row['zdroj'] === 'co_link') {
        require_once __DIR__.'/../../co_link/co_lib/co_data.php';
        require_once __DIR__.'/../../co_link/co_lib/co_push_prijemce_overit.php';
        $target = cb_notifikace_radky($db, 'SELECT z.id zprava,z.konverzace,z.smazano,d.uzivatel,d.zruseno,d.pc_hash,d.platnost_do
            FROM co_zprava z JOIN co_zarizeni d ON d.id=? AND d.uzivatel=? WHERE z.id=?', [$device,$user,$ref])[0] ?? null;
        return $target && co_push_prijemce_overit($target + ['endpoint'=>true]);
    }
    if ($row['zdroj'] === 'smeny' && empty($data['info'])) {
        return (bool)cb_notifikace_radky($db, 'SELECT 1 FROM smeny_oznameni o JOIN hr_person p ON p.id_person=o.id_person
            WHERE o.id_smeny_oznameni=? AND o.nahrazeno IS NULL AND p.id_user=?', [$ref,$user]);
    }
    if ($row['zdroj'] === 'helpdesk') {
        return (bool)cb_notifikace_radky($db, 'SELECT 1 FROM helpdesk_notifikace WHERE id_helpdesk_notifikace=? AND id_user=?', [$ref,$user]);
    }
    if (!empty($data['info'])) {
        return (bool)cb_notifikace_radky($db, 'SELECT 1 FROM admin_info_user
            WHERE id_admin_info=? AND id_user=?', [$ref,$user]);
    }
    if ($row['zdroj'] === 'co_tym') {
        require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_upozorneni.php';
        require_once __DIR__.'/../../ukoly/uk_db/uk_tym_kontexty_nacist.php';
        $actor = uk_tym_osoba($db,(int)$row['typ_prijemce'],$user);
        $job = cb_notifikace_radky($db,'SELECT * FROM uk_upozorneni WHERE id=? AND uzivatel=? AND uzivatel_typ=? AND odeslano IS NULL',
            [$ref,$user,(int)$row['typ_prijemce']])[0] ?? null;
        if (!$actor || !$job) return false;
        $task = (int)$job['zadani'];
        $raw = uk_tym_kontexty_nacist($db,[$task])[$task] ?? null;
        if (!$raw) return false;
        $settings = cb_notifikace_radky($db,'SELECT stagnace_hodin,predstih_hodin,opakovani_hodin FROM uk_nastaveni WHERE id=1')[0] ?? [];
        try {
            $context = uk_tym_kontext_overit($actor,$raw['zadani'],$raw['ukoly'],$raw['prideleni'],$raw['ucastnici']);
            uk_tym_oznameni_overit($context,$actor,$job,$settings,time());
            return true;
        } catch (DomainException $error) {
            return false;
        }
    }
    return true;
}
