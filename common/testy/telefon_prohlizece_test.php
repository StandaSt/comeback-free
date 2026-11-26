<?php
declare(strict_types=1);
/* Ověřuje pravé názvy prohlížečů, neměnnost registrací a pokyny e-mailu i při otevření v jiném prohlížeči; bez DB/SMTP/sítě. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/email_login.php');
auth_test_functions(__DIR__.'/../lib/prvni_vstup.php',['cb_lokalni_login_zahaj']);
class CbUserVisibleException extends RuntimeException{}
$checks=0;ob_start();
const TEST_SAFARI='Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1';
const TEST_CHROME='Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/157.0.0.0 Mobile Safari/537.36';

/** Každá kontrola porovnává jméno nebo skutečný stav původních registrací, nikoli pouze vzor ve zdroji. */
function browser_over(bool $ok,string $why): void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}

foreach([
    [TEST_SAFARI,'','Safari'],[TEST_CHROME,'','Google Chrome'],
    [str_replace('Chrome/','SamsungBrowser/30 Chrome/',TEST_CHROME),'','Samsung Internet'],
    [TEST_CHROME.' EdgA/130.0','','Microsoft Edge'],[TEST_CHROME.' OPR/110.0','','Opera'],
    [str_replace('Version/18.0','CriOS/157.0',TEST_SAFARI),'','Google Chrome'],
    [str_replace('Version/18.0','FxiOS/135.0',TEST_SAFARI),'','Firefox'],
    [TEST_CHROME,'"Chromium";v="157", "Brave";v="157"','Brave'],
    [str_replace('Android 13','Android 13; wv',TEST_CHROME),'','Android WebView'],
    ['neznámý klient','<script>Safari</script>',''],
] as [$ua,$hints,$expected])browser_over(cb_prohlizec_nazev($ua,$hints)===$expected,'Nesprávné rozlišení '.$expected);

auth_test_reset();$original=db()->devices;
browser_over(cb_telefon_overene_prohlizece(db(),7)===['nazvy'=>[],'nezjistene'=>1],'Historický název se nesmí odhadnout z účtu nebo názvu zařízení.');
$_SERVER['HTTP_USER_AGENT']=TEST_SAFARI;$_COOKIE=[];
cb_telefon_prohlizec_zaznamenej(db(),7,70);
browser_over(db()->history===[] && db()->devices===$original,'Samotný User-Agent bez platné cookie nesmí vytvořit jméno ověřeného profilu.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
cb_lokalni_login_zahaj(db(),db()->users[7]);
browser_over(cb_telefon_overene_prohlizece(db(),7)===['nazvy'=>['Safari'],'nezjistene'=>0],'Původní platná cookie při běžném vstupu doplní skutečný název Safari.');
$count=count(db()->history);cb_telefon_prohlizec_zaznamenej(db(),7,70);
browser_over(count(db()->history)===$count && db()->devices===$original,'Stejný název se neopakuje v historii a všechny původní registrace zůstávají stejné.');
foreach([71=>TEST_CHROME,72=>TEST_SAFARI] as $id=>$ua){
    db()->devices[$id]=array_replace(db()->devices[70],['id'=>$id,'telefon_id'=>70]);
    $_SERVER['HTTP_USER_AGENT']=$ua;$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,$id);
    cb_telefon_prohlizec_zaznamenej(db(),7,$id);
}
browser_over(cb_telefon_overene_prohlizece(db(),7)===['nazvy'=>['Safari','Google Chrome'],'nezjistene'=>0],'Ověřené názvy patří ke konkrétním profilům; dva Safari se zobrazí jen jednou.');
db()->devices[71]['aktivni']=0;
browser_over(cb_telefon_overene_prohlizece(db(),7)['nazvy']===['Safari'],'Ukončený profil se ve jménech ověřených prohlížečů nezobrazí.');
db()->devices[71]['aktivni']=1;$before=db()->devices;
$_COOKIE=[];$_SERVER['HTTP_USER_AGENT']=TEST_CHROME;cb_telefon_volba_priprav(db()->users[7],'provoz');
$html=auth_test_view(__DIR__.'/../modaly/modal_telefon_volba.php');
browser_over(str_contains($html,'Safari, Google Chrome') && str_contains($html,'Dokončit ověření prohlížeče Google Chrome'),'Skutečný modál zobrazuje ověřené názvy a aktuální Google Chrome.');
browser_over(!str_contains($html,'na stejném zařízení') && str_contains($html,'Pokud jde o stejný telefon'),'Shodu fyzického telefonu potvrzuje uživatel; název není hardwarový důkaz.');

// E-mail musí zachovat prohlížeč požadavku i při pozdějším otevření jeho stavu v jiném prohlížeči.
cb_login_email_odeslat(db(),db()->users[7],'provoz','profil',1);
$mail=db()->mails[0];preg_match('/[?]t=([a-f0-9]{64})/',$mail[4],$match);
browser_over(str_contains($mail[2],'Google Chrome') && str_contains($mail[4],'v prohlížeči Google Chrome'),'Předmět i tělo e-mailu pojmenují skutečný cílový prohlížeč.');
$_SERVER['HTTP_USER_AGENT']=TEST_SAFARI;
$sent=cb_telefon_posledni_email(db(),db()->users[7],'profil');
browser_over($sent['prohlizec']==='Google Chrome','Jméno se načte podle konkrétního e-mailu, nikoli podle aktuálního Safari.');
browser_over(cb_telefon_email_z_qr(db(),str_repeat('a',64))['prohlizec']==='Google Chrome','I čekající PC dostane původní jméno prohlížeče z e-mailového požadavku.');
$_SESSION['cb_login_email_odeslan']=$sent;
$html=auth_test_view(__DIR__.'/../modaly/modal_login_email_odeslan.php');
browser_over(str_contains($html,'v prohlížeči Google Chrome') && !str_contains($html,'v prohlížeči Safari') && str_contains($html,'Dosavadní ověřené prohlížeče zůstávají platné'),'Pokyny po odeslání drží Google Chrome i po otevření stránky v Safari.');

/** Spustí skutečnou e-mailovou stránku; izoluje jen bootstrap a ukončení procesu. */
function browser_email_stranka(): string
{
    $source=file_get_contents(__DIR__.'/../lib/telefon_email_stranka.php');
    $source=preg_replace('~if\(!defined[^\n]+\n~','',$source);
    $source=str_replace(['CB_TELEFON_EMAIL_UCEL','CB_TELEFON_EMAIL_VSTUP'],["'profil'","'profil_email_vstup.php'"],$source);
    $source=preg_replace('~require(?:_once)?[^;]+;~','',$source);$source=preg_replace('~\bexit;~','return;',$source);
    ob_start();try{eval('?>'.$source);return ob_get_contents();}finally{ob_end_clean();}
}
$_SESSION['cb_profil_email_odkaz']=$match[1];$_GET=[];$_POST=[];$_SERVER['REQUEST_METHOD']='GET';
$tokens=db()->mailTokens;$pairs=db()->pairs;
$html=browser_email_stranka();
browser_over(str_contains($html,'Google Chrome') && str_contains($html,'Safari') && str_contains($html,'Odkaz zůstává platný.'),'Otevření odkazu v jiném prohlížeči vysvětlí rozdíl i další postup.');
browser_over(db()->mailTokens===$tokens && db()->pairs===$pairs && db()->devices===$before,'Cizí prohlížeč odkaz nespotřebuje, nezačne párování a nezmění registrace.');
$_SERVER['REQUEST_METHOD']='POST';$_POST=['cb_crf'=>cb_crf_token()];browser_email_stranka();
browser_over(db()->mailTokens===$tokens && db()->pairs===$pairs,'Ani ruční POST jiného prohlížeče neověří nesprávný profil.');
$_SERVER['HTTP_USER_AGENT']=TEST_CHROME;browser_email_stranka();
browser_over(!empty($_SESSION['cb_parovani_overeno']['pridani_profilu']) && count(db()->pairs)===count($pairs)+1,'Tentýž odkaz lze dokončit po přenesení do správného prohlížeče.');
browser_over(db()->devices===$before,'Příprava správného profilu neruší ani nepřepisuje žádnou existující registraci.');
foreach([70,71,72] as $id){$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,$id);browser_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===$id,'Původní cookie každého profilu zůstává platná.');}
ob_end_clean();echo 'OK: '.$checks." kontrol názvů prohlížečů, e-mailových pokynů a zachování registrací; pouze paměť.\n";
