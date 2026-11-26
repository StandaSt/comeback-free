<?php
declare(strict_types=1);
/* Obnovuje odběry ověřených zařízení včetně návaznosti vypršelého PC připojení Co-Linku a eviduje prostředí. */
require_once __DIR__.'/zarizeni_historie.php';
require_once __DIR__.'/prohlizec_nazev.php';

/** Ukládáme jen výčtové technické stavy, nikdy URL s tokenem, endpoint, cookie nebo celý user agent. */
function cb_push_obnova_prostredi(mysqli $db, string $app, int $user, int $device, array $data, int $type = 1): void
{
    $d=$data['diagnostic']??null;
    if (!is_array($d)) return;
    $states=['granted','denied','default','prompt','unsupported','unknown'];
    $parts=['Prohlížeč='. (cb_prohlizec_aktualni()?:'nezjištěn')];
    foreach(['permission','notification','permission_api','push_permission'] as $name) {
        $value=$name==='permission'?($data[$name]??'unknown'):($d[$name]??'unknown');
        $parts[]=$name.'='.(in_array($value,$states,true)?$value:'unknown');
    }
    $parts[]='source='.(($d['source']??'')==='worker'?'worker':'page');
    foreach(['subscription','frame','standalone'] as $name)$parts[]=$name.'='.(!empty($d[$name])?'1':'0');
    // Host pochází z požadavku, scope se omezuje na známé rozsahy bez identifikátorů.
    $host=(string)($_SERVER['HTTP_HOST']??'');
    $parts[]='host='.(preg_match('/\A[a-zA-Z0-9.:-]{1,150}\z/D',$host)?$host:'nezjištěn');
    $scope=(string)($d['scope']??'');
    $base=function_exists('cb_root_url')?cb_root_url(''):'/';
    $parts[]='scope='.(in_array($scope,[$base,$base.'co_link/',$base.'ukoly/'],true)?$scope:'jiny');
    $detail=implode('; ',$parts);
    $stmt=cb_zarizeni_sql($db,"SELECT duvod FROM zarizeni_historie WHERE aplikace=? AND id_user=? AND user_typ=? AND id_zarizeni=? AND udalost='opravneni_prostredi' ORDER BY id DESC LIMIT 1",[$app,$user,$type,$device]);
    $old=(string)($stmt->get_result()->fetch_assoc()['duvod']??'');$stmt->close();
    if($old!==$detail)cb_zarizeni_udalost($db,$app,$user,$type,$device,'opravneni_prostredi',$detail);
}

/** Stejná pravidla platí pro IS i Co-Link; libovolná URL nesmí vytvořit serverový HTTP cíl. */
function cb_push_obnova_validace(array $sub): void
{
    $endpoint=(string)($sub['endpoint']??'');
    $host=strtolower((string)parse_url($endpoint,PHP_URL_HOST));
    // Chromium vrací také tento přesný Google host; obecné *.google.com není push služba.
    $chromium=$host==='jmt17.google.com' && str_starts_with((string)parse_url($endpoint,PHP_URL_PATH),'/fcm/send/');
    $allowed=$host==='fcm.googleapis.com' || $chromium || $host==='updates.push.services.mozilla.com'
        || str_ends_with($host,'.push.services.mozilla.com') || $host==='web.push.apple.com'
        || str_ends_with($host,'.push.apple.com') || str_ends_with($host,'.notify.windows.com');
    $decode=static fn(string $s)=>base64_decode(strtr($s,'-_','+/'),true);
    $keys=(array)($sub['keys']??[]);
    $public=$decode((string)($keys['p256dh']??''));$auth=$decode((string)($keys['auth']??''));
    if (!$allowed || parse_url($endpoint,PHP_URL_SCHEME)!=='https' || strlen($endpoint)>2048
        || parse_url($endpoint,PHP_URL_USER)!==null || parse_url($endpoint,PHP_URL_PASS)!==null
        || parse_url($endpoint,PHP_URL_PORT)!==null || !is_string($public) || strlen($public)!==65
        || !is_string($auth) || strlen($auth)!==16) throw new DomainException('Nepodporovaný odběr oznámení.');
}

/** Poslední jednoznačný výsledek patří dané verzi; starší audit bez ID omezujeme jejím vznikem. */
function cb_push_obnova_neplatny(mysqli $db, string $app, int $user, int $device, int $subscription, int $type = 1): bool
{
    $stmt=cb_zarizeni_sql($db,"SELECT h.udalost,h.duvod FROM zarizeni_historie h
        WHERE h.aplikace=? AND h.id_user=? AND h.user_typ=? AND h.id_zarizeni=?
        AND (h.id_vazba=? OR (h.id_vazba IS NULL AND h.kdy >= (SELECT vytvoreno FROM zarizeni_push_odber WHERE id=?)))
        AND (h.udalost='push_prijat' OR (h.udalost='push_selhal' AND (h.duvod LIKE 'HTTP 404;%' OR h.duvod LIKE 'HTTP 410;%')))
        ORDER BY h.id DESC LIMIT 1",[$app,$user,$type,$device,$subscription,$subscription]);
    $row=$stmt->get_result()->fetch_assoc();$stmt->close();
    return $row && $row['udalost']==='push_selhal';
}

/** Shodu profilu určuje výhradně ověřená PC vazba v DB. Při uložení se zamknou i nalezené odběry. */
function cb_push_obnova_kolize(mysqli $db, string $app, int $user, int $device, string $endpoint, bool $lock): array
{
    $params=[];
    $joins='';
    $canResume='0';
    if ($app==='co_link') {
        $joins="LEFT JOIN co_zarizeni current_pc ON current_pc.id=? AND current_pc.uzivatel=?
            AND current_pc.zruseno IS NULL AND current_pc.platnost_do>NOW() AND current_pc.pc_hash<>''
          LEFT JOIN co_zarizeni previous_pc ON previous_pc.id=o.id_zarizeni
            AND previous_pc.uzivatel=current_pc.uzivatel AND previous_pc.pc_hash=current_pc.pc_hash
            AND previous_pc.zruseno IS NULL AND previous_pc.platnost_do<=NOW()
            AND o.id_user=current_pc.uzivatel AND o.user_typ=1";
        $canResume='previous_pc.id IS NOT NULL';
        $params=[$device,$user];
    }
    array_push($params,$app,$device);
    // Bez odběru v prohlížeči hledáme jen doklad předchozího odběru tohoto účtu a profilu.
    $filter=$endpoint==='' ? $canResume : 'o.endpoint_hash=UNHEX(SHA2(?,256))';
    if ($endpoint!=='') $params[]=$endpoint;
    $suffix=$lock && $app==='co_link' ? ' FOR UPDATE' : ($endpoint==='' || $app!=='co_link' ? ' LIMIT 1' : '');
    $stmt=cb_zarizeni_sql($db,"SELECT o.id,o.id_zarizeni,o.klic_public,o.klic_auth,($canResume) AS lze_navazat
        FROM zarizeni_push_odber o $joins WHERE o.aplikace=? AND o.id_zarizeni<>? AND o.stav='aktivni'
        AND $filter$suffix",$params);
    $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    return $rows;
}

/** Zachová historickou verzi na vypršelém připojení a stejný odběr zapíše pod aktuální připojení. */
function cb_push_obnova_prevest(mysqli $db, string $app, int $user, int $device, array $data, array $collisions): int
{
    // Starší klienti mohou mít stejný klíč uložený s jiným zápisem Base64.
    $normalize=static fn(string $key): string => rtrim(strtr($key,'+/','-_'),'=');
    foreach ($collisions as $row) {
        if (!(int)$row['lze_navazat']
            || !hash_equals($normalize($row['klic_public']),$normalize($data['keys']['p256dh']))
            || !hash_equals($normalize($row['klic_auth']),$normalize($data['keys']['auth']))) {
            throw new DomainException('Odběr patří jinému připojení. Otevřete aplikaci ve svém registrovaném prohlížeči.');
        }
        if (cb_push_obnova_neplatny($db,$app,$user,(int)$row['id_zarizeni'],(int)$row['id'])) {
            throw new DomainException('Starý odběr už neplatí. Zkuste obnovu znovu.',409);
        }
    }

    foreach ($collisions as $row) {
        cb_zarizeni_sql($db,"UPDATE zarizeni_push_odber SET stav='nahrazeny',ukoncen=NOW(6) WHERE id=? AND stav='aktivni'",[(int)$row['id']])->close();
    }
    $id=cb_zarizeni_push_uloz($db,$app,$user,1,$device,$data);
    foreach ($collisions as $row) {
        cb_zarizeni_udalost($db,$app,$user,1,(int)$row['id_zarizeni'],'push_odber_preveden',
            'Stejný profil prohlížeče pokračuje na připojení '.$device.', odběr '.$id.'.',$user,(int)$row['id'],'aktivni','nahrazeny');
    }
    return $id;
}

/** Volající ověřil vlastníka a drží zámek zařízení; souběžný starý klient nesmí přepsat nový odběr. */
function cb_push_obnova_vyrid(mysqli $db, string $app, int $user, int $device, array $data, int $type = 1): array
{
    if (!in_array($app,['is','co_link','co_tym'],true) || !in_array($type,[1,2],true) || ($type===2 && $app!=='co_tym')) {
        throw new InvalidArgumentException('Neplatná aplikace nebo typ účtu.');
    }
    $old=cb_zarizeni_push_nacti($db,$app,$device);
    $base=(int)($old['id']??0);
    $endpoint=(string)($data['endpoint']??'');
    $bad=$old && cb_push_obnova_neplatny($db,$app,$user,$device,$base,$type);
    $permission=(string)($data['permission']??'unknown');
    cb_zarizeni_opravneni($db,$app,$user,$type,$device,$permission);
    if(($data['action']??'check')==='check')cb_push_obnova_prostredi($db,$app,$user,$device,$data,$type);
    $result=['registered'=>true,'enabled'=>$old!==null,'base'=>$base,'renew'=>$bad && $endpoint===$old['endpoint']];
    if (($data['action']??'check')==='check') {
        if ($app==='co_link' && $permission==='granted'
            && (!$old || ($endpoint!=='' && ($endpoint!==$old['endpoint'] || $result['renew'])))) {
            $collisions=cb_push_obnova_kolize($db,$app,$user,$device,$endpoint,false);
            foreach ($collisions as $row) {
                // Cizí odběr nesmíme v prohlížeči odhlásit ani při dřívějším neúspěšném doručení.
                if (!(int)$row['lze_navazat']) {
                    $result['renew']=false;
                    return $result;
                }
            }
            if ($collisions) $result['enabled']=true;
            if ($endpoint!=='') {
                foreach ($collisions as $row) {
                    if (cb_push_obnova_neplatny($db,$app,$user,(int)$row['id_zarizeni'],(int)$row['id'])) $result['renew']=true;
                }
            }
        }
        return $result;
    }
    if (($data['action']??'')!=='save' || $permission!=='granted') throw new DomainException('Nejdřív povolte oznámení.');
    cb_push_obnova_validace($data);
    if ((int)($data['base']??-1)!==$base) throw new DomainException('Odběr se mezitím změnil. Zkuste obnovu znovu.',409);
    if ($result['renew']) throw new DomainException('Starý odběr už neplatí. Zkuste obnovu znovu.',409);
    $collisions=cb_push_obnova_kolize($db,$app,$user,$device,$endpoint,true);
    $id=$collisions ? cb_push_obnova_prevest($db,$app,$user,$device,$data,$collisions)
        : cb_zarizeni_push_uloz($db,$app,$user,$type,$device,$data);
    return ['registered'=>true,'enabled'=>true,'base'=>$id,'renew'=>false,'saved'=>true];
}
