<?php
/* Co-Tým vydává jednorázové pozvánky a audituje jejich SMTP odeslání; pozvánka nerozšiřuje oprávnění ani registraci IS. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_auth.php';
require_once __DIR__.'/../../common/lib/mailer.php';

/** Platna pozvanka vyzaduje aktivni firmu; pri registraci se cte znovu pod zamkem. */
function uk_tym_pozvanka_nacist(mysqli $db,string $token,bool $lock=false): ?array
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
    return uk_sql($db,'SELECT p.* FROM uk_pozvanka p JOIN firma f ON f.id_firma=p.firma_id AND f.aktivni=1 AND f.platnost_do IS NULL WHERE p.token_hash=? AND p.pouzito IS NULL AND p.zruseno IS NULL AND p.platnost>NOW()'.($lock?' FOR UPDATE':''),[hash('sha256',$token)])->get_result()->fetch_assoc();
}

/** Pozvat lze pouze do vlastni firmy; zadna prava ani pristup k projektu se pozvankou nededi. */
function uk_tym_pozvat(mysqli $db,array $a,array $d): void
{
    uk_tym_vyzaduj_pravo($a,'zve_lidi');$email=mb_strtolower(trim((string)($d['email']??'')));
    if(strlen($email)>150||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Zadejte platný e-mail.');
    if(uk_sql($db,'SELECT id FROM uk_externista WHERE email=? UNION ALL SELECT id_user FROM user WHERE email=?',[$email,$email])->get_result()->num_rows)throw new DomainException('Tato adresa již má účet. Další registraci nepotřebuje.');
    $recent=uk_sql($db,'SELECT COUNT(*) n FROM uk_pozvanka WHERE pozval_typ=? AND pozval=? AND vytvoreno>DATE_SUB(NOW(),INTERVAL 1 HOUR)',[$a['typ'],$a['id']])->get_result()->fetch_assoc();
    if((int)$recent['n']>=20)throw new DomainException('Další pozvánky lze poslat později.');
    $token=bin2hex(random_bytes(32));
    uk_sql($db,'INSERT INTO uk_pozvanka(email,firma_id,pozval,pozval_typ,token_hash,platnost) VALUES(?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 7 DAY))',[$email,$a['firma_id'],$a['id'],$a['typ'],hash('sha256',$token)]);
    $id=(int)$db->insert_id;
    try{
        uk_tym_mail($email,'Pozvánka do Co-Týmu',"Byli jste pozváni do Co-Týmu. Zaregistrujte se pomocí tohoto odkazu:\n".uk_tym_url_abs(['pozvanka'=>$token])."\n\nPozvánka platí 7 dní. Registrace je určena pro adresu ".$email.'.', ['aplikace'=>'co_tym','user'=>0,'typ'=>2,'puvodce'=>(int)$a['id'],'puvodce_typ'=>(int)$a['typ'],'vazba'=>$id]);
    }catch(Throwable $e){uk_sql($db,'UPDATE uk_pozvanka SET zruseno=NOW() WHERE id=?',[$id]);throw $e;}
}

/** Pouziva existujici SMTP profil; lokalni vyvoj skutecne emaily nikdy nerozesila. */
function uk_tym_mail(string $email,string $title,string $text,array $audit = []): void
{
    if(($GLOBALS['PROSTREDI']??'')!=='SERVER')throw new DomainException('Odesílání e-mailů je dostupné až na serveru.');
    cb_mail_send('hr',$email,$title,$text,'',[],[],array_replace(['aplikace'=>'co_tym','user'=>0,'typ'=>2],$audit));
}
