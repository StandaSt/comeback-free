<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
/* SMTP odesílač vkládá místní QR pomocí CID a eviduje žádost i přijetí/selhání zprávy bez ukládání odkazů, tokenů, hesel nebo těla e-mailu. */
require_once __DIR__.'/zarizeni_historie.php';

/**
 * Odesle e-mail pres SMTP konfiguraci ulozenou v secrets.php.
 */
function cb_mail_send(
    string $profile,
    string $to,
    string $subject,
    string $body,
    string $altBody = '',
    array $attachments = [],
    array $sender = [],
    array $audit = []
): void
{
    $to = trim($to);
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Chybí platný příjemce e-mailu.');
    }
    $auditDb=function_exists('db')?db():db_connect();
    $auditApp=(string)($audit['aplikace']??'is');$auditUser=(int)($audit['user']??0);$auditType=(int)($audit['typ']??1);
    // U ručního odeslání známe ověřeného zadavatele; neověřenou žádost nepřipisujeme příjemci.
    $sessionActor=!empty($_SESSION['login_ok'])&&empty($_SESSION['cb_prebrani_prav'])?(int)($_SESSION['cb_user']['id_user']??0):0;
    $auditActor=array_key_exists('puvodce',$audit)?($audit['puvodce']===null?null:(int)$audit['puvodce']):($sessionActor?:null);
    $auditActorType=isset($audit['puvodce_typ'])?(int)$audit['puvodce_typ']:(!array_key_exists('puvodce',$audit)&&$sessionActor>0?1:null);
    $auditReference=isset($audit['vazba'])?(int)$audit['vazba']:null;
    if($auditUser===0 && $auditApp==='is'){
        // Příjemce přiřadíme jen při jednoznačné shodě evidované adresy; nikoli podle jména nebo podobnosti.
        $stmt=cb_zarizeni_sql($auditDb,'SELECT id_user FROM user WHERE email=? UNION SELECT id_person AS id_user FROM hr_email WHERE email=? AND platny=1 LIMIT 2',[$to,$to]);
        $owners=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
        if(count($owners)===1)$auditUser=(int)$owners[0]['id_user'];
    }
    $auditReason='Příjemce: '.$to.'; účel: '.cb_zarizeni_bezpecny_duvod($subject);
    cb_zarizeni_udalost($auditDb,$auditApp,$auditUser,$auditType,null,'email_zadost',$auditReason,$auditActor,$auditReference,'','',$auditActorType);

    try {
    $secrets = $GLOBALS['SECRETS'] ?? null;
    $cfg = is_array($secrets) ? ($secrets['mail'][$profile] ?? null) : null;
    if (!is_array($cfg)) {
        throw new RuntimeException('Chybí SMTP konfigurace.');
    }

    $autoload = __DIR__ . '/../../../vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Chybí Composer autoload pro odeslání e-mailu.');
    }
    require_once $autoload;

    $mail = new PHPMailer(true);

    try {
        // Nastavi SMTP pripojeni podle konfigurace vybraneho profilu.
        $mail->isSMTP();
        $mail->Host = trim((string)($cfg['host'] ?? ''));
        $mail->Port = (int)($cfg['port'] ?? 0);
        $mail->SMTPAuth = true;
        $mail->Username = trim((string)($cfg['user'] ?? ''));
        $mail->Password = (string)($cfg['pass'] ?? '');
        $mail->SMTPSecure = strtolower(trim((string)($cfg['secure'] ?? 'ssl'))) === 'tls'
            ? PHPMailer::ENCRYPTION_STARTTLS
            : PHPMailer::ENCRYPTION_SMTPS;
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';

        $from = trim((string)($cfg['from'] ?? $mail->Username));
        $fromName = trim((string)($sender['name'] ?? $cfg['from_name'] ?? ''));
        $mail->setFrom($from, $fromName);
        $mail->addAddress($to);

        $replyTo = trim((string)($sender['email'] ?? ''));
        if ($replyTo !== '') {
            if (filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('E-mail odesílatele není platný.');
            }
            $mail->addReplyTo($replyTo, trim((string)($sender['name'] ?? '')));
        }

        // Odesle HTML e-mail, pokud je predana textova alternativa.
        $mail->isHTML($altBody !== '');
        $mail->Subject = $subject;
        $mail->Body = $body;
        if ($altBody !== '') {
            $mail->AltBody = $altBody;
        }

        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $content = $attachment['content'] ?? null;
            $name = trim((string)($attachment['name'] ?? ''));
            $type = trim((string)($attachment['type'] ?? 'application/octet-stream'));
            if (!is_string($content) || $name === '') {
                throw new RuntimeException('E-mailová příloha není platná.');
            }
            // CID obrázek nevyžaduje veřejný soubor ani externí stažení tajného QR.
            $cid=(string)($attachment['cid']??'');
            if($cid!=='')$mail->addStringEmbeddedImage($content,$cid,$name,'base64',$type);
            else $mail->addStringAttachment($content, $name, 'base64', $type);
        }

        $mail->send();
        cb_zarizeni_udalost($auditDb,$auditApp,$auditUser,$auditType,null,'email_smtp_prijat',$auditReason,$auditActor,$auditReference,'','',$auditActorType);
    } catch (PHPMailerException $e) {
        throw new RuntimeException('E-mail se nepodařilo odeslat: ' . $mail->ErrorInfo);
    }
    } catch (Throwable $error) {
        cb_zarizeni_udalost($auditDb,$auditApp,$auditUser,$auditType,null,'email_selhal',$auditReason.'; '.cb_zarizeni_bezpecny_duvod($error->getMessage()),$auditActor,$auditReference,'','',$auditActorType);
        throw $error;
    }
}
