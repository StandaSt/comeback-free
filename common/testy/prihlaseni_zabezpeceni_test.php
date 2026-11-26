<?php
declare(strict_types=1);
/* Testy bezpečnosti, adresy účtu a odložených poplachů po výsledku přihlášení; vše bez DB, SMTP a push. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');
auth_test_functions(__DIR__.'/../lib/prvni_vstup.php',['cb_lokalni_login_zahaj']);
auth_test_functions(__DIR__.'/../lib/email_login.php');
auth_test_functions(__DIR__.'/../lib/sesn_kontrola.php',['cb_session_validate_after_login']);
// Přejmenování izoluje skutečnou funkci odeslání od bootstrap require; tělo logiky se nemění.
$emailSource=file_get_contents(__DIR__.'/../lib/login_email.php');
$emailSource=str_replace(['function cb_login_email_odeslat(', 'function cb_login_email_spotrebuj('], ['function auth_test_email_odeslat(', 'function auth_test_email_spotrebuj('], $emailSource);
$emailSource=str_replace(['function cb_login_email_po_hesle(', '$email = cb_login_email_odeslat('],['function auth_test_email_po_hesle(', '$email = auth_test_email_odeslat('],$emailSource);
$temp=tmpfile();fwrite($temp,$emailSource);auth_test_functions(stream_get_meta_data($temp)['uri'],['auth_test_email_odeslat','auth_test_email_spotrebuj','auth_test_email_po_hesle']);fclose($temp);
$qrSource=file_get_contents(__DIR__.'/../lib/parovani_zarizeni.php');
$qrSource=str_replace(['function cb_parovani_email_z_vyzvy(', 'cb_login_email_odeslat($db,$user,'],['function auth_test_qr_email(', 'auth_test_email_odeslat($db,$user,'],$qrSource);
$temp=tmpfile();fwrite($temp,$qrSource);auth_test_functions(stream_get_meta_data($temp)['uri'],['auth_test_qr_email']);fclose($temp);
class CbUserVisibleException extends RuntimeException{}
$checks=0;
/** Selhání má pojmenovat bezpečnostní pravidlo, ne vypsat tajný token. */
function over(bool $value,string $name): void{global $checks;if(!$value)throw new RuntimeException('SELHALO: '.$name);$checks++;}
$token=str_repeat('a',64);$secret=str_repeat('b',64);$pairToken=str_repeat('c',64);
over(!cb_2fa_doruceni_platne(db()->challenges[$token],$token),'QR token není tajemství doručení');
over(cb_2fa_doruceni_platne(db()->challenges[$token],$secret),'Tajemství doručené notifikaci je platné');
over(!cb_2fa_rozhodni(db(),$token,'ok',[]),'Samotný QR neschválí přihlášení');
over(db()->challenges[$token]['stav']==='ceka','Cizí telefon nezmění výzvu');
over(!cb_2fa_rozhodni(db(),$token,'ne',[]),'Cizí telefon ani nezamítne výzvu');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70,'v1');
over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===0,'Stará v1 cookie není důkaz');
over(!cb_2fa_rozhodni(db(),$token,'ok',[]),'Stará cookie se nesmí použít k novému schválení');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);
over(cb_duveryhodne_zarizeni_vlastnik(db())===8,'Vlastníka potvrzuje podepsaná registrace');
over(!cb_2fa_rozhodni(db(),$token,'ok',[]),'Telefon jiného účtu neschválí cizí výzvu');
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(count(db()->notices)===1,'Cizí telefon vyvolá oznámení adminovi');
$notice=array_values(db()->notices)[0];
over(str_contains($notice[3],'Testovací osoba 7')&&str_contains($notice[3],'Testovací osoba 8'),'Oznámení uvádí přihlašovaný účet i ověřeného vlastníka');
over(!str_contains(json_encode($notice),$token)&&!str_contains(json_encode($notice),$secret),'Notifikace neobsahuje tajné tokeny');
over($notice[2]==='Cizí telefon při přihlášení'&&str_contains($notice[3],'Použitý telefon:')&&strlen($notice[3])<200,'Skutečně cizí telefon má stručný titulek a obě jména bez dlouhého vysvětlování');
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(count(db()->notices)===1,'Opakované otevření netvoří duplicitní notifikaci');
$_COOKIE=[];cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(count(db()->notices)===1&&is_file(cb_2fa_neoverene_adresar().'/1.json'),'Nerozpoznané otevření se odloží a nevyvolá okamžitý poplach');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
over(cb_2fa_rozhodni(db(),$token,'ok',[]),'Správný registrovaný telefon schválí QR');
over(count(db()->notices)===1&&!is_file(cb_2fa_neoverene_adresar().'/1.json'),'Následné správné schválení zahodí neurčité otevření bez další notifikace');
over(cb_2fa_schvaleni_platne(db(),$token,7),'Polling přijme ověřené schválení');
over(!cb_2fa_schvaleni_platne(db(),$token,8),'Polling jiného účtu nepřevezme schválení');
over(!cb_2fa_rozhodni(db(),$token,'ok',[]),'Výzva se spotřebuje jen jednou');
// Zastaralý snímek z jiného okna nesmí po úspěchu vyvolat nové upozornění.
$oldRow=db()->challenges[$token];$oldRow['stav']='ceka';$_COOKIE=[];$beforeNotices=db()->notices;
cb_2fa_cizi_zarizeni_oznamit(db(),$oldRow);
over(db()->notices===$beforeNotices,'Po schválení se ani ze starého snímku neodesílá upozornění');
db()->devices[70]['aktivni']=0;over(!cb_2fa_schvaleni_platne(db(),$token,7),'Změna zařízení zneplatní rozpracované schválení');
auth_test_reset();
$delivery=['uzivatel'=>7,'zarizeni'=>70,'vyzva'=>hash('sha256',$token),'doruceni'=>hash('sha256',$secret),'do'=>time()+60];
$_SESSION['cb_2fa_doruceni']=$delivery;cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(db()->notices===[],'Platné doručení notifikace nespustí hlášení neověřeného prohlížeče');
$_SESSION=[];$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(db()->notices===[],'Platný registrovaný prohlížeč nespustí hlášení');
$_COOKIE=[];db()->challenges[$token]['zbyva_sec']=0;
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
over(db()->notices===[],'Vypršelá výzva se nehlásí jako nový pokus');
db()->challenges[$token]['zbyva_sec']=60;
over(cb_2fa_rozhodni(db(),$token,'ok',$delivery),'Skutečně doručená notifikace ověří telefon bez staré cookie');
auth_test_reset();$bad=$delivery;$bad['zarizeni']=80;
over(!cb_2fa_rozhodni(db(),$token,'ok',$bad),'Doručení jinému zařízení nestačí');
$bad=$delivery;$bad['do']=time()-1;over(!cb_2fa_rozhodni(db(),$token,'ok',$bad),'Prošlé doručení nestačí');
db()->challenges[$token]['zbyva_sec']=0;over(!cb_2fa_rozhodni(db(),$token,'ok',$delivery),'Prošlá výzva se neschválí');
auth_test_reset();$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
$url=cb_lokalni_login_zahaj(db(),db()->users[7]);
over(!empty($_SESSION['login_ok'])&&!empty($_SESSION['cb_duveryhodne_zarizeni_nacitam']),'Ověřený mobil vstoupí přímo bez QR a dalšího potvrzení');
over(empty($_SESSION['test_push']),'Přímý vstup nevyžaduje další push');
auth_test_reset();cb_lokalni_login_zahaj(db(),db()->users[7],'https://fcm.googleapis.com/cizi');
over(empty($_SESSION['login_ok'])&&!empty($_SESSION['test_push']),'Klientský endpoint sám nedokazuje zařízení');
auth_test_reset();$user=db()->users[7];
over(!cb_parovani_overeno($user),'Heslo samo nepovolí párování');
$_SESSION['cb_parovani_overeno']=['user'=>7,'identita'=>cb_login_email_identita($user),'do'=>time()+900,'platnost_do'=>date('Y-m-d H:i:s',time()+900),'zmena_telefonu'=>true,'nahrazuje_id'=>70];
over(cb_parovani_overeno($user),'Spotřebovaný e-mail povolí vlastní párování');
over(!cb_parovani_overeno(db()->users[8]),'Oprávnění nelze přenést na jiný účet');
$changed=$user;$changed['heslo_hash']='zmena';over(!cb_parovani_overeno($changed),'Změna hesla zruší oprávnění párování');
$r=cb_parovani_priprav(db(),$user);$refresh=cb_parovani_priprav(db(),$user);
over($r['id']===$refresh['id']&&$r['poradi']===$refresh['poradi'],'Refresh zachová číslo i token jednoho pokusu');
$next=cb_parovani_priprav(db(),$user,true);over($next['poradi']===$r['poradi']+1,'Výslovné opakování zvýší číslo právě jednou');
over(!cb_parovani_hlasit(db(),$next['token'],'libovolny tajny text'),'Diagnostika odmítá libovolný text');
over(cb_parovani_hlasit(db(),$next['token'],'zakazano'),'Diagnostika přijímá bezpečný kód');
over(str_contains(cb_parovani_duvod(''),'nebyl zaznamenán'),'Historický neznámý důvod zůstává neznámý');
auth_test_reset();
$sub=['endpoint'=>'https://fcm.googleapis.com/fcm/send/test','keys'=>['p256dh'=>rtrim(strtr(base64_encode(str_repeat('p',65)),'+/','-_'),'='),'auth'=>rtrim(strtr(base64_encode(str_repeat('a',16)),'+/','-_'),'=')]];
$before=db()->devices;$rejected=false;
try{cb_pair_complete(db(),$pairToken,$sub,'Android');}catch(DomainException $e){$rejected=true;}
over($rejected&&db()->devices===$before,'Běžné párování ani starý e-mail nesmí odpojit existující registraci');
db()->pairs[10]['zmena_telefonu']=1;
$new=cb_pair_complete(db(),$pairToken,$sub,'Android');
over(db()->devices[$new]['aktivni']===1&&db()->devices[70]['aktivni']===1,'Pouhé uložení nového telefonu nesmí zrušit původní registraci');
$_SESSION['cb_registrace_prokazana']=['user'=>7,'zarizeni'=>$new,'do'=>time()+60];
cb_pair_potvrd(db(),7,$new);
over(db()->devices[$new]['overeni_stav']==='potvrzena'&&db()->devices[70]['aktivni']===0,'Až ověřený návrat cookie dovolí dokončit výslovnou výměnu');
over(db()->devices[80]['aktivni']===1,'Zařízení jiného účtu se nemění');
over(db()->pairs[10]['id_zarizeni']===$new&&db()->pairs[10]['stav']==='dokonceno','Dokončení je svázané s konkrétním párováním');
$rejected=false;try{cb_pair_complete(db(),$pairToken,$sub,'Android');}catch(DomainException $e){$rejected=true;}over(!$rejected&&db()->pairs[10]['id_zarizeni']===$new,'Opakování ve stejné prokázané session vrátí stejné zařízení bez další registrace');
auth_test_reset();db()->pairConsumedBeforeLock=true;$rejected=false;try{cb_pair_complete(db(),$pairToken,$sub,'Android');}catch(DomainException $e){$rejected=true;}
over($rejected&&db()->devices[70]['aktivni']===1,'Souběžně spotřebovaný token nezruší původní zařízení');
auth_test_reset();db()->users[7]['heslo_hash']='nove';over(cb_find_pair_token($pairToken)===null,'Změna hesla zneplatní vystavený registrační odkaz');
auth_test_reset();db()->pairs[10]['poradi']=null;over(cb_find_pair_token($pairToken)===null,'Předchozí neověřené QR se nepřevede na novou registraci');
$bad=$sub;$bad['endpoint']='https://127.0.0.1/internal';$rejected=false;try{cb_pair_subscription($bad);}catch(DomainException $e){$rejected=true;}over($rejected,'Nepodporovaný endpoint nevede k serverovému požadavku');
auth_test_reset();$_SESSION['login_ok']=1;over(!cb_session_validate_after_login(),'Relace založená starým QR tokem vyžaduje nové přihlášení');
$_SESSION=[];$_POST=[];$_SERVER['HTTP_X_COMEBACK_CRF']='';over(!cb_crf_platny(),'Chybějící ochrana formuláře neprojde');
$_POST['cb_crf']=cb_crf_token();over(cb_crf_platny(),'Vlastní ochrana formuláře projde');
auth_test_reset();db()->devices[70]['aktivni']=0;$user=db()->users[7];$sentHrEmail=auth_test_email_odeslat(db(),$user,'provoz','parovani');
over(count(db()->mails)===1&&db()->mails[0][1]==='osoba7@example.invalid','E-mail jde na user.email, i když HR obsahuje jinou adresu');
// Skutečná šablona načítaná indexem musí ukázat tutéž adresu, kterou dostal transport.
$_SESSION['cb_login_email_odeslan']=['email'=>$sentHrEmail,'ucel'=>'parovani'];
$sentHtml=auth_test_view(__DIR__.'/../modaly/modal_login_email_odeslan.php');
over(str_contains($sentHtml,'<strong>osoba7@example.invalid</strong>')&&!str_contains($sentHtml,'<strong>hr-osoba7@example.invalid</strong>'),'Skutečná odeslaná obrazovka zobrazuje příjemce z účtu');
over(str_contains(db()->mails[0][3],'Odkaz platí do')&&str_contains(db()->mails[0][4],'Odkaz platí do'),'HTML i text e-mailu uvádějí skutečný termín');
over(array_values(db()->mailTokens)[0]['ucel']==='parovani','Účel párování zůstává oddělený od přihlášení');
over(str_contains(implode(' ',db()->queries),'INTERVAL 15 MINUTE'),'Skutečný SQL zápis dává odkazu 15 minut');
preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);$mailToken=$match[1];
$consumed=auth_test_email_spotrebuj(db(),$mailToken,$emailReason,'parovani');over($consumed!==null&&$consumed['ucel']==='parovani','Spotřebování zachová účel a ověřenou identitu');
over(auth_test_email_spotrebuj(db(),$mailToken,$emailReason)===null&&$emailReason==='pouzit','Použitý odkaz se odmítne s přesným důvodem místo hlášky o vypršení');
over(str_contains(cb_login_email_chyba($emailReason),'už byl použit')&&!str_contains(cb_login_email_chyba($emailReason),'vypršel'),'Použití není uživateli vydáváno za vypršení');
over(db()->history[array_key_last(db()->history)]['udalost']==='email_odkaz_odmitnut'&&db()->history[array_key_last(db()->history)]['duvod']==='pouzit','Přesný důvod odmítnutí je v trvalé historii bez tokenu');
foreach(['vyprsel','zrusen'] as $expectedReason){
 auth_test_reset();auth_test_email_odeslat(db(),db()->users[7],'provoz');preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$link);
 $hash=hash('sha256',$link[1]);if($expectedReason==='vyprsel')db()->mailTokens[$hash]['platnost_do']=time()-1;else db()->mailTokens[$hash]['zruseno']='zruseno';
 over(auth_test_email_spotrebuj(db(),$link[1],$emailReason)===null&&$emailReason===$expectedReason,'Skutečné vypršení a zrušení mají odlišný ověřený důvod');
}
auth_test_reset();auth_test_email_odeslat(db(),db()->users[7],'provoz');preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);db()->users[7]['email']='zmena@example.invalid';
over(auth_test_email_spotrebuj(db(),$match[1])===null,'Změna přihlašovací adresy zneplatní e-mailový odkaz');
auth_test_reset();auth_test_email_odeslat(db(),db()->users[7],'provoz');preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);db()->users[7]['hr_email']='nova-hr@example.invalid';
over(auth_test_email_spotrebuj(db(),$match[1])!==null,'Změna HR adresy neovlivní odkaz vydaný na user.email');
// HR kontakt není podmínkou odeslání; staré odkazy pro HR se po přechodu nepřevezmou.
auth_test_reset();unset(db()->users[7]['hr_email']);auth_test_email_odeslat(db(),db()->users[7],'provoz');
over(count(db()->mails)===1&&db()->mails[0][1]==='osoba7@example.invalid','Chybějící HR kontakt neblokuje odeslání na účet');
auth_test_reset();auth_test_email_odeslat(db(),db()->users[7],'provoz');preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$oldLink);
$oldHash=hash('sha256',$oldLink[1]);$oldUser=db()->users[7];
db()->mailTokens[$oldHash]['identita_hash']=hash('sha256','hr-email-v1'."\0".$oldUser['hr_email']."\0".$oldUser['email']."\0".$oldUser['heslo_hash']);
over(auth_test_email_spotrebuj(db(),$oldLink[1],$emailReason)===null&&$emailReason==='identita_zmenena','Dřívější odkaz pro HR vyžaduje nový e-mail');
auth_test_reset();db()->users[7]['email']='';$rejected=false;try{auth_test_email_odeslat(db(),db()->users[7],'provoz');}catch(RuntimeException $e){$rejected=str_contains($e->getMessage(),'přihlašovací e-mail');}
over($rejected&&db()->mails===[]&&db()->mailTokens===[],'Chybějící user.email nesmí přejít na HR adresu ani vydat token');
auth_test_reset();db()->users[7]['email']='neplatna-adresa';$rejected=false;try{auth_test_email_odeslat(db(),db()->users[7],'provoz');}catch(RuntimeException $e){$rejected=true;}
over($rejected&&db()->mails===[],'Neplatný user.email nemá náhradní adresu z HR');
auth_test_reset();$staleUser=db()->users[7];db()->users[7]['email']='nova@example.invalid';$rejected=false;try{auth_test_email_odeslat(db(),$staleUser,'provoz');}catch(RuntimeException $e){$rejected=true;}
over($rejected&&db()->mails===[],'Změna user.email mezi načtením a vydáním odkazu zabrání odeslání');
auth_test_reset();db()->mailFail=true;$rejected=false;try{auth_test_email_odeslat(db(),db()->users[7],'provoz');}catch(RuntimeException $e){$rejected=true;}
over($rejected&&array_values(db()->mailTokens)[0]['zruseno']!==null,'Chyba SMTP zneplatní již připravený odkaz');
auth_test_reset();db()->mailLimited=true;$rejected=false;try{auth_test_email_odeslat(db(),db()->users[7],'provoz');}catch(RuntimeException $e){$rejected=true;}
over($rejected&&db()->mails===[],'Limit odesílání neobejde registrace ani prodloužená platnost');
auth_test_reset();$before=db()->devices;$state=db()->challenges[$token]['stav'];
$email=auth_test_qr_email(db(),db()->challenges[$token],true);
over($email==='osoba7@example.invalid'&&count(db()->mails)===1,'Odmítnutý QR vrací skutečnou cílovou schránku účtu');
over(db()->devices===$before,'Žádost o obnovu z QR neodpojí žádný registrovaný telefon');
over(empty($_SESSION['login_ok'])&&empty($_SESSION['cb_parovani_overeno']),'Žádost o e-mail neposkytne přihlášení ani oprávnění registrace');
over(db()->challenges[$token]['stav']===$state,'Obnova e-mailem sama neschválí původní přihlášení');
auth_test_reset();db()->challenges[$token]['stav']='ne';$rejected=false;try{auth_test_qr_email(db(),db()->challenges[$token]);}catch(RuntimeException $e){$rejected=true;}over($rejected&&db()->mails===[],'Výslovně zrušený QR nelze oživit obnovou');
auth_test_reset();db()->challenges[$token]['obnova_platna']=false;$rejected=false;try{auth_test_qr_email(db(),db()->challenges[$token]);}catch(RuntimeException $e){$rejected=true;}over($rejected,'Příliš starý QR vyžaduje nové ověření hesla');
auth_test_reset();$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);$before=db()->devices;$rejected=false;
try{cb_pair_complete(db(),$pairToken,$sub,'Android');}catch(DomainException $e){$rejected=true;}
over($rejected&&db()->devices===$before,'Ani ověřený registrační odkaz nepřevezme prohlížeč registrovaný jinému vlastníkovi');
auth_test_reset();db()->devices[80]['endpoint_hash']=strtoupper(hash('sha256',$sub['endpoint']));$before=db()->devices;$rejected=false;
try{cb_pair_complete(db(),$pairToken,$sub,'Android');}catch(DomainException $e){$rejected=true;}
over($rejected&&db()->devices===$before,'Cizí aktivní subscription se nepřevezme ani bez cookie');
auth_test_reset();db()->devices[70]['endpoint_hash']=strtoupper(hash('sha256',$sub['endpoint']));
over(!cb_pair_odber_priprav(db(),7,$sub['endpoint']),'Funkční vlastní odběr se neodhlašuje');
db()->devices[70]['aktivni']=0;over(!cb_pair_odber_priprav(db(),7,$sub['endpoint']),'Historický neaktivní záznam nesmí vynutit odhlášení browserového odběru');
// Existence registrace rozhoduje stejně pro všechny účty; nic z toho samo nevytváří plné přihlášení.
foreach([7,8] as $uid){
 auth_test_reset();$devices=db()->devices;
 over(!auth_test_email_po_hesle(db(),db()->users[$uid],'provoz'),'Účet s aktivním telefonem pokračuje do běžného přihlášení');
 over(db()->mails===[]&&db()->devices===$devices,'Existující registraci nenabízíme znovu ani neposíláme párovací e-mail');
 foreach(db()->devices as &$d)if($d['id_user']===$uid)$d['aktivni']=0;unset($d);
 over(auth_test_email_po_hesle(db(),db()->users[$uid],'provoz'),'Bez aktivního telefonu se zobrazí volba bez odeslání');
 over(db()->mailTokens===[]&&db()->mails===[]&&($_SESSION['cb_vstup_volba']['user']??0)===$uid,'Zadání hesla samo neodesílá žádný email');
 over(empty($_SESSION['login_ok'])&&empty($_SESSION['cb_parovani_overeno']),'Nabídka sama neověří telefon ani nepřihlásí');
 $html=auth_test_view(__DIR__.'/../modaly/modal_telefon_volba.php');
 over(str_contains($html,'Neevidujeme u vás registrované zařízení')&&str_contains($html,db()->users[$uid]['email']),'Skutečná obrazovka vysvětluje chybějící registraci a schránku účtu');
}
auth_test_reset();over(auth_test_email_po_hesle(db(),db()->users[7],'provoz',true)&&array_values(db()->mailTokens)[0]['ucel']==='login','Výslovná náhradní volba e-mailu s existujícím zařízením není nová registrace');
// Chybějící registrace nesmí uvěznit náhradní přihlášení v registračním průvodci.
auth_test_reset();foreach(db()->devices as &$device)$device['aktivni']=0;unset($device);$before=db()->devices;
over(auth_test_email_po_hesle(db(),db()->users[7],'provoz',true),'Náhradní vstup odešle e-mail i bez platné registrace telefonu');
over(array_values(db()->mailTokens)[0]['ucel']==='login'&&empty($_SESSION['cb_login_email_odeslan']['bez_zarizeni']),'Výslovné Přihlásit bez mobilu vytvoří přihlašovací odkaz a nevynucuje registraci');
over(db()->devices===$before&&empty($_SESSION['login_ok']),'Náhradní odkaz nemění registrace a před ověřením e-mailu nepřihlásí');
$html=auth_test_view(__DIR__.'/../modaly/modal_login_email_odeslan.php');
over(str_contains($html,'Přihlašovací odkaz')&&!str_contains($html,'proveďte registraci'),'Skutečný výstup náhradního vstupu nevrací uživatele do registrace');
auth_test_reset();$GLOBALS['PROSTREDI']='LOCAL';db()->devices=[];
over(!auth_test_email_po_hesle(db(),db()->users[7],'provoz'),'Lokální vypnutí 2FA zachovává dosavadní přímý tok');$GLOBALS['PROSTREDI']='SERVER';
auth_test_reset();$_SESSION['cb_2fa_token']=$token;$_SESSION['cb_2fa_push_odeslan']=true;
$waitingTemplate=preg_replace('~require_once[^;]+;|\bexit;~','',file_get_contents(__DIR__.'/../modaly/modal_overeni.php'));
ob_start();eval('?>'.$waitingTemplate);$html=ob_get_clean();
over(str_contains($html,'Na vaše registrované zařízení byla odeslána ověřovací notifikace.'),'Skutečná čekací obrazovka potvrzuje odeslanou notifikaci');
$_SESSION['cb_2fa_push_odeslan']=false;ob_start();eval('?>'.$waitingTemplate);$html=ob_get_clean();
over(str_contains($html,'Ověřovací notifikaci se nepodařilo doručit.')&&str_contains($html,'Přihlásit se přes email')&&!str_contains($html,'byla odeslána ověřovací notifikace.'),'Chyba doručení zachová registraci a nabídne běžné přihlášení e-mailem');
// Obnova současného telefonu se nesmí zaměnit za výměnu zařízení ani další registraci.
$_SESSION['wait_spy_info']['typ']='mobil';$_SESSION['cb_2fa_push_odeslan']=true;ob_start();eval('?>'.$waitingTemplate);$html=ob_get_clean();
over(str_contains($html,'svým registrovaným telefonem')&&str_contains($html,'Mám nový telefon'),'Čekací obrazovka vysvětlí obnovu a oddělí výměnu telefonu');
// Reprodukce události 00:25: nejprve nerozpoznané otevření, až potom řádné potvrzení jinou session.
auth_test_reset();$devices=db()->devices;
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);
$queued=file_get_contents(cb_2fa_neoverene_adresar().'/1.json');
over(db()->notices===[]&&!str_contains($queued,$token)&&!str_contains($queued,$secret),'Před výsledkem nevzniká poplach a fronta neukládá přihlašovací tajemství');
$_SESSION=[];$_COOKIE=[];cb_2fa_neoverene_vyrid(db());
over(db()->notices===[]&&is_file(cb_2fa_neoverene_adresar().'/1.json'),'Probíhající výzvu jiná session ponechá bez poplachu');
over(cb_2fa_rozhodni(db(),$token,'ok',$delivery)&&db()->notices===[],'Řádné potvrzení po nerozpoznaném otevření nikdy neodešle poplach');
over((glob(cb_2fa_neoverene_adresar().'/*.json')?:[])===[]&&db()->devices===$devices,'Úspěch uklidí odloženou událost a nemění registrace');
auth_test_reset();cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);db()->challenges[$token]['zbyva_sec']=0;
cb_2fa_neoverene_vyrid(db());$notice=array_values(db()->notices)[0];
over(count(db()->notices)===1&&str_contains($notice[3],'Testovací osoba 7')&&str_contains($notice[3],'vlastník neznámý'),'Nerozpoznaný telefon se po neúspěchu hlásí stručně bez vymyšleného vlastníka');
cb_2fa_neoverene_vyrid(db());over(count(db()->notices)===1&&(glob(cb_2fa_neoverene_adresar().'/*.json')?:[])===[],'Opakované vyhodnocení již neposílá další zprávu');
auth_test_reset();cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);db()->challenges[$token]['stav']='ne';db()->challenges[$token]['nasledny_login']=1;
cb_2fa_neoverene_vyrid(db());over(db()->notices===[]&&(glob(cb_2fa_neoverene_adresar().'/*.json')?:[])===[],'Úspěšný vstup jinou povolenou cestou také potlačí neurčité upozornění');
auth_test_reset();cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);db()->challenges[$token]['stav']='exp';
$lock=fopen(cb_2fa_neoverene_adresar().'/1.json','r+');flock($lock,LOCK_EX);
cb_2fa_neoverene_vyrid(db());over(db()->notices===[],'Souběžný zpracovatel nesmí předběhnout zámek události');flock($lock,LOCK_UN);fclose($lock);
cb_2fa_neoverene_vyrid(db());over(count(db()->notices)===1,'Po uvolnění zámku se ukončená událost vyřídí jednou');
auth_test_reset();$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(8,80);
cb_2fa_cizi_zarizeni_oznamit(db(),db()->challenges[$token]);$_COOKIE=[];cb_2fa_rozhodni(db(),$token,'ok',$delivery);
over(count(db()->notices)===1&&str_contains(array_values(db()->notices)[0][3],'Testovací osoba 8'),'Prokazatelně cizí vlastník se ohlásí i když pak oprávněný uživatel vstup schválí');
echo 'OK: '.$checks.' bezpečnostních kontrol, pouze paměť, bez DB/SMTP/push.'.PHP_EOL;
