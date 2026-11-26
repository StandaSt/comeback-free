<?php
declare(strict_types=1);
/* Ověřuje více profilů, zachování původních cookies a atomické odvolání všech starých profilů při výměně; bez DB a sítě. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/email_login.php');
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');
class CbUserVisibleException extends RuntimeException{}
$checks=0;ob_start();

/** Kontroluje přístup skutečným ověřovačem cookie a stav obou vlastníků. */
function profil_over(bool $ok,string $message): void
{
    global $checks;if(!$ok)throw new RuntimeException($message);$checks++;
}

/** Každá cílová session představuje samostatný prohlížeč, nikoli společnou cookie více profilů. */
function profil_pokus(string $purpose,string $suffix): array
{
    $_SESSION=[];$_COOKIE=[];
    cb_login_email_odeslat(db(),db()->users[7],'provoz',$purpose);
    $mail=db()->mails[array_key_last(db()->mails)];preg_match('/[?]t=([a-f0-9]{64})/',$mail[4],$match);
    $tokens=db()->mailTokens;
    profil_over(cb_login_email_spotrebuj(db(),$match[1],$reason,$purpose==='profil'?'zmena_telefonu':'profil')===null && db()->mailTokens===$tokens,'Odkaz nelze spotřebovat pro jiný účel.');
    $grant=cb_login_email_spotrebuj(db(),$match[1],$reason,$purpose);
    profil_over($grant!==null,'E-mail správného účelu lze jednorázově ověřit.');
    $_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita(db()->users[7]),'do'=>time()+900,
        'platnost_do'=>$grant['platnost_do'],'nahrazuje_id'=>$grant['nahrazuje_id'],'zmena_telefonu'=>$purpose==='zmena_telefonu','pridani_profilu'=>$purpose==='profil'];
    $pair=cb_parovani_priprav(db(),db()->users[7]);
    $sub=['endpoint'=>'https://fcm.googleapis.com/fcm/send/profil-'.$suffix,
        'keys'=>['p256dh'=>rtrim(base64_encode(str_repeat('p',65)),'='),'auth'=>rtrim(base64_encode(str_repeat('a',16)),'=')]];
    $device=cb_pair_complete(db(),$pair['token'],$sub,'Android');
    return [$device,$pair,$sub];
}

/** Zrekonstruuje vystavenou testovací cookie a potvrdí její skutečný návrat v dalším požadavku. */
function profil_cookie(int $device): string
{
    profil_over(cb_duveryhodne_zarizeni_uloz_cookie(db(),7,$device,'registrace'),'Profilu lze vydat vlastní cookie.');
    $cookie=profil_cookie_vrat($device,'registrace');
    profil_over(cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,$device,'registrace'),'Návrat vlastní cookie musí projít ověřovačem.');
    return $cookie;
}

/** Vrátí přesně vystavenou hodnotu i při přechodu na další sekundu mezi HTTP kroky. */
function profil_cookie_vrat(int $device,string $purpose): string
{
    for($i=0;$i<5;$i++){
        $exp=time()+365*86400-$i;$cookie='v3.'.$device.'.'.$exp.'.'.hash_hmac('sha256','7|'.$device.'|'.$exp,db()->devices[$device]['overeni_klic']);
        if(hash_equals($_SESSION['cb_zarizeni_potvrzeni'][$purpose]['otisk'],hash('sha256',$cookie)))break;
    }
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;
    return $cookie;
}

$_SERVER['HTTP_USER_AGENT']='Android';$_SERVER['REQUEST_METHOD']='POST';
auth_test_reset();$original=db()->devices;$rootCookie=auth_test_cookie(7,70);
[$chrome,$pair,$sub]=profil_pokus('profil','chrome');
profil_over(db()->devices[70]===$original[70] && db()->devices[80]===$original[80],'Příprava profilu nemění žádnou původní registraci ani její klíče.');
profil_over(db()->devices[$chrome]['telefon_id']===70 && db()->pairs[$pair['id']]['pridani_profilu']===1,'Nový profil patří do původního telefonu a má samostatný účel.');
profil_over(cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Připravený profil nezmění kořen telefonu.');
$chromeCookie=profil_cookie($chrome);cb_pair_potvrd(db(),7,$chrome);
profil_over(db()->devices[70]===$original[70] && db()->devices[80]===$original[80],'Dokončené přidání zachová původní řádky bitově stejné.');
profil_over(cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Přidáním se kořen telefonu nemění.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$rootCookie;
profil_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70,'Původní v2 cookie platí i po přidání profilu.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$chromeCookie;
profil_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===$chrome && !cb_login_email_po_hesle(db(),db()->users[7],'provoz'),'Nová v3 cookie umožní přímý login ve vlastním profilu.');
profil_over(!cb_telefon_profily_shodne(db(),7,80,$chrome),'Cizí vlastník se nesmí stát profilem stejného telefonu.');

// Každý profil může potvrdit QR; obnoví se jeho vlastní cookie, nikoli cookie kořenového prohlížeče.
$row=db()->challenges[str_repeat('a',64)];
profil_over(cb_2fa_zarizeni_opravnene($row,$chrome,[]),'QR výzvu původního telefonu může schválit přidaný profil.');
profil_over(cb_2fa_potvrzeni_priprav(db(),$row,[]) && $_SESSION['cb_2fa_potvrzeni_cookie']['zarizeni']===$chrome,'Příprava 2FA zachová identitu schvalujícího profilu.');
profil_cookie_vrat($chrome,'prihlaseni');
profil_over(cb_2fa_potvrzeni_dokonci(db(),$row,[],$reason) && cb_2fa_schvaleni_platne(db(),$row['token'],7),'Návrat cookie dalšího profilu dokončí stejnou výzvu pro PC.');

[$samsung,$secondPair,$secondSub]=profil_pokus('profil','samsung');$samsungCookie=profil_cookie($samsung);cb_pair_potvrd(db(),7,$samsung);
profil_over(cb_telefon_profily_shodne(db(),7,$samsung,$chrome) && cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Tři profily tvoří jeden telefon, bez změny kořene.');
$before=db()->devices;
[$again,$repeatPair]=profil_pokus('profil','samsung');
profil_over($again===$samsung && count(db()->devices)===count($before),'Opětovné ověření téhož odběru nepřidá duplicitní profil.');
profil_cookie($again);cb_pair_potvrd(db(),7,$again);
profil_over(db()->devices===$before && db()->pairs[$repeatPair['id']]['stav']==='dokonceno','Opětovné ověření zachová všechny řádky a dokončí vlastní pokus.');

// Výměna zachová všechny staré profily do ověření nové cookie, včetně případného rollbacku auditu.
$oldCookies=[70=>$rootCookie,$chrome=>$chromeCookie,$samsung=>$samsungCookie];$before=db()->devices;
[$new,$replacement]=profil_pokus('zmena_telefonu','novy-telefon');
foreach($oldCookies as $id=>$cookie){$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;profil_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===$id,'Při přípravě výměny zůstává stará cookie platná.');}
$newCookie=profil_cookie($new);db()->auditFail=true;$failed=false;
try{cb_pair_potvrd(db(),7,$new);}catch(RuntimeException $e){$failed=true;}
profil_over($failed && db()->devices[70]===$before[70] && db()->devices[$chrome]===$before[$chrome] && db()->devices[$samsung]===$before[$samsung],'Selhání historie vrátí celou výměnu a zachová všechny staré profily.');
db()->auditFail=false;cb_pair_potvrd(db(),7,$new);
foreach($oldCookies as $id=>$cookie){$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;profil_over(db()->devices[$id]['aktivni']===0 && cb_duveryhodne_zarizeni_cookie_id(db(),7,$reason,true)===0,'Dokončená výměna zneplatní každou starou cookie včetně její obnovy.');}
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$newCookie;
profil_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===$new && cb_duveryhodne_zarizeni_aktivni_id(db(),7)===$new,'Po výměně zůstane pouze nový telefon.');
profil_over(db()->devices[80]===$original[80],'Výměna se nedotkne cizího účtu.');
profil_over(!cb_2fa_schvaleni_platne(db(),$row['token'],7),'Dříve schválená výzva starým telefonem po výměně neplatí.');

// Odkaz přidání vydaný před výměnou nesmí nový telefon rozšířit starým oprávněním.
$_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita(db()->users[7]),'do'=>time()+900,'platnost_do'=>date('Y-m-d H:i:s',time()+900),'pridani_profilu'=>true,'nahrazuje_id'=>70];
$before=db()->devices;$failed=false;try{cb_parovani_priprav(db(),db()->users[7]);}catch(DomainException $e){$failed=true;}
profil_over($failed && db()->devices===$before,'Zastaralé přidání profilu nemůže obejít dokončenou výměnu.');

// I před spuštěním doplňujícího SQL zůstávají existující registrace a podpisy použitelné.
auth_test_reset();db()->profileSchema=false;$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);$before=db()->devices;
profil_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70 && cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Původní cookie funguje i bez nového schématu.');
$failed=false;try{cb_login_email_odeslat(db(),db()->users[7],'provoz','profil');}catch(CbUserVisibleException $e){$failed=true;}
profil_over($failed && db()->devices===$before && db()->mails===[],'Chybějící migrace odmítne pouze nové přidání bez zásahu do původních registrací.');
ob_end_clean();echo 'OK: '.$checks." kontrol profilů, původních cookies a úplné výměny; pouze paměť.\n";
