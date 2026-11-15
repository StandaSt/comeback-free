<?php
/* Co-Tým ověřuje externí účet a jednorázové obnovení hesla; výsledek eviduje bez zápisu do registrací IS. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_registrace.php';

/** Omezeni je sdilene mezi sessions; IP ani email se do technicke evidence neukladaji citelne. */
function uk_tym_pokus(mysqli $db,string $email,string $action): void
{
    $ip=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??''));$address=hash('sha256',$email);
    $n=uk_sql($db,'SELECT COUNT(*) n FROM uk_prihlaseni_pokus WHERE vytvoreno>DATE_SUB(NOW(),INTERVAL 15 MINUTE) AND (ip_hash=? OR email_hash=?)',[$ip,$address])->get_result()->fetch_assoc();
    if((int)$n['n']>=15)throw new DomainException('Příliš mnoho pokusů. Zkuste to za 15 minut.');
    uk_sql($db,'INSERT INTO uk_prihlaseni_pokus(ip_hash,email_hash,akce) VALUES(?,?,?)',[$ip,$address,$action]);
}

/** Jednotna chyba neprozradi, zda adresa existuje; IS prihlaseni se zde nikdy nevytvari. */
function uk_tym_prihlasit(mysqli $db,array $d): void
{
    $email=mb_strtolower(trim((string)($d['email']??'')));uk_tym_pokus($db,$email,'login');
    $p=uk_sql($db,'SELECT id,heslo_hash,auth_verze FROM uk_externista WHERE email=? AND aktivni=1',[$email])->get_result()->fetch_assoc();
    $valid=password_verify((string)($d['heslo']??''),$p['heslo_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
    if(!$p||!$valid){cb_zarizeni_udalost($db,'co_tym',(int)($p['id']??0),2,null,'prihlaseni_odmitnuto','Nesprávný e-mail nebo heslo.');throw new DomainException('Nesprávný e-mail nebo heslo.');}
    uk_tym_externi_prihlasit($p,$db);
}

/** Vyzadani resetu ma stejnou odpoved pro existujici i neznamy ucet. */
function uk_tym_reset_pozadat(mysqli $db,string $email): void
{
    $email=mb_strtolower(trim($email));uk_tym_pokus($db,$email,'reset');
    $p=uk_sql($db,'SELECT id FROM uk_externista WHERE email=? AND aktivni=1',[$email])->get_result()->fetch_assoc();
    if(!$p)return;$token=bin2hex(random_bytes(32));
    uk_sql($db,"INSERT INTO uk_token(token_hash,externista,ucel,platnost) VALUES(?,?,'heslo',DATE_ADD(NOW(),INTERVAL 30 MINUTE))",[hash('sha256',$token),(int)$p['id']]);
    uk_tym_mail($email,'Co-Tým — nové heslo',"Nové heslo nastavíte zde:\n".uk_tym_url_abs(['reset'=>$token])."\n\nOdkaz platí 30 minut. Pokud jste o změnu nežádali, zprávu ignorujte.",['user'=>(int)$p['id']]);
}

/** Zmena hesla spotrebuje vsechny reset tokeny a odvola drivejsi prihlaseni externisty. */
function uk_tym_reset_dokoncit(mysqli $db,array $d,string $token): void
{
    $password=(string)($d['heslo']??'');uk_tym_heslo($password);
    if($password!==(string)($d['heslo_znovu']??''))throw new DomainException('Hesla se neshodují.');
    $hash=password_hash($password,PASSWORD_DEFAULT);$db->begin_transaction();
    try{
        $p=uk_sql($db,"SELECT * FROM uk_token WHERE token_hash=? AND ucel='heslo' AND pouzito IS NULL AND platnost>NOW() FOR UPDATE",[hash('sha256',$token)])->get_result()->fetch_assoc();
        if(!$p)throw new DomainException('Odkaz již není platný.');
        uk_sql($db,'UPDATE uk_externista SET heslo_hash=?,auth_verze=auth_verze+1 WHERE id=? AND aktivni=1',[$hash,(int)$p['externista']]);
        uk_sql($db,"UPDATE uk_token SET pouzito=NOW() WHERE externista=? AND ucel='heslo' AND pouzito IS NULL",[(int)$p['externista']]);
        $db->commit();unset($_SESSION['uk_reset'],$_SESSION['uk_externi']);
    }catch(Throwable $e){$db->rollback();throw $e;}
}
