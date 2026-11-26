<?php
declare(strict_types=1);
/* Ověřuje obnovu důvěry vlastním aktivním push odběrem; podpis, cizí účty a opakování testuje bez DB a push. */
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../lib/prvni_vstup.php', ['cb_lokalni_login_zahaj']);
$checks = 0;

/** Kontroly nikdy nevypisují klíč odběru ani podpis výzvy. */
function odber_over(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

$endpoint = 'https://fcm.googleapis.com/test-vlastniho-odberu';
$secret = str_repeat('x',16);
$challenge = cb_crf_token();
$proof = hash_hmac('sha256', "cb-device-login-v1\0".$challenge."\0".$endpoint, $secret);
db()->devices[70]['endpoint_hash'] = strtoupper(hash('sha256',$endpoint));
db()->devices[70]['klic_auth'] = rtrim(strtr(base64_encode($secret),'+/','-_'),'=');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,$proof,$challenge)===70, 'Vlastní aktivní odběr prokáže zařízení bez cookie.');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),8,$endpoint,$proof,$challenge)===0, 'Podpis jiného účtu nestačí.');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,'',$challenge)===0, 'Samotný endpoint nestačí.');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,str_repeat('a',64),$challenge)===0, 'Podvržený podpis nestačí.');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,$proof,str_repeat('b',64))===0, 'Podpis z jiné session nestačí.');
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint.'/jiny',$proof,$challenge)===0, 'Podpis jiného endpointu nestačí.');
db()->devices[70]['aktivni']=0;
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,$proof,$challenge)===0, 'Odpojený telefon nemůže obnovit důvěru.');
db()->devices[70]['aktivni']=1;
$encoded = db()->devices[70]['klic_auth'];
db()->devices[70]['klic_auth']='neplatny-klic';
odber_over(cb_duveryhodne_zarizeni_odber_id(db(),7,$endpoint,$proof,$challenge)===0, 'Poškozený uložený klíč se odmítne.');
db()->devices[70]['klic_auth']=$encoded;

// Reprodukce starší registrace: prohlížeč vlastní odběr, ale nemá novou cookie v2.
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70,'v1');
cb_lokalni_login_zahaj(db(),db()->users[7],$endpoint,$proof);
odber_over(!empty($_SESSION['login_ok']) && empty($_SESSION['test_push']), 'Vlastní odběr po hesle vstoupí bez QR i bez dalšího potvrzení.');
odber_over(cb_duveryhodne_zarizeni_cookie_id(db(),7)===70, 'Platný podpis obnoví cookie v2.');
$_SESSION=[];
cb_lokalni_login_zahaj(db(),db()->users[7]);
odber_over(!empty($_SESSION['login_ok']) && empty($_SESSION['test_push']), 'Další přihlášení používá obnovenou cookie bez push.');
$_COOKIE=[];$_SESSION=[];
cb_lokalni_login_zahaj(db(),db()->users[7],$endpoint,$proof);
odber_over(empty($_SESSION['login_ok']) && !empty($_SESSION['test_push']), 'Podpis z předchozí session se nepřevezme do nové.');
echo 'OK: '.$checks.' kontrol vlastního odběru a přímého přihlášení, bez DB/SMTP/push.'.PHP_EOL;
