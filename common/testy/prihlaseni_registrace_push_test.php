<?php
declare(strict_types=1);
/* Ověří, že HTTP 410 nemění registraci ani souhlas, zachová rozpoznání a opakovaný e-mail; pouze paměť. */
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/push_odber.php',['cb_push_odber_vyrad_zanikly']);
auth_test_functions(__DIR__.'/../notifikace/notifikace_2fa.php',['cb_push_load_devices']);
auth_test_functions(__DIR__.'/../lib/email_login.php');
// Izolujeme bootstrap, těla skutečných funkcí a SQL zůstávají beze změny.
$source=file_get_contents(__DIR__.'/../lib/login_email.php');
$source=str_replace(['function cb_login_email_odeslat(','function cb_login_email_po_hesle(','$email = cb_login_email_odeslat('],['function odber_test_email(','function odber_test_po_hesle(','$email = odber_test_email('],$source);
$tmp=tmpfile();fwrite($tmp,$source);auth_test_functions(stream_get_meta_data($tmp)['uri'],['odber_test_email','odber_test_po_hesle']);fclose($tmp);
$source=str_replace(['function cb_parovani_http(','cb_login_email_odeslat(db(),'],['function odber_test_http(','odber_test_email(db(),'],file_get_contents(__DIR__.'/../lib/parovani_zarizeni.php'));
$tmp=tmpfile();fwrite($tmp,$source);auth_test_functions(stream_get_meta_data($tmp)['uri'],['odber_test_http']);fclose($tmp);
$checks=0;
/** Výsledek nesmí skrývat změnu registrace nebo rozpoznání telefonu. */
function odber_over(bool $condition,string $message): void {global $checks;if(!$condition)throw new RuntimeException($message);$checks++;}
ob_start();
auth_test_reset();
$endpoint='https://fcm.googleapis.com/fcm/send/pouze-test';
db()->devices[70]['endpoint']=$endpoint;
db()->devices[70]['endpoint_hash']=strtoupper(hash('sha256',$endpoint));
db()->devices[70]['push_platny']=1;
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
odber_over(!cb_push_odber_vyrad_zanikly(db(),7,70,$endpoint,410),'HTTP 410 nesmí nic automaticky rušit.');
odber_over(db()->devices[70]['aktivni']===1,'HTTP 410 nesmí zrušit registraci.');
odber_over(db()->devices[70]['push_platny']===1,'Chyba transportu nesmí odvolat uložené povolení.');
odber_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70,'Podepsaný doklad telefonu musí po 410 zůstat platný.');
odber_over(cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Telefon nesmí zmizet z registrace.');
odber_over(count(cb_push_load_devices(7))===1,'Po chybě se uložený odběr neztratí.');
odber_over(!odber_test_po_hesle(db(),db()->users[7],'provoz'),'Přihlášení po 410 nesmí automaticky spustit registraci e-mailem.');
db()->devices[70]['push_platny']=1;
odber_over(!cb_push_odber_vyrad_zanikly(db(),7,70,$endpoint,503)&&db()->devices[70]['push_platny']===1,'Dočasná chyba nesmí zrušit ani transport.');
odber_over(!cb_push_odber_vyrad_zanikly(db(),7,70,$endpoint.'-stary',410)&&db()->devices[70]['push_platny']===1,'Odpověď starého endpointu nesmí vyřadit obnovený odběr.');

auth_test_reset();
$mail=odber_test_email(db(),db()->users[7],'provoz','login');
$before=db()->mailTokens;$mailCount=count(db()->mails);db()->mailLimited=true;
odber_over(odber_test_email(db(),db()->users[7],'provoz','login')===$mail,'Opakovaný požadavek musí odkázat na dosud platný e-mail stejného účelu.');
odber_over(db()->mailTokens===$before&&count(db()->mails)===$mailCount,'Limit nesmí při opakování rušit původní odkaz ani odesílat další e-mail.');

auth_test_reset();
$_SERVER['REQUEST_METHOD']='POST';
$_SESSION['cb_local_login_user_id']=7;
$_SESSION['cb_2fa_token']=str_repeat('a',64);
$_POST=['cb_action'=>'prihlaseni_email','cb_crf'=>cb_crf_token()];
register_shutdown_function(static function():void {
    odber_over(count(db()->mailTokens)===1,'Přímý náhradní vstup musí vytvořit jeden přihlašovací e-mail.');
    odber_over(array_values(db()->mailTokens)[0]['ucel']==='login','Náhradní přihlášení není registrace ani změna telefonu.');
    odber_over(db()->devices[70]['aktivni']===1,'Náhradní přihlášení musí zachovat telefon.');
    odber_over(($_SESSION['cb_login_email_odeslan']['ucel']??'')==='login','Výsledek musí zobrazit přihlašovací, ne registrační informaci.');
    echo 'OK: '.$GLOBALS['checks']." kontrol registrace a náhradního přihlášení, bez skutečné DB/SMTP/push.\n";
    ob_end_flush();
});
odber_test_http();
