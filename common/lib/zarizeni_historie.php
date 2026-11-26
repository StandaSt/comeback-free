<?php
declare(strict_types=1);
/* Trvalá historie identity telefonu a oddělených odběrů IS, Co-Linku a Co-Týmu; transport nikdy nemění registraci. */

/** Jednotný parametrizovaný dotaz; chybu povinné evidence nikdy nevydává za úspěch. */
function cb_zarizeni_sql(mysqli $db, string $sql, array $params = []): mysqli_stmt
{
    $stmt = $db->prepare($sql);
    if (!$stmt) throw new RuntimeException('Nelze připravit evidenci zařízení.');
    if ($params) {
        $types = implode('', array_map(static fn($v) => is_int($v) ? 'i' : 's', $params));
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) throw new RuntimeException('Nelze uložit evidenci zařízení.');
    return $stmt;
}

/** Historie neobsahuje odkazy, přihlašovací tajemství ani obsah cookie a push klíčů. */
function cb_zarizeni_bezpecny_duvod(?string $text): string
{
    $text = preg_replace('~https?://\S+|\b[A-Za-z0-9_-]{40,}\b~', '[skryto]', (string)$text) ?? '';
    return mb_substr($text, 0, 1000, 'UTF-8');
}

/** Původce se předává výslovně. Vrácené ID umožní propojit záznam s konkrétním pokusem. */
function cb_zarizeni_udalost(mysqli $db, string $app, int $user, int $type, ?int $device, string $event,
    string $reason = '', ?int $actor = null, ?int $reference = null, string $old = '', string $new = '', ?int $actorType = null): int
{
    if (!in_array($app, ['is','co_link','co_tym'], true) || !in_array($type, [1,2], true)
        || preg_match('/\A[a-z0-9_]{1,64}\z/D', $event) !== 1) throw new InvalidArgumentException('Neplatná událost zařízení.');
    $reason = cb_zarizeni_bezpecny_duvod($reason);
    $actorType=$actor===null?null:($actorType??$type);
    if($actorType!==null&&!in_array($actorType,[1,2],true))throw new InvalidArgumentException('Neplatný typ původce.');
    $stmt=cb_zarizeni_sql($db, 'INSERT INTO zarizeni_historie (aplikace,id_user,user_typ,id_zarizeni,udalost,duvod,id_puvodce,id_vazba,puvodni_stav,novy_stav,puvodce_typ,kdy) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(6))',
        [$app,$user,$type,$device,$event,$reason,$actor,$reference,$old,$new,$actorType]);
    $id=(int)$db->insert_id;
    $stmt->close();
    return $id;
}

/** Přijímá jen technické pozorování prohlížeče, nikoli důkaz identity nebo pokyn k odvolání registrace. */
function cb_zarizeni_opravneni(mysqli $db, string $app, int $user, int $type, int $device, string $permission): void
{
    if (!in_array($permission, ['granted','denied','default','unsupported','unknown'], true)) $permission='unknown';
    $stmt=cb_zarizeni_sql($db,'SELECT novy_stav FROM zarizeni_historie WHERE aplikace=? AND id_user=? AND user_typ=? AND id_zarizeni=? AND udalost=\'opravneni_pozorovano\' ORDER BY id DESC LIMIT 1',[$app,$user,$type,$device]);
    $old=(string)($stmt->get_result()->fetch_assoc()['novy_stav']??'');$stmt->close();
    if ($old!==$permission) cb_zarizeni_udalost($db,$app,$user,$type,$device,'opravneni_pozorovano','Stav oznámený prohlížečem; čas je okamžik pozorování.',null,null,$old,$permission);
}

/** Volající drží transakci a zámek vlastního zařízení; nový odběr vytváří verzi místo přepsání minulosti. */
function cb_zarizeni_push_uloz(mysqli $db, string $app, int $user, int $type, int $device, array $sub): int
{
    if (!in_array($app,['is','co_link','co_tym'],true)) throw new InvalidArgumentException('Neplatná aplikace.');
    $endpoint=(string)($sub['endpoint']??'');$public=(string)($sub['keys']['p256dh']??'');$auth=(string)($sub['keys']['auth']??'');
    if ($endpoint==='' || $public==='' || $auth==='') throw new InvalidArgumentException('Neúplný odběr oznámení.');
    $stmt=cb_zarizeni_sql($db,"SELECT id,endpoint,klic_public,klic_auth FROM zarizeni_push_odber WHERE aplikace=? AND id_zarizeni=? AND stav='aktivni' ORDER BY id DESC FOR UPDATE",[$app,$device]);
    $old=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
    foreach($old as $row) if($row['endpoint']===$endpoint && $row['klic_public']===$public && $row['klic_auth']===$auth) return (int)$row['id'];
    cb_zarizeni_sql($db,"UPDATE zarizeni_push_odber SET stav='nahrazeny',ukoncen=NOW(6) WHERE aplikace=? AND id_zarizeni=? AND stav='aktivni'",[$app,$device])->close();
    cb_zarizeni_sql($db,"INSERT INTO zarizeni_push_odber (aplikace,id_zarizeni,id_user,user_typ,endpoint,endpoint_hash,klic_public,klic_auth,stav,vytvoreno) VALUES (?,?,?,?,?,UNHEX(SHA2(?,256)),?,?,'aktivni',NOW(6))",[$app,$device,$user,$type,$endpoint,$endpoint,$public,$auth])->close();
    $id=(int)$db->insert_id;
    cb_zarizeni_udalost($db,$app,$user,$type,$device,'push_odber_vytvoren','Nová samostatná verze odběru.',$user,$id,$old?'aktivni':'','aktivni');
    return $id;
}

/** Výsledek transportu je pouze historie doručení; souhlas a registrace se nikdy nepřepisují. */
function cb_zarizeni_push_vysledek(mysqli $db, string $app, int $user, int $type, int $device, bool $ok, ?int $http, ?string $reason, ?int $subscription = null): int
{
    $detail=($http===null?'HTTP nezjištěno':'HTTP '.$http).'; '.($ok?'Přijato poskytovatelem.':cb_zarizeni_bezpecny_duvod($reason ?: 'Důvod poskytovatel nesdělil.'));
    return cb_zarizeni_udalost($db,$app,$user,$type,$device,$ok?'push_prijat':'push_selhal',$detail,null,$subscription,'',$ok?'ok':'fail');
}

/** Historické endpointy nikdy nevracíme jako aktuální; registry IS a aplikací zůstávají oddělené. */
function cb_zarizeni_push_nacti(mysqli $db, string $app, int $device): ?array
{
    $stmt=cb_zarizeni_sql($db,"SELECT id,endpoint,klic_public,klic_auth FROM zarizeni_push_odber WHERE aplikace=? AND id_zarizeni=? AND stav='aktivni' ORDER BY id DESC LIMIT 1",[$app,$device]);
    $row=$stmt->get_result()->fetch_assoc();$stmt->close();return $row?:null;
}
