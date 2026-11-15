<?php
/* Co-Tým registruje externistu jen z pozvánky na stejný e-mail a audituje vytvoření; registrace telefonu IS se neúčastní. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_pozvanka.php';
require_once __DIR__.'/uk_stavy.php';

/** Heslo neorezavame; minimalni delka a rozumny limit chrani ucet i narocne hashovani. */
function uk_tym_heslo(string $password): void
{
    if(mb_strlen($password)<12||strlen($password)>72)throw new DomainException('Heslo musí mít nejméně 12 znaků a nejvýše 72 bajtů.');
}

/** Token a shoda emailu se overuji uvnitr transakce, kterou nelze dvakrat spotrebovat. */
function uk_tym_registrovat(mysqli $db,array $d,string $token): void
{
    $name=uk_text($d,'jmeno',160);$password=(string)($d['heslo']??'');uk_tym_heslo($password);
    if($password!==(string)($d['heslo_znovu']??''))throw new DomainException('Hesla se neshodují.');
    $hash=password_hash($password,PASSWORD_DEFAULT);$db->begin_transaction();
    try{
        $p=uk_tym_pozvanka_nacist($db,$token,true);
        if(!$p||mb_strtolower(trim((string)($d['email']??'')))!==mb_strtolower($p['email']))throw new DomainException('Pozvánka není platná nebo nesouhlasí e-mail.');
        if(uk_sql($db,'SELECT id_user FROM user WHERE email=?',[$p['email']])->get_result()->num_rows)throw new DomainException('Použijte svůj existující účet IS.');
        uk_sql($db,'INSERT INTO uk_externista(firma_id,email,jmeno,heslo_hash,overeno) VALUES(?,?,?,?,NOW())',[(int)$p['firma_id'],$p['email'],$name,$hash]);
        $id=(int)$db->insert_id;
        uk_sql($db,'UPDATE uk_pozvanka SET pouzito=NOW() WHERE id=?',[(int)$p['id']]);
        cb_zarizeni_udalost($db,'co_tym',$id,2,null,'externi_ucet_vytvoren','Příjemce pozvánky: '.$p['email'],$id,(int)$p['id']);
        $db->commit();unset($_SESSION['uk_pozvanka']);uk_tym_externi_prihlasit(['id'=>$id,'auth_verze'=>1],$db);
    }catch(Throwable $e){$db->rollback();throw $e;}
}
