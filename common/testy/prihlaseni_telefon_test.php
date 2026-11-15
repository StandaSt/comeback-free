<?php
declare(strict_types=1);
/* Ověřuje obnovu nezávislé cookie v3, odmítnuté uložení a další přihlášení; pouze fiktivní DB bez sítě. */
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/prvni_vstup.php',['cb_lokalni_login_zahaj']);
ob_start(); // Hlavičky cookie musí jít vydat i po předchozích kontrolách CLI.
$checks=0;
/** Kontrola popisuje pozorované chování, nikdy nevypisuje hodnoty cookie nebo tokenů. */
function telefon_over(bool $condition,string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
/** Nasimuluje až další HTTP požadavek s cookie přesně odpovídající vydanému otisku. */
function telefon_vrat_cookie(int $user,int $device,string $purpose): string
{
    $expiry=time()+365*24*60*60;
    // Přechod sekundy mezi vydáním a kontrolou smí změnit pouze hledaný čas, nikdy bezpečnostní kontrolu.
    for($i=0;$i<=3;$i++){
        $stamp=$expiry-$i;
        $value='v3.'.$device.'.'.$stamp.'.'.hash_hmac('sha256',$user.'|'.$device.'|'.$stamp,db()->devices[$device]['overeni_klic']);
        if(hash_equals($_SESSION['cb_zarizeni_potvrzeni'][$purpose]['otisk'],hash('sha256',$value)))return $value;
    }
    throw new RuntimeException('Test nedohledal právě vydanou fiktivní cookie.');
}

foreach([7=>70,8=>80] as $user=>$device)foreach(['stara','chybi'] as $variant){
    auth_test_reset();$token=str_repeat('a',64);
    db()->challenges[$token]['id_user']=$user;db()->challenges[$token]['id_zarizeni']=$device;
    $row=db()->challenges[$token];$delivery=['uzivatel'=>$user,'zarizeni'=>$device,'vyzva'=>hash('sha256',$token),
        'doruceni'=>$row['zarizeni_token_hash'],'do'=>time()+120];
    if($variant==='stara')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie($user,$device,'v1');
    $before=db()->devices;$cookies=$_COOKIE;
    telefon_over(cb_2fa_potvrzeni_priprav(db(),$row,$delivery),'Ověřený telefon připraví obnovu rozpoznání');
    telefon_over($_COOKIE===$cookies,'Server nesmí předstírat cookie, kterou prohlížeč zatím nevrátil');
    telefon_over(db()->challenges[$token]['stav']==='ceka','Polling ještě nesmí vidět schválení');
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=telefon_vrat_cookie($user,$device,'prihlaseni');
    telefon_over(cb_2fa_potvrzeni_dokonci(db(),$row,$delivery),'Skutečný návrat cookie dokončí schválení');
    telefon_over(cb_2fa_schvaleni_platne(db(),$token,$user),'Schválení je platné pro původní přihlášení');
    telefon_over(!cb_2fa_potvrzeni_dokonci(db(),$row,$delivery),'Dokončení nelze zopakovat');
    telefon_over(db()->devices===$before,'Obnova nezaloží ani nenahradí žádnou registraci');
    $_SESSION=[];$queries=count(db()->queries);
    $target=cb_lokalni_login_zahaj(db(),db()->users[$user]);
    telefon_over($target==='/'&&!empty($_SESSION['login_ok']),'Další přihlášení rozpozná telefon přímo');
    telefon_over(empty($_SESSION['test_push'])&&count(db()->challenges)===1,'Další přihlášení nezakládá QR ani další push');
}

foreach(['chybi','stara','cizi','zrusena','expirace','jina_vyzva'] as $variant){
    auth_test_reset();$token=str_repeat('a',64);$row=db()->challenges[$token];
    $delivery=['uzivatel'=>7,'zarizeni'=>70,'vyzva'=>hash('sha256',$token),'doruceni'=>$row['zarizeni_token_hash'],'do'=>time()+120];
    telefon_over(cb_2fa_potvrzeni_priprav(db(),$row,$delivery),'Výchozí doručení je oprávněné');
    $cookie=telefon_vrat_cookie(7,70,'prihlaseni');
    if($variant!=='chybi')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;
    if($variant==='stara')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70,'v1');
    if($variant==='cizi')$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);
    if($variant==='zrusena')db()->devices[70]['aktivni']=0;
    if($variant==='expirace')$_SESSION['cb_2fa_potvrzeni_cookie']['do']=time()-1;
    if($variant==='jina_vyzva')$row['token']=str_repeat('c',64);
    telefon_over(!cb_2fa_potvrzeni_dokonci(db(),$row,$delivery),'Chybějící nebo cizí důkaz nesmí schválit přihlášení: '.$variant);
    telefon_over(db()->challenges[$token]['stav']==='ceka','Neúspěšné uložení nezůstane skrytým úspěchem');
}
auth_test_reset();$row=db()->challenges[str_repeat('a',64)];
telefon_over(!cb_2fa_potvrzeni_priprav(db(),$row,[]),'Samotné QR nebo stará cookie nevydá novou důvěru');
telefon_over(!isset($_SESSION['cb_zarizeni_potvrzeni']['prihlaseni']),'Bez ověření nevznikne potvrzovací stav');

auth_test_reset();$before=db()->devices;
telefon_over(cb_duveryhodne_zarizeni_uloz_cookie(db(),7,70,'registrace'),'Registrace používá stejný kontrolovaný postup');
$value=telefon_vrat_cookie(7,70,'registrace');
telefon_over(!cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,70,'prihlaseni'),'Potvrzení registrace nelze zaměnit za schválení přihlášení');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$value;
telefon_over(cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,70,'registrace'),'Registrace uspěje až s vrácenou cookie');
telefon_over(db()->devices===$before,'Potvrzení nemění vlastníka ani aktivitu zařízení');
ob_end_clean();
echo 'OK: '.$checks.' kontrol návratu rozpoznání a dalšího přihlášení, bez skutečné DB/SMTP/push.'.PHP_EOL;
