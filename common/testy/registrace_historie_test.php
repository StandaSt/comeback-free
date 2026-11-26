<?php
declare(strict_types=1);
/* Regresní průchod neměnnou registrací, historií, verzemi odběrů a obnovou cookie; bez skutečné DB, SMTP nebo push. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');
auth_test_functions(__DIR__.'/../lib/prvni_vstup.php',['cb_lokalni_login_zahaj']);
auth_test_functions(__DIR__.'/../notifikace/notifikace_2fa.php',['cb_push_audit_try_insert','cb_push_priprava_ok']);
auth_test_functions(__DIR__.'/../lib/push_odber.php',['cb_push_odber_vyrad_zanikly']);
ob_start();$checks=0;
/** Výsledek se hodnotí podle stavu identity a historie, ne podle počtu volaných pomocných funkcí. */
function historie_over(bool $ok,string $message): void {global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
/** Skutečný v3 podpis simuluje obsah cookie vrácený až dalším požadavkem prohlížeče. */
function historie_cookie(int $user,int $device,int $expiry): string
{return 'v3.'.$device.'.'.$expiry.'.'.hash_hmac('sha256',$user.'|'.$device.'|'.$expiry,db()->devices[$device]['overeni_klic']);}
/** Vyhledá skutečně vydanou cookie podle otisku serverového čekání, aniž obchází ověřovač. */
function historie_vrat_cookie(int $user,int $device,string $purpose): string
{
    for($i=0;$i<5;$i++){
        $value=historie_cookie($user,$device,time()+365*86400-$i);
        if(hash_equals($_SESSION['cb_zarizeni_potvrzeni'][$purpose]['otisk'],hash('sha256',$value)))return $value;
    }
    throw new RuntimeException('Cookie nebyla vystavena.');
}
auth_test_reset();$devices=db()->devices;
historie_over(!cb_push_priprava_ok(7,'2fa_login')&&db()->devices===$devices&&str_contains(db()->history[0]['duvod'],'VAPID'),'I chybějící konfigurace má známý důvod v historii bez změny telefonu.');
foreach([404,410,429,500,503,null] as $status){
    cb_push_audit_try_insert(7,70,'2fa_login','fail',$status,'Poskytovatel odmítl https://example.invalid/'.str_repeat('a',64));
    cb_push_odber_vyrad_zanikly(db(),7,70,'https://fcm.googleapis.com/test',$status);
    historie_over(db()->devices===$devices,'Žádná chyba transportu nesmí změnit registraci, její klíč ani souhlas.');
    $last=db()->history[array_key_last(db()->history)];
    historie_over($last['udalost']==='push_selhal'&&$last['puvodce']===null,'Selhání má trvalou historii; příjemce není původcem systémové chyby.');
    historie_over(!str_contains($last['duvod'],'https://')&&!str_contains($last['duvod'],str_repeat('a',64)),'Do auditu nesmí uniknout token ani endpoint.');
}
// Platný podpis prošlého dokladu spolu se správným heslem obnoví pouze stále platnou registraci.
foreach(['v2','v3'] as $version){
    auth_test_reset();$expiry=time()-86400;
    $cookie=$version==='v2'?'v2.70.'.$expiry.'.'.cb_duveryhodne_zarizeni_podpis(7,70,$expiry,db()->devices[70]['endpoint_hash']):historie_cookie(7,70,$expiry);
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;$before=db()->devices;
    historie_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===0,'Prošlá cookie sama není běžným platným dokladem.');
    cb_lokalni_login_zahaj(db(),db()->users[7]);
    historie_over(!empty($_SESSION['login_ok'])&&db()->devices===$before,'Po správném hesle lze obnovit podepsanou cookie bez změny registrace.');
    historie_over(count(array_filter(db()->history,static fn($r)=>$r['udalost']==='cookie_obnova_vydana'))===1,'Obnova starého dokladu musí být dohledatelná.');
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=historie_vrat_cookie(7,70,'prihlaseni');
    historie_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70,'Nový doklad se ověří skutečným v3 podpisem.');
}
foreach(['v1','podvrzeny','zruseny','cizi'] as $variant){
    auth_test_reset();$cookie=auth_test_cookie(7,70);
    if($variant==='v1')$cookie=auth_test_cookie(7,70,'v1');
    if($variant==='podvrzeny')$cookie=substr($cookie,0,-1).(str_ends_with($cookie,'0')?'1':'0');
    if($variant==='zruseny')db()->devices[70]['aktivni']=0;
    if($variant==='cizi')$cookie=auth_test_cookie(8,80);
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=$cookie;$before=db()->devices;
    cb_lokalni_login_zahaj(db(),db()->users[7]);
    historie_over(empty($_SESSION['login_ok'])&&db()->devices===$before,'Starý neověřený formát, podvrh, cizí nebo zrušená registrace se nesmí obnovit.');
    historie_over(count(array_filter(db()->history,static fn($r)=>$r['udalost']==='cookie_obnova_vydana'))===0,'Neoprávněný doklad nesmí získat novou cookie.');
}
auth_test_reset();$expiry=time()+86400;$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=historie_cookie(7,70,$expiry);
db()->devices[70]['endpoint_hash']=str_repeat('F',64);
historie_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70,'Identita v3 je nezávislá na push endpointu.');
// Nový odběr aplikace má novou verzi; shodné ID v jiné aplikaci nesmí změnit registraci IS.
auth_test_reset();$before=db()->devices;
$sub=['endpoint'=>'https://fcm.googleapis.com/fcm/send/test','keys'=>['p256dh'=>str_repeat('p',87),'auth'=>str_repeat('a',22)]];
foreach(['is','co_link','co_tym'] as $app){
    db()->begin_transaction();$first=cb_zarizeni_push_uloz(db(),$app,7,1,70,$sub);db()->commit();
    db()->begin_transaction();$same=cb_zarizeni_push_uloz(db(),$app,7,1,70,$sub);db()->commit();
    historie_over($first===$same,'Opakované načtení stejného odběru netvoří falešnou novou verzi.');
    $next=$sub;$next['endpoint'].='/nova';
    db()->begin_transaction();$second=cb_zarizeni_push_uloz(db(),$app,7,1,70,$next);db()->commit();
    historie_over($first!==$second&&db()->subscriptions[$first]['stav']==='nahrazeny','Nový odběr nesmí přepsat původní endpoint či klíče.');
    historie_over(db()->subscriptions[$first]['endpoint']===$sub['endpoint']&&db()->devices===$before,'Historie odběru i všechny registrace zůstanou zachované.');
    cb_zarizeni_opravneni(db(),$app,7,1,70,'granted');cb_zarizeni_opravneni(db(),$app,7,1,70,'denied');
    historie_over(db()->devices===$before,'Zákaz oznámení v prohlížeči nesmí odvolat registraci.');
}
// Uložení nového telefonu a skutečný návrat cookie jsou dvě odlišné fáze.
auth_test_reset();db()->pairs[10]['zmena_telefonu']=1;
$validSub=['endpoint'=>$sub['endpoint'],'keys'=>['p256dh'=>rtrim(strtr(base64_encode(str_repeat('p',65)),'+/','-_'),'='),'auth'=>rtrim(strtr(base64_encode(str_repeat('a',16)),'+/','-_'),'=')]];
$new=cb_pair_complete(db(),str_repeat('c',64),$validSub,'Android');
historie_over(db()->devices[70]['aktivni']===1&&cb_duveryhodne_zarizeni_aktivni_id(db(),7)===70,'Původní telefon zůstane použitelný po pouhém uložení nového.');
$rejected=false;try{cb_pair_potvrd(db(),7,$new);}catch(DomainException $e){$rejected=true;}
historie_over($rejected&&db()->devices[70]['aktivni']===1,'Bez skutečného návratu cookie nelze telefon vyměnit.');
historie_over(cb_duveryhodne_zarizeni_uloz_cookie(db(),7,$new,'registrace'),'Nový telefon může připravit vlastní doklad.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=historie_vrat_cookie(7,$new,'registrace');
historie_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===0,'Připravený, ale nepotvrzený telefon nesmí otevřít běžné přihlášení.');
historie_over(cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,$new,'registrace'),'Až vrácená cookie vytvoří jednorázový důkaz dokončení.');
db()->auditFail=true;$failed=false;
try{cb_pair_potvrd(db(),7,$new);}catch(RuntimeException $e){$failed=true;}
historie_over($failed&&db()->devices[70]['aktivni']===1&&db()->devices[$new]['overeni_stav']==='pripravena','Selhání historie vrátí celou výměnu zpět; původní telefon zůstane aktivní.');
db()->auditFail=false;cb_pair_potvrd(db(),7,$new);
historie_over(db()->devices[70]['aktivni']===0&&db()->devices[$new]['overeni_stav']==='potvrzena','Dokončená výslovná výměna vytvoří nové potvrzené ID.');
historie_over(db()->devices[70]['nahrazeno_id']===$new&&db()->devices[70]['zrusil_user']===7,'Ukončení má původce a vazbu na nový záznam.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
historie_over(cb_duveryhodne_zarizeni_cookie_id(db(),7,$reason,true)===0,'Ani podepsaná stará cookie nesmí oživit zrušenou registraci.');
auth_test_reset();$before=db()->devices;db()->pairs[10]['zmena_telefonu']=1;db()->auditFail=true;$failed=false;
try{cb_pair_complete(db(),str_repeat('c',64),$validSub,'Android');}catch(RuntimeException $e){$failed=true;}
historie_over($failed&&db()->devices===$before&&db()->subscriptions===[],'Výpadek auditu nesmí zanechat částečnou registraci nebo ztratit starou.');
// Dva souběžné pokusy nesmějí po sobě odvolat mezitím nově potvrzený telefon.
foreach([false,true] as $change){
    auth_test_reset();if(!$change)db()->devices[70]['aktivni']=0;
    db()->pairs[10]['zmena_telefonu']=$change?1:0;db()->pairs[10]['nahrazuje_id']=$change?70:0;
    db()->pairs[11]=array_replace(db()->pairs[10],['id'=>11,'token_hash'=>hash('sha256',str_repeat('e',64))]);
    $first=cb_pair_complete(db(),str_repeat('c',64),$validSub,'Android');
    $_SESSION['cb_registrace_cil']['pokus']=hash('sha256',str_repeat('e',64));
    $second=cb_pair_complete(db(),str_repeat('e',64),$validSub,'Android');
    foreach([$first,$second] as $index=>$device){
        if($change && $index===1){
            historie_over(!cb_duveryhodne_zarizeni_uloz_cookie(db(),7,$device,'registrace') && db()->devices[$device]['aktivni']===0,'Dokončená výměna zruší i druhý rozpracovaný starý profil.');
            continue;
        }
        cb_duveryhodne_zarizeni_uloz_cookie(db(),7,$device,'registrace');
        $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=historie_vrat_cookie(7,$device,'registrace');
        cb_duveryhodne_zarizeni_potvrd_cookie(db(),7,$device,'registrace');
        if($index===0)cb_pair_potvrd(db(),7,$device);
        else{$rejected=false;try{cb_pair_potvrd(db(),7,$device);}catch(DomainException $error){$rejected=true;}
            historie_over($rejected&&db()->devices[$first]['aktivni']===1&&db()->devices[$second]['overeni_stav']==='pripravena','Druhý souběžný pokus nesmí nahradit ani přidat již jinak potvrzený telefon.');}
    }
    historie_over(db()->devices[70]['aktivni']===0,'Historický ukončený záznam se při souběhu nikdy neoživí.');
}
ob_end_clean();echo 'OK: '.$checks." kontrol úplné historie a zachování registrací, pouze paměť.\n";
