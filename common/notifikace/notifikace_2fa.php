<?php
// Odesílá Web Push jen na platné odběry; neplatný transport nesmí zrušit registraci telefonu ani jeho rozpoznání.
declare(strict_types=1);
require_once __DIR__ . '/../lib/push_odber.php';
require_once __DIR__ . '/../lib/zarizeni_historie.php';

/*
 * Web Push – odeslání notifikace (server -> mobil)
 *
 * Použití:
 * - require_once __DIR__ . '/../notifikace/notifikace_2fa.php';
 * - cb_push_send_2fa($idUser, $token2fa);
 *
 * Závislosti:
 * - composer balík minishlink/web-push (vendor/autoload.php)
 * - neměnná registrace push_zarizeni a samostatné verze zarizeni_push_odber
 * - tabulka push_login_2fa (pro token a stav)
 *
 * Poznámky:
 * - výsledek odeslání povinně zapisuje do push_audit a historie zařízení
 * - pokud není žádné aktivní zařízení, vrátí false (bez chyby)
 */
/** Doplni k ceste od korene webu protokol a host; cilovy modul se uz nesmi odvozovat od odesilatele. */
function cb_push_url_abs(string $url): string
{
    $url = trim($url);
    if (preg_match('~^https?://~i', $url) === 1) {
        return $url;
    }

    // Spolecny URL helper urci protokol i host vcetne lokalniho portu; jeho cestu nepouzivame.
    preg_match('~^https?://[^/]+~i', cb_url_abs(''), $origin);
    return $origin[0] . '/' . ltrim($url, '/');
}

function cb_push_has_vendor(): bool
{
    return cb_push_vendor_autoload() !== '';
}

function cb_push_vendor_autoload(): string
{
    $paths = [
        __DIR__ . '/../../../vendor/autoload.php',
    ];

    foreach ($paths as $autoload) {
        if (is_file($autoload)) {
            return $autoload;
        }
    }

    return '';
}

/** Povinně uloží výsledek a známý bezpečný důvod transportu; chyba evidence nesmí zmizet potichu. */
function cb_push_audit_try_insert(
    int $idUser,
    ?int $idZarizeni,
    string $typ,
    string $stav,
    ?int $httpStatus,
    ?string $chyba
): void {
    $chyba=$chyba===null?null:cb_zarizeni_bezpecny_duvod($chyba);
    try {
        $conn = db();

        $stmt = $conn->prepare('
            INSERT INTO push_audit
            (id_user, id_zarizeni, typ, stav, http_status, chyba, vytvoreno)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ');

        if (!$stmt) {
            throw new RuntimeException('Nelze připravit audit doručení.');
        }

        $stmt->bind_param(
            'iissis',
            $idUser,
            $idZarizeni,
            $typ,
            $stav,
            $httpStatus,
            $chyba
        );

        $stmt->execute();
        $stmt->close();
        cb_zarizeni_push_vysledek($conn,'is',$idUser,1,(int)$idZarizeni,$stav==='ok',$httpStatus,$chyba);
    } catch (Throwable $e) {
        // Transport nezruší registraci ani při výpadku DB; závada evidence nezmizí potichu.
        error_log('Push audit nelze uložit: '.get_class($e).'; user='.$idUser.'; device='.(int)$idZarizeni.'; http='.(int)$httpStatus);
        throw $e;
    }
}

/** Chybějící konfigurace nebo knihovna je dohledatelný výsledek, nikoli tiché false bez důvodu. */
function cb_push_priprava_ok(int $user, string $type): bool
{
    $reason='';
    if(!defined('CB_VAPID_PUBLIC')||!defined('CB_VAPID_PRIVATE')||!defined('CB_VAPID_SUBJECT')
        ||trim((string)CB_VAPID_PUBLIC)===''||trim((string)CB_VAPID_PRIVATE)===''||trim((string)CB_VAPID_SUBJECT)==='')$reason='Chybí konfigurace VAPID.';
    elseif(!cb_push_has_vendor())$reason='Chybí knihovna Web Push.';
    if($reason==='')return true;
    cb_push_audit_try_insert($user,null,$type,'fail',null,$reason);return false;
}

/** Načte jen potvrzené registrace s aktuální samostatnou verzí odběru, bez změny jejich stavu. */
function cb_push_load_devices(int $idUser): array
{
    $out = [];

    $conn = db();
    $stmt = $conn->prepare('
        SELECT z.id, o.endpoint, o.klic_public, o.klic_auth, z.nazev
        FROM push_zarizeni z
        JOIN zarizeni_push_odber o ON o.id=(SELECT MAX(p.id) FROM zarizeni_push_odber p WHERE p.aplikace=\'is\' AND p.id_zarizeni=z.id AND p.stav=\'aktivni\')
        WHERE z.id_user=? AND z.aktivni=1 AND z.overeni_stav=\'potvrzena\'
        ORDER BY z.id ASC
    ');
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $stmt->bind_result($id, $endpoint, $klicPublic, $klicAuth, $nazev);

    while ($stmt->fetch()) {
        $out[] = [
            'id' => (int)$id,
            'endpoint' => (string)$endpoint,
            'klic_public' => (string)$klicPublic,
            'klic_auth' => (string)$klicAuth,
            'nazev' => is_string($nazev) ? (string)$nazev : null,
        ];
    }

    $stmt->close();

    return $out;
}

/** Oddělené tajemství dostane pouze registrovaný odběr; odkaz v QR je nikdy neobsahuje. */
function cb_push_send_2fa(int $idUser, string $token2fa): bool
{
    if ($idUser <= 0 || $token2fa === '') {
        return false;
    }

    if(!cb_push_priprava_ok($idUser,'2fa_login'))return false;

    require_once cb_push_vendor_autoload();

    require_once __DIR__ . '/../lib/prihlaseni_zabezpeceni.php';
    if (!cb_prihlaseni_schema(db())) return false;
    $stmt = db()->prepare("SELECT id_zarizeni FROM push_login_2fa WHERE token=? AND id_user=? AND stav='ceka' AND vyprsi>NOW() LIMIT 1");
    $stmt->bind_param('si', $token2fa, $idUser); $stmt->execute(); $challenge = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$challenge) return false;
    $expectedDevice = (int)$challenge['id_zarizeni'];
    $devices = array_values(array_filter(cb_push_load_devices($idUser), static fn(array $d): bool => (int)$d['id'] === $expectedDevice));
    if (count($devices) === 0) {
        cb_push_audit_try_insert($idUser,$expectedDevice,'2fa_login','fail',null,'Pro tuto potvrzenou registraci není uložen použitelný odběr push.');
        return false;
    }

    $auth = [
        'VAPID' => [
            'subject' => (string)CB_VAPID_SUBJECT,
            'publicKey' => (string)CB_VAPID_PUBLIC,
            'privateKey' => (string)CB_VAPID_PRIVATE,
        ],
    ];

    $webPush = new Minishlink\WebPush\WebPush($auth);

    $secret = bin2hex(random_bytes(32)); $secretHash = hash('sha256', $secret);
    $stmt = db()->prepare("UPDATE push_login_2fa SET zarizeni_token_hash=? WHERE token=? AND id_user=? AND id_zarizeni=? AND stav='ceka' AND vyprsi>NOW()");
    $stmt->bind_param('ssii', $secretHash, $token2fa, $idUser, $expectedDevice); $stmt->execute(); $prepared = $stmt->affected_rows === 1; $stmt->close();
    if (!$prepared) return false;
    // Produkční modulový helper vrací absolutní URL; kanonický host proto spojujeme pouze s pevnou cestou.
    $approvalQuery = 'mobil/mobil_overeni.php?t=' . rawurlencode($token2fa) . '&d=' . rawurlencode($secret);
    $url = ($GLOBALS['PROSTREDI'] ?? '') === 'SERVER'
        ? 'https://comebacks.cz/provoz/' . $approvalQuery : cb_push_url_abs(cb_module_url('provoz') . $approvalQuery);

    $payloadArr = [
        'type' => '2FA_LOGIN',
        'title' => 'Comeback',
        'body' => 'Schvalte přihlášení do IS.',
        'url' => $url,
        'token' => $token2fa,
    ];

    $payload = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $delivered = false;
    foreach ($devices as $d) {

        $sub = Minishlink\WebPush\Subscription::create([
            'endpoint' => $d['endpoint'],
            'publicKey' => $d['klic_public'],
            'authToken' => $d['klic_auth'],
        ]);

        $report = $webPush->sendOneNotification($sub, $payload);

        $stav = 'ok';
        $httpStatus = null;
        $chyba = null;

        if ($report) {
            try {
                $ok = $report->isSuccess();
                if (!$ok) {
                    $stav = 'fail';
                } else {
                    $delivered = true;
                }

                $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : null;
                if (is_int($code)) {
                    $httpStatus = $code;
                }

                if (!$ok) {
                    $reason = $report->getReason();
                    if (is_string($reason) && $reason !== '') {
                        $chyba = $reason;
                    } else {
                        $chyba = 'Push fail';
                    }
                }
            } catch (Throwable $e) {
                $stav = 'fail';
                $chyba = $e->getMessage();
            }
        } else {
            $stav = 'fail';
            $chyba = 'Push: bez reportu';
        }

        cb_push_audit_try_insert(
            $idUser,
            (int)$d['id'],
            '2fa_login',
            $stav,
            $httpStatus,
            $chyba
        );
        // Zpětně kompatibilní volání už nic neruší; chyba patří pouze do historie doručení.
        try {
            cb_push_odber_vyrad_zanikly(db(), $idUser, (int)$d['id'], $d['endpoint'], $httpStatus);
        } catch (Throwable $error) {
            error_log('2FA: nepodarilo se vyradit zanikly odber notifikaci.');
        }
    }

    return $delivered;
}

/** Upozorni administratora na neuspesny login; kliknuti vede na hlavni vstup IS. */
function cb_push_send_bad_login_admin(string $email, ?string $ip, int $adminUserId = 1): bool
{
    if (function_exists('cb_push_system_enabled') && !cb_push_system_enabled('notif_bad_login')) {
        return false;
    }

    $adminUserId = (int)$adminUserId;
    if ($adminUserId <= 0) {
        return false;
    }

    if(!cb_push_priprava_ok($adminUserId,'bad_login_admin'))return false;

    require_once cb_push_vendor_autoload();

    $devices = cb_push_load_devices($adminUserId);
    if (count($devices) === 0) {
        cb_push_audit_try_insert($adminUserId,null,'bad_login_admin','fail',null,'Není uložen použitelný odběr push.');
        return false;
    }

    $email = trim($email);
    if ($email === '') {
        $email = '---';
    }

    $ipText = is_string($ip) ? trim($ip) : '';
    if ($ipText === '') {
        $ipText = '---';
    }

    $auth = [
        'VAPID' => [
            'subject' => (string)CB_VAPID_SUBJECT,
            'publicKey' => (string)CB_VAPID_PUBLIC,
            'privateKey' => (string)CB_VAPID_PRIVATE,
        ],
    ];

    $webPush = new Minishlink\WebPush\WebPush($auth);

    $payloadArr = [
        'type' => 'BAD_LOGIN_ADMIN',
        'title' => 'Comeback',
        'body' => 'Neúspěšný pokus o přihlášení: ' . $email . ' IP ' . $ipText,
        'url' => cb_push_url_abs(cb_login_url()),
    ];

    $payload = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    foreach ($devices as $d) {
        $sub = Minishlink\WebPush\Subscription::create([
            'endpoint' => $d['endpoint'],
            'publicKey' => $d['klic_public'],
            'authToken' => $d['klic_auth'],
        ]);

        $report = $webPush->sendOneNotification($sub, $payload);

        $stav = 'ok';
        $httpStatus = null;
        $chyba = null;

        if ($report) {
            try {
                $ok = $report->isSuccess();
                if (!$ok) {
                    $stav = 'fail';
                }

                $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : null;
                if (is_int($code)) {
                    $httpStatus = $code;
                }

                if (!$ok) {
                    $reason = $report->getReason();
                    $chyba = is_string($reason) && $reason !== '' ? $reason : 'Push fail';
                }
            } catch (Throwable $e) {
                $stav = 'fail';
                $chyba = $e->getMessage();
            }
        } else {
            $stav = 'fail';
            $chyba = 'Push: bez reportu';
        }

        cb_push_audit_try_insert(
            $adminUserId,
            (int)$d['id'],
            'bad_login_admin',
            $stav,
            $httpStatus,
            $chyba
        );
    }

    return true;
}

function cb_push_system_enabled(string $key): bool
{
    $key = trim($key);
    if (!in_array($key, ['notif_chyby', 'notif_bad_login'], true)) {
        return false;
    }

    try {
        if (function_exists('cb_system_setting') && (int)cb_system_setting($key, 0) === 1) {
            return true;
        }

        $conn = db();
        $sql = 'SELECT `' . $key . '` AS value_on FROM set_system WHERE id_set = 1 LIMIT 1';
        $res = $conn->query($sql);
        if ($res instanceof mysqli_result) {
            $row = $res->fetch_assoc();
            $res->free();
            return (int)($row['value_on'] ?? 0) === 1;
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

/** Ulozi detail chyby a posle administratorovi odkaz; zname ID logu zobrazi v titulku i detailu bez zmeny starsich volani. */
function cb_push_send_error_admin(
    string $message,
    ?string $file = null,
    ?int $line = null,
    int $adminUserId = 1,
    string $notificationTitle = 'Chyba IS',
    string $notificationType = 'SYSTEM_ERROR_ADMIN',
    ?int $idLogChyby = null
): bool
{
    if (!cb_push_system_enabled('notif_chyby')) {
        return false;
    }

    $adminUserId = (int)$adminUserId;
    if ($adminUserId <= 0) {
        return false;
    }

    if(!cb_push_priprava_ok($adminUserId,'system_error_admin'))return false;

    require_once cb_push_vendor_autoload();

    $devices = cb_push_load_devices($adminUserId);
    if (count($devices) === 0) {
        cb_push_audit_try_insert($adminUserId,null,'system_error_admin','fail',null,'Není uložen použitelný odběr push.');
        return false;
    }

    $message = trim($message);
    if ($message === '') {
        $message = 'Neznámá chyba IS';
    }
    // Specializovaná chyba má vlastní rozpoznatelný titulek, detail zůstává až v tokenizovaném modálu.
    $notificationTitle = trim($notificationTitle);
    if ($notificationTitle === '') {
        $notificationTitle = 'Chyba IS';
    }
    // I u dlouheho specializovaneho titulku musi zustat cele kanonicke ID chyby viditelne.
    $errorIdSuffix = $idLogChyby !== null && $idLogChyby > 0 ? ' #' . $idLogChyby : '';
    $titleLimit = 90 - mb_strlen($errorIdSuffix, 'UTF-8');
    if (mb_strlen($notificationTitle, 'UTF-8') > $titleLimit) {
        $notificationTitle = mb_substr($notificationTitle, 0, $titleLimit - 3, 'UTF-8') . '...';
    }
    $notificationTitle .= $errorIdSuffix;
    $notificationType = strtoupper(trim($notificationType));
    if (preg_match('/^[A-Z0-9_]+$/', $notificationType) !== 1) {
        $notificationType = 'SYSTEM_ERROR_ADMIN';
    }
    $fileText = trim((string)$file);
    $lineText = ($line !== null && $line > 0) ? ':' . (string)$line : '';

    // Uplny detail ma tokenizovany modal; E-mail navic zobrazi predem sestaveny bezpecny souhrn v push.
    $detail = "IS zaznamenal neočekávanou technickou chybu.\n\n";
    if ($idLogChyby !== null && $idLogChyby > 0) {
        $detail .= 'ID chyby: ' . $idLogChyby . "\n\n";
    }
    $detail .= $message;
    if ($fileText !== '') {
        $detail .= "\nMísto v kódu: " . basename($fileText) . $lineText;
    }

    $conn = db();
    $infoType = 'system_error_admin';
    $infoTitle = $notificationTitle;
    $infoNote = 'Automaticky detail administratorske push notifikace.';
    $infoSender = null;
    $stmtInfo = $conn->prepare('
        INSERT INTO admin_info (typ, nadpis, obsah, pozn, id_odeslal, vytvoreno)
        VALUES (?, ?, ?, ?, ?, NOW())
    ');
    if (!$stmtInfo) {
        return false;
    }
    $stmtInfo->bind_param('ssssi', $infoType, $infoTitle, $detail, $infoNote, $infoSender);
    $stmtInfo->execute();
    $idAdminInfo = (int)$stmtInfo->insert_id;
    $stmtInfo->close();
    if ($idAdminInfo <= 0) {
        return false;
    }

    $token = bin2hex(random_bytes(32));
    $stmtUser = $conn->prepare('
        INSERT INTO admin_info_user (id_admin_info, id_user, token)
        VALUES (?, ?, ?)
    ');
    if (!$stmtUser) {
        return false;
    }
    $stmtUser->bind_param('iis', $idAdminInfo, $adminUserId, $token);
    $stmtUser->execute();
    $stmtUser->close();

    $modalUrl = cb_push_url_abs(cb_module_url('provoz') . 'mobil/admin_info.php?t=' . rawurlencode($token));
    $auth = [
        'VAPID' => [
            'subject' => (string)CB_VAPID_SUBJECT,
            'publicKey' => (string)CB_VAPID_PUBLIC,
            'privateKey' => (string)CB_VAPID_PRIVATE,
        ],
    ];

    $webPush = new Minishlink\WebPush\WebPush($auth);

    $payloadArr = [
        'type' => $notificationType,
        'title' => $notificationTitle,
        'body' => $notificationType === 'EMAIL_ERROR_ADMIN' ? mb_substr($message, 0, 600, 'UTF-8') : '',
        'url' => $modalUrl,
    ];

    $payload = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $delivered = false;
    foreach ($devices as $d) {
        $sub = Minishlink\WebPush\Subscription::create([
            'endpoint' => $d['endpoint'],
            'publicKey' => $d['klic_public'],
            'authToken' => $d['klic_auth'],
        ]);

        $report = $webPush->sendOneNotification($sub, $payload);

        $stav = 'ok';
        $httpStatus = null;
        $chyba = null;

        if ($report) {
            try {
                $ok = $report->isSuccess();
                if (!$ok) {
                    $stav = 'fail';
                } else {
                    $delivered = true;
                }

                $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : null;
                if (is_int($code)) {
                    $httpStatus = $code;
                }

                if (!$ok) {
                    $reason = $report->getReason();
                    $chyba = is_string($reason) && $reason !== '' ? $reason : 'Push fail';
                }
            } catch (Throwable $e) {
                $stav = 'fail';
                $chyba = $e->getMessage();
            }
        } else {
            $stav = 'fail';
            $chyba = 'Push: bez reportu';
        }

        cb_push_audit_try_insert(
            $adminUserId,
            (int)$d['id'],
            'system_error_admin',
            $stav,
            $httpStatus,
            $chyba
        );
    }

    $stmtSent = $conn->prepare('
        UPDATE admin_info_user
        SET odeslano = NOW()
        WHERE id_admin_info = ? AND id_user = ?
        LIMIT 1
    ');
    if ($stmtSent) {
        $stmtSent->bind_param('ii', $idAdminInfo, $adminUserId);
        $stmtSent->execute();
        $stmtSent->close();
    }

    return $delivered;
}

/** Oznami registraci zarizeni a pripoji uplnou adresu hlavniho vstupu IS. */
function cb_push_send_first_entry_admin(string $fullName, int $adminUserId = 1): bool
{
    $adminUserId = (int)$adminUserId;
    if ($adminUserId <= 0) {
        return false;
    }

    if(!cb_push_priprava_ok($adminUserId,'first_entry_admin'))return false;

    require_once cb_push_vendor_autoload();

    $devices = cb_push_load_devices($adminUserId);
    if (count($devices) === 0) {
        cb_push_audit_try_insert($adminUserId,null,'first_entry_admin','fail',null,'Není uložen použitelný odběr push.');
        return false;
    }

    $fullName = trim($fullName);
    if ($fullName === '') {
        $fullName = 'uživatel';
    }

    $auth = [
        'VAPID' => [
            'subject' => (string)CB_VAPID_SUBJECT,
            'publicKey' => (string)CB_VAPID_PUBLIC,
            'privateKey' => (string)CB_VAPID_PRIVATE,
        ],
    ];

    $webPush = new Minishlink\WebPush\WebPush($auth);

    $payloadArr = [
        'type' => 'FIRST_ENTRY_ADMIN',
        'title' => 'Comeback',
        'body' => 'Registrace zařízení: ' . $fullName,
        'url' => cb_push_url_abs(cb_login_url()),
    ];

    $payload = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    foreach ($devices as $d) {
        $sub = Minishlink\WebPush\Subscription::create([
            'endpoint' => $d['endpoint'],
            'publicKey' => $d['klic_public'],
            'authToken' => $d['klic_auth'],
        ]);

        $report = $webPush->sendOneNotification($sub, $payload);

        $stav = 'ok';
        $httpStatus = null;
        $chyba = null;

        if ($report) {
            try {
                $ok = $report->isSuccess();
                if (!$ok) {
                    $stav = 'fail';
                }

                $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : null;
                if (is_int($code)) {
                    $httpStatus = $code;
                }

                if (!$ok) {
                    $reason = $report->getReason();
                    $chyba = is_string($reason) && $reason !== '' ? $reason : 'Push fail';
                }
            } catch (Throwable $e) {
                $stav = 'fail';
                $chyba = $e->getMessage();
            }
        } else {
            $stav = 'fail';
            $chyba = 'Push: bez reportu';
        }

        cb_push_audit_try_insert(
            $adminUserId,
            (int)$d['id'],
            'first_entry_admin',
            $stav,
            $httpStatus,
            $chyba
        );
    }

    return true;
}

/** Obecne zpravy sdili ulozeni i overeni transportu; volitelny nahled a specialni detail zustavaji zachovany. */
function cb_push_send_admin_info(array $idUsers, string $typ, string $obsah, string $nadpis = 'Admin info',
    string $pozn = '', ?int $idOdeslal = null, string $detailUrl = '', string $notificationBody = ''): array
{
    global $PROSTREDI;
    if (($PROSTREDI??'SERVER')!=='SERVER') return ['ok'=>0,'id_admin_info'=>0,'odeslano'=>0,'predano_adminovi'=>0,'selhalo'=>0];
    require_once __DIR__.'/info_odesilac.php';
    $metadata=json_decode($pozn,true);
    if (!is_array($metadata)) $metadata=$pozn!==''?['poznamka'=>$pozn]:[];
    return cb_info_odeslat($idUsers,trim($typ)!==''?trim($typ):'admin_info',trim($nadpis)!==''?trim($nadpis):'Admin info',
        trim($obsah),$metadata,$idOdeslal!==null&&$idOdeslal>0?$idOdeslal:null,$detailUrl,$notificationBody);
}
