<?php
declare(strict_types=1);
/* Ověřuje skutečný e-mailový vstup a následnou kontrolu Provozu bez sítě, DB a odesílání zpráv.
 * Bootstrap nahrazuje paměťový adaptér; dokončení session simuluje společný testovací pomocník.
 * Zásadní je návaznost tlačítka bez mobilu: vydá pouze přihlašovací e-mail a dokončený login nesmí otevřít párování.
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/email_login.php');
// Stejné funkce bez bootstrap require, aby se nesmísila produkční mysqli vrstva s paměťovým adaptérem.
$emailSource=str_replace(['cb_login_email_odeslat(', 'cb_login_email_spotrebuj(', 'cb_login_email_po_hesle('],
    ['test_email_odeslat(', 'test_email_spotrebuj(', 'test_email_po_hesle('],file_get_contents(__DIR__.'/../lib/login_email.php'));
$temp=tmpfile();fwrite($temp,$emailSource);
auth_test_functions(stream_get_meta_data($temp)['uri'],['test_email_odeslat','test_email_spotrebuj','test_email_po_hesle']);fclose($temp);
class CbUserVisibleException extends RuntimeException {}
function cb_chyba_uzivatel(Throwable $error, array $context): string { return $error->getMessage(); }
$checks=0;
/** Selhání vypíše konkrétní porušené pravidlo bez hodnoty přihlašovacího tokenu. */
function over(bool $ok,string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException('SELHALO: '.$message);
    $checks++;
}
/** Spustí vlastní kód vstupu; vypne jen bootstrap, ukončení procesu a vykreslení modalu označí výstupem. */
function vstup(string $name): string {
    $source=file_get_contents(__DIR__.'/../lib/'.$name.'.php');
    $source=str_replace('cb_login_email_spotrebuj(', 'test_email_spotrebuj(', $source);
    $source=preg_replace_callback('~require_once[^;]+;~',static function(array $match): string {
        return str_contains($match[0],'modal_registrace.php') ? 'echo "TEST_REGISTRACE";' : '';
    },$source);
    $source=preg_replace('~\bexit;~','return;',$source);
    ob_start();
    try { eval('?>'.$source); return ob_get_contents(); }
    finally { ob_end_clean(); }
}
$_SERVER['HTTP_USER_AGENT']='Testovací stolní prohlížeč';
$_SERVER['REQUEST_METHOD']='POST';
foreach (['aktivni','zrusena','zadna'] as $state) {
    auth_test_reset();
    if ($state==='zrusena') db()->devices[70]['aktivni']=0;
    if ($state==='zadna') db()->devices=[];
    $devices=db()->devices;$pairs=db()->pairs;
    // Stejná větev, kterou handler volá po správném hesle pro tlačítko Přihlásit bez mobilu.
    over(test_email_po_hesle(db(),db()->users[7],'provoz',true),'Volba bez mobilu převezme přihlášení: '.$state);
    over(count(db()->mails)===1 && db()->mails[0][2]==='Přihlášení do IS Comeback','Vznikne jediný přihlašovací email: '.$state);
    over(($_SESSION['cb_login_email_odeslan']['ucel']??'')==='login' && empty($_SESSION['cb_parovani_overeno']),'Oznámení má účel login bez registračního oprávnění: '.$state);
    preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);
    $_SESSION['cb_login_email_odkaz']=$match[1];
    $_POST['cb_crf']=cb_crf_token();
    vstup('login_email_vstup');
    over(!empty($_SESSION['login_ok'])&&($_SESSION['cb_auth_policy']??0)===2,'E-mailový vstup dokončí login: '.$state);
    over(empty($_SESSION['cb_parovani_overeno'])&&empty($_SESSION['cb_auth_ok']),'Běžný login nevydá oprávnění párovat: '.$state);
    $queries=count(db()->queries);
    over(vstup('kontrola_registrace')===''&&count(db()->queries)===$queries,'Kontrola Provozu po loginu neotevře registraci ani nečte zařízení: '.$state);
    over(db()->devices===$devices&&db()->pairs===$pairs,'Celý přechod zachová registrace i pokusy: '.$state);
}
// Také rozpracovaná session z dosavadní verze musí po nasazení kontroly projít bez dalšího e-mailu.
$_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita(db()->users[7]),'do'=>time()+1800];
over(vstup('kontrola_registrace')===''&&!empty($_SESSION['login_ok']),'Již dokončený login se starým grantem neuvízne v registraci');
foreach (['parovani','zmena_telefonu'] as $purpose) {
    auth_test_reset();if($purpose==='parovani')db()->devices[70]['aktivni']=0;
    test_email_odeslat(db(),db()->users[7],'provoz',$purpose);
    preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);
    $before=db()->mailTokens;
    over(test_email_spotrebuj(db(),$match[1],$reason,'login')===null&&$reason==='jiny_ucel','Přihlašovací vstup odmítne registrační účel: '.$purpose);
    over(db()->mailTokens===$before&&empty($_SESSION['login_ok']),'Chybný vstup nevyužije odkaz a nepřihlásí: '.$purpose);
    $entry=$purpose==='parovani'?'registrace_email_vstup.php':'vymena_email_vstup.php';
    over(str_contains(db()->mails[0][4],$entry),'Email má vlastní jednoúčelový vstup: '.$purpose);
}
auth_test_reset();$_SERVER['REQUEST_METHOD']='GET';
$_GET['t']=str_repeat('a',64);vstup('login_email_vstup');
over(empty($_SESSION['login_ok'])&&empty($_SESSION['cb_auth_ok'])&&db()->mailTokens===[],'Samotný GET odkaz nepřihlásí ani nespotřebuje');
unset($_GET['t']);$_SERVER['REQUEST_METHOD']='POST';$_POST['cb_crf']='neplatny';
vstup('login_email_vstup');
over(empty($_SESSION['login_ok'])&&empty($_SESSION['cb_auth_ok']),'Neplatný CRF neprojde do přihlášení');
auth_test_reset();over(vstup('kontrola_registrace')===''&&empty($_SESSION['login_ok']),'Anonymní kontrola sama nikoho nepřihlásí');
echo 'OK: '.$checks.' kontrol návaznosti e-mailu a Provozu; pouze paměť, bez DB/SMTP/push.'.PHP_EOL;
