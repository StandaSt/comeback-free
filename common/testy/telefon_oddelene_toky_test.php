<?php
declare(strict_types=1);
/* Ověřovací e-maily i zobrazené adresy patří účtu user.email.
 * Ověřuje oddělení vstupu a registrace, cizí telefon, samostatné e-maily, QR a opakované dokončení; bez skutečné DB/SMTP/push. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/email_login.php');
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');
class CbUserVisibleException extends RuntimeException{}
$checks=0;ob_start();

/** Kontroly porovnávají skutečný stav registrací, nikoli pouze text implementace. */
function telefon_over(bool $ok,string $why): void
{
    global $checks;if(!$ok)throw new RuntimeException($why);$checks++;
}

/** HTTP handler má pouze nahrazené ukončení procesu, aby šlo ověřit jeho výsledek v téže paměti. */
$handler=str_replace(['function cb_telefon_odeslat_pozadavek(', 'exit;'],['function telefon_test_odeslat(', 'return;'],file_get_contents(__DIR__.'/../lib/telefon_vstup.php'));
$temp=tmpfile();fwrite($temp,$handler);auth_test_functions(stream_get_meta_data($temp)['uri'],['telefon_test_odeslat']);fclose($temp);

/** Simuluje skutečné následné vrácení cookie, nikoli pouhé vystavení Set-Cookie. */
function telefon_vrat_cookie(int $device): void
{
    telefon_over(cb_duveryhodne_zarizeni_uloz_cookie(db(),7,$device,'registrace'),'Vydání nové cookie');
    for($i=0;$i<5;$i++){
        $expiry=time()+365*86400-$i;
        $cookie='v3.'.$device.'.'.$expiry.'.'.hash_hmac('sha256','7|'.$device.'|'.$expiry,db()->devices[$device]['overeni_klic']);
        if(hash_equals($_SESSION['cb_zarizeni_potvrzeni']['registrace']['otisk'],hash('sha256',$cookie))){
            $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;break;
        }
    }
    telefon_over(cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,$device,'registrace'),'Vrácená cookie musí skutečně projít ověřovačem');
}

$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 Android';$_SERVER['REQUEST_METHOD']='POST';$_POST=[];
auth_test_reset();$before=db()->devices;
telefon_over(cb_login_email_po_hesle(db(),db()->users[7],'provoz'),'Nerozpoznaný mobil otevře volbu');
telefon_over(db()->mails===[] && db()->mailTokens===[] && empty($_SESSION['login_ok']),'Samotné správné heslo nepošle email ani nepřihlásí');
$html=auth_test_view(__DIR__.'/../modaly/modal_telefon_volba.php');
telefon_over(str_contains($html,'Odeslat přihlašovací odkaz na osoba7@example.invalid') && str_contains($html,'Dokončit ověření tohoto prohlížeče'),'Vlastní neznámý mobil má dvě dohodnuté volby');
telefon_over(str_contains($html,'profil_email_odeslat.php') && str_contains($html,'vymena_email_odeslat.php') && !str_contains($html,'action="/common/lib/registrace_email_odeslat.php"'),'Přidání profilu má vlastní akci vedle výslovné výměny');
telefon_over(db()->devices===$before,'Zobrazení voleb nezmění existující registrace');

foreach(['v2','v3'] as $version){
    auth_test_reset();
    if($version==='v2')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
    else{cb_duveryhodne_zarizeni_uloz_cookie(db(),7,70,'prihlaseni');$expiry=time()+365*86400;$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]='v3.70.'.$expiry.'.'.hash_hmac('sha256','7|70|'.$expiry,db()->devices[70]['overeni_klic']);}
    $before=db()->devices;
    telefon_over(!cb_login_email_po_hesle(db(),db()->users[7],'provoz'),'Platný '.$version.' telefon pokračuje původním přihlášením');
    telefon_over(db()->devices===$before && db()->mails===[],'Původní klíče a registry zůstávají stejné: '.$version);
}

foreach(['parovani','profil','zmena_telefonu'] as $purpose){
    auth_test_reset();$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);$before=db()->devices;
    cb_telefon_volba_priprav(db()->users[7],'provoz');
    $html=auth_test_view(__DIR__.'/../modaly/modal_telefon_volba.php');
    telefon_over(str_contains($html,'registrované zařízení jiného uživatele') && str_contains($html,'Odeslat email'),'Cizí registrovaný telefon má správné vysvětlení');
    telefon_over(!str_contains($html,'Registrovat tento telefon') && !str_contains($html,'vymena_email_odeslat.php') && !str_contains($html,'action="/common/lib/registrace_email_odeslat.php"'),'Cizí telefon nemá registrační možnost');
    $_POST=['cb_crf'=>cb_crf_token(),'email'=>'utocnik@example.invalid','ucel'=>'login'];telefon_test_odeslat($purpose);
    telefon_over(db()->mails===[] && db()->devices===$before && !empty($_SESSION['cb_flash']),'Ani ruční POST nesmí registrovat cizí telefon');
}

auth_test_reset();$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);$before=db()->devices;
cb_telefon_volba_priprav(db()->users[7],'provoz');$_POST=['cb_crf'=>cb_crf_token(),'email'=>'utocnik@example.invalid'];telefon_test_odeslat('login');
telefon_over(count(db()->mails)===1 && db()->mails[0][1]==='osoba7@example.invalid','Cizí telefon smí vyžádat pouze email přihlašovaného účtu');
telefon_over(array_values(db()->mailTokens)[0]['ucel']==='login' && db()->devices===$before,'Přihlašovací odkaz nemění vlastníka telefonu');

auth_test_reset();$row=db()->challenges[str_repeat('a',64)];$before=db()->devices;
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);
$delivery=['uzivatel'=>7,'zarizeni'=>70,'vyzva'=>hash('sha256',$row['token']),'doruceni'=>$row['zarizeni_token_hash'],'do'=>time()+60];
telefon_over(!cb_2fa_rozhodni(db(),$row['token'],'ok',$delivery) && db()->devices===$before,'Ani doručovací tajemství nepovolí potvrzení na cizím registrovaném telefonu');

// Oba registrační účely musí vytvořit vlastní odkaz, přesný termín a skutečně čitelný PNG QR.
foreach(['parovani','profil','zmena_telefonu'] as $purpose){
    auth_test_reset();if($purpose==='parovani')db()->devices[70]['aktivni']=0;
    $before=db()->devices;
    cb_login_email_odeslat(db(),db()->users[7],'provoz',$purpose);
    $mail=db()->mails[0];$stored=array_values(db()->mailTokens)[0];
    $entry=match($purpose){'parovani'=>'registrace_email_vstup.php','profil'=>'profil_email_vstup.php',default=>'vymena_email_vstup.php'};
    telefon_over(str_contains($mail[4],$entry) && !str_contains($mail[3],'registrace nebo výměny'),'Každý email má vlastní účel a vlastní vstup');
    telefon_over(str_contains($mail[3],cb_odkaz_plati_do(date('Y-m-d H:i:s',$stored['platnost_do']))) && !str_contains($mail[3],'15 minut'),'Email ukazuje skutečný termín');
    $png=$mail[5][0]['content'];preg_match('/https:\/\/[^\s]+[?]t=([a-f0-9]{64})/',$mail[4],$match);
    $decoded=(string)(new \chillerlan\QRCode\QRCode())->readFromBlob($png);
    telefon_over(str_starts_with($png,"\x89PNG") && $decoded===$match[0],'Skutečný PNG QR se dekóduje na stejný jednoúčelový odkaz');
    telefon_over(db()->devices===$before,'Vydání emailu nezmění žádnou registraci');
    $tokens=db()->mailTokens;
    telefon_over(cb_login_email_spotrebuj(db(),$match[1],$reason,'login')===null && db()->mailTokens===$tokens,'Přihlašovací handler nespotřebuje registrační odkaz');
    $vstup=cb_login_email_spotrebuj(db(),$match[1],$reason,$purpose);
    telefon_over($vstup!==null && $vstup['nahrazuje_id']===($purpose==='parovani'?0:70),'Ověřený email nese původní ID zachycené při žádosti');
    $_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita(db()->users[7]),'do'=>$stored['platnost_do'],
        'platnost_do'=>$vstup['platnost_do'],'nahrazuje_id'=>$vstup['nahrazuje_id'],'zmena_telefonu'=>$purpose==='zmena_telefonu','pridani_profilu'=>$purpose==='profil'];
    $pair=cb_parovani_priprav(db(),db()->users[7]);
    telefon_over($pair['expirace']===$vstup['platnost_do'],'Párování nesmí prodloužit platnost emailu');
    $proof=$_SESSION['cb_registrace_cil'];unset($_SESSION['cb_registrace_cil']);
    telefon_over(cb_find_pair_token($pair['token'])===null,'Přeposlaný párovací token bez cílového dokladu neprojde');
    $_SESSION['cb_registrace_cil']=$proof;
    $sub=['endpoint'=>'https://fcm.googleapis.com/fcm/send/telefon-test','keys'=>['p256dh'=>rtrim(base64_encode(str_repeat('p',65)),'='),'auth'=>rtrim(base64_encode(str_repeat('a',16)),'=')]];
    $device=cb_pair_complete(db(),$pair['token'],$sub,'Android');$count=count(db()->devices);
    $reordered=['keys'=>array_reverse($sub['keys'],true),'endpoint'=>$sub['endpoint']];
    telefon_over(cb_pair_complete(db(),$pair['token'],$reordered,'Android')===$device && count(db()->devices)===$count,'Ztracená odpověď nevytvoří druhý telefon');
    telefon_over(db()->devices[70]===$before[70],'Původní telefon se při přípravě nezmění');
    $failed=false;try{cb_pair_potvrd(db(),7,$device);}catch(DomainException $e){$failed=true;}
    telefon_over($failed && db()->devices[70]===$before[70],'Bez návratu cookie se nic nepřepne');
    telefon_vrat_cookie($device);
    db()->auditFail=true;$failed=false;try{cb_pair_potvrd(db(),7,$device);}catch(RuntimeException $e){$failed=true;}
    telefon_over($failed && db()->devices[70]===$before[70] && db()->devices[$device]['overeni_stav']==='pripravena','Výpadek historie vrátí celou aktivaci zpět');
    db()->auditFail=false;cb_pair_potvrd(db(),7,$device);
    telefon_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===$device && db()->devices[80]===$before[80],'Nový telefon je potvrzený a cizí registrace je beze změny');
    telefon_over($purpose!=='zmena_telefonu' || (db()->devices[70]['aktivni']===0 && db()->devices[70]['nahrazeno_id']===$device),'Pouze dokončená výměna uzavře přesně původní telefon');
}

auth_test_reset();$before=db()->devices;$failed=false;
try{cb_login_email_odeslat(db(),db()->users[7],'provoz','parovani');}catch(CbUserVisibleException $e){$failed=true;}
telefon_over($failed && db()->mails===[] && db()->devices===$before,'První registrace nesmí ani poslat email účtu s platným telefonem');

// Opakované heslo pouze připomene dříve vyžádaný email a nezmění termín.
auth_test_reset();db()->devices[70]['aktivni']=0;cb_login_email_odeslat(db(),db()->users[7],'provoz','parovani');
$count=count(db()->mails);$tokens=db()->mailTokens;cb_login_email_po_hesle(db(),db()->users[7],'provoz');
telefon_over(count(db()->mails)===$count && db()->mailTokens===$tokens && !empty($_SESSION['cb_login_email_odeslan']),'Opakovaný login pouze připomene původní email');

// Přihlašovací email nesmí rušit souběžný výslovný požadavek výměny.
auth_test_reset();cb_login_email_odeslat(db(),db()->users[7],'provoz','zmena_telefonu');$change=array_values(db()->mailTokens)[0];
cb_login_email_odeslat(db(),db()->users[7],'provoz','login');
telefon_over(db()->mailTokens[$change['token_hash']]['zruseno']===null,'Běžný emailový vstup neruší výměnu telefonu');

// E-mail vyžádaný z QR oznámí čekajícímu PC pouze stav, žádný login ani právo registrace.
auth_test_reset();$before=db()->devices;
cb_login_email_odeslat(db(),db()->users[7],'provoz','zmena_telefonu',1);$tokens=db()->mailTokens;
$sent=cb_telefon_email_z_qr(db(),str_repeat('a',64));
telefon_over(($sent['ucel']??'')==='zmena_telefonu' && $sent['email']==='osoba7@example.invalid','Čekající PC dostane správný účel a skutečnou adresu účtu');
telefon_over(db()->devices===$before && db()->mailTokens===$tokens && empty($_SESSION['login_ok']),'Polling e-mailu nikoho nepřihlašuje ani nemění registrace');
db()->users[7]['email']='zmena@example.invalid';
telefon_over(cb_telefon_email_z_qr(db(),str_repeat('a',64))===null,'Stav starého e-mailu se nepřenese na změněnou identitu');

// Změna původního telefonu mezi žádostí a otevřením emailu nesmí nahradit nově potvrzené zařízení.
auth_test_reset();$before=db()->devices;$_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita(db()->users[7]),'do'=>time()+900,
    'platnost_do'=>date('Y-m-d H:i:s',time()+900),'zmena_telefonu'=>true,'nahrazuje_id'=>69];
$failed=false;try{cb_parovani_priprav(db(),db()->users[7]);}catch(DomainException $e){$failed=true;}
telefon_over($failed&&db()->devices===$before,'Zastaralé oprávnění výměny neodpojí jiný telefon');

// I starý správně podepsaný doklad cizího účtu brání převzetí registrovaného zařízení.
auth_test_reset();$expiry=time()-10;
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]='v2.80.'.$expiry.'.'.cb_duveryhodne_zarizeni_podpis(8,80,$expiry,db()->devices[80]['endpoint_hash']);
telefon_over(cb_telefon_cizi_vlastnik(db(),7),'Prošlá podepsaná cookie nezpřístupní cizí telefon k registraci');

/** Spustí vlastní registrační e-mailový vstup; pouze bootstrap a ukončení procesu nahradí testovacím prostředím. */
function telefon_test_email_vstup(string $purpose): string
{
    $source=file_get_contents(__DIR__.'/../lib/telefon_email_stranka.php');
    $source=preg_replace('~if\(!defined[^\n]+\n~','',$source);
    $source=str_replace(['CB_TELEFON_EMAIL_UCEL','CB_TELEFON_EMAIL_VSTUP'],[var_export($purpose,true),var_export(match($purpose){'parovani'=>'registrace_email_vstup.php','profil'=>'profil_email_vstup.php',default=>'vymena_email_vstup.php'},true)],$source);
    $source=preg_replace('~require(?:_once)?[^;]+;~','',$source);
    $source=preg_replace('~\bexit;~','return;',$source);
    ob_start();try{eval('?>'.$source);return ob_get_contents();}finally{ob_end_clean();}
}

foreach(['parovani','profil','zmena_telefonu'] as $purpose){
    auth_test_reset();if($purpose==='parovani')db()->devices[70]['aktivni']=0;
    cb_login_email_odeslat(db(),db()->users[7],'provoz',$purpose);
    preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);$before=db()->devices;
    $_SESSION[match($purpose){'parovani'=>'cb_registrace_email_odkaz','profil'=>'cb_profil_email_odkaz',default=>'cb_vymena_email_odkaz'}]=$match[1];
    $_POST=['cb_crf'=>cb_crf_token()];$_GET=[];$_SERVER['REQUEST_METHOD']='POST';$_SERVER['HTTP_USER_AGENT']='Android';
    telefon_test_email_vstup($purpose);
    telefon_over(count(db()->pairs)===2 && !empty($_SESSION['cb_parovani_pokus']) && !empty($_SESSION['cb_registrace_cil']),'Skutečný jednoúčelový handler založí jeden cílový pokus: '.$purpose);
    telefon_over(empty($_SESSION['login_ok'])&&empty($_SESSION['cb_auth_ok'])&&db()->devices===$before,'Registrační e-mail nepřihlásí PC ani nezmění původní telefon: '.$purpose);
}

// Již spotřebovaný odkaz v nainstalované ikoně nezablokuje platně registrovaný telefon.
auth_test_reset();cb_login_email_odeslat(db(),db()->users[7],'provoz','zmena_telefonu');
preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);
cb_login_email_spotrebuj(db(),$match[1],$reason,'zmena_telefonu');$before=db()->devices;
$_SESSION['cb_vymena_email_odkaz']=$match[1];$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
$_GET=[];$_SERVER['REQUEST_METHOD']='GET';
telefon_over(telefon_test_email_vstup('zmena_telefonu')==='' && empty($_SESSION['login_ok']) && db()->devices===$before,'Použitá ikona vrátí rozpoznaný telefon do běžného přihlášení bez změny registrace');

if(($argv[1]??'')==='--nahled'){
    $dir=__DIR__.'/../../../data/tmp/telefon_kontrola';if(!is_dir($dir))mkdir($dir,0777,true);
    foreach(['mobil','cizi','pc'] as $view){
        auth_test_reset();$_POST=[];$_SERVER['HTTP_USER_AGENT']=$view==='pc'?'Testovací PC':'Android';
        if($view==='pc')db()->devices[70]['aktivni']=0;
        if($view==='cizi')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);
        cb_telefon_volba_priprav(db()->users[7],'provoz');
        $html=auth_test_view(__DIR__.'/../modaly/modal_telefon_volba.php');
        file_put_contents($dir.'/'.$view.'.html','<!doctype html><html lang="cs"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/common/style/modal_alert.css"><body class="modal-page">'.$html.'</body></html>');
    }
}
ob_end_clean();echo 'OK: '.$checks." kontrol oddělených toků, skutečných QR a zachování registrací; pouze paměť.\n";
