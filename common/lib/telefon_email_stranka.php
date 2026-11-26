<?php
declare(strict_types=1);
/* Zabezpečuje jednoúčelové registrační vstupy; cizí registrovaný telefon odmítne jménem vlastníka ještě před použitím odkazu. */
if(!defined('CB_TELEFON_EMAIL_UCEL') || !defined('CB_TELEFON_EMAIL_VSTUP')){http_response_code(404);exit;}
require_once __DIR__.'/telefon_odeslani_boot.php';
require_once __DIR__.'/ochrana_crf.php';
require_once __DIR__.'/parovani_zarizeni.php';
require_once __DIR__.'/prvni_vstup.php';
header('X-Frame-Options: DENY');header('X-Robots-Tag: noindex, nofollow');
$purpose=CB_TELEFON_EMAIL_UCEL;$change=$purpose==='zmena_telefonu';$profile=$purpose==='profil';
$slot=$change?'cb_vymena_email_odkaz':($profile?'cb_profil_email_odkaz':'cb_registrace_email_odkaz');
$self=cb_root_url('common/lib/'.CB_TELEFON_EMAIL_VSTUP);
$message='';$deadline='';$ready=false;
try{
    if(isset($_GET['t'])){
        $token=is_string($_GET['t'])?$_GET['t']:'';
        if(!cb_login_email_format($token))throw new DomainException('Odkaz není platný.');
        $_SESSION[$slot]=$token;
        header('Location: '.$self,true,303);exit;
    }
    $token=(string)($_SESSION[$slot]??'');
    if(!cb_login_email_format($token) || !cb_telefon_schema(db()))throw new DomainException('Registraci nelze otevřít. Vyžádejte si nový registrační email.');
    $hash=hash('sha256',$token);
    $stmt=db()->prepare('SELECT id_token,id_user,platnost_do,registrace_puvodni_id FROM user_login_email_token WHERE token_hash=? AND ucel=? AND pouzito IS NULL AND zruseno IS NULL AND platnost_do>NOW()');
    $stmt->bind_param('ss',$hash,$purpose);$stmt->execute();$request=$stmt->get_result()->fetch_assoc();$stmt->close();
    // Nainstalovaná ikona uchovává již použitý startovací odkaz; platně rozpoznaný telefon otevře běžné přihlášení.
    if(!$request && cb_duveryhodne_zarizeni_vlastnik(db())>0){header('Location: '.cb_login_url(),true,303);exit;}
    if(!$request || $request['registrace_puvodni_id']===null)throw new DomainException('Odkaz vypršel nebo již neplatí. Vyžádejte si nový registrační email.');
    if(cb_telefon_cizi_vlastnik(db(),(int)$request['id_user']))throw new DomainException(cb_telefon_cizi_zprava(db(),(int)$request['id_user'],true));
    // E-mailová aplikace může odkaz předat jinému prohlížeči; jeho ověření by původnímu prohlížeči nepomohlo.
    if($profile){
        $expectedBrowser=cb_telefon_email_prohlizec(db(),(int)$request['id_user'],(int)$request['id_token']);
        $currentBrowser=cb_prohlizec_aktualni();
        if($expectedBrowser!=='' && $currentBrowser!=='' && $expectedBrowser!==$currentBrowser)
            throw new DomainException('Ověřujete prohlížeč '.$expectedBrowser.', ale tento odkaz se otevřel v prohlížeči '.$currentBrowser.'. Vraťte se do emailu a zkopírujte původní odkaz do prohlížeče '.$expectedBrowser.'. Odkaz zůstává platný.');
    }
    $deadline=(string)$request['platnost_do'];
    // Ikona musí před ověřením e-mailu vést do cílové aplikace; cookie e-mailového prohlížeče nepovažujeme za sdílenou.
    if(isset($_GET['manifest'])){
        header('Content-Type: application/manifest+json');
        echo json_encode(['id'=>cb_root_url(''),'name'=>'IS Comeback','short_name'=>'Comeback','scope'=>cb_root_url(''),
            'start_url'=>$self.'?t='.rawurlencode($token),'display'=>'standalone','icons'=>[['src'=>cb_public_url('img/logo_comeback.png'),'sizes'=>'any','type'=>'image/png']]],JSON_UNESCAPED_SLASHES);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
        if(!cb_crf_platny() || !cb_telefon_je_mobil())throw new DomainException('Otevřete odkaz na telefonu, který chcete registrovat.');
        $vstup=cb_login_email_spotrebuj(db(),$token,$reason,$purpose);
        if(!$vstup)throw new DomainException('Odkaz již není platný. Vyžádejte si nový registrační email.');
        cb_session_forget_auth();
        $_SESSION['cb_parovani_overeno']=['user'=>(int)$vstup['user']['id_user'],'identita'=>cb_login_email_identita($vstup['user']),
            'do'=>(new DateTimeImmutable($deadline,new DateTimeZone('Europe/Prague')))->getTimestamp(),
            'platnost_do'=>$deadline,'zmena_telefonu'=>$change,'pridani_profilu'=>$profile,'nahrazuje_id'=>(int)$vstup['nahrazuje_id']];
        $pair=cb_parovani_priprav(db(),$vstup['user']);
        unset($_SESSION[$slot],$_SESSION['cb_vstup_volba'],$_SESSION['cb_login_email_odeslan']);
        $entry=$change?'mobil_vymena.php':'mobil_registrace.php';
        header('Location: '.cb_public_url('mobil/'.$entry.'?t='.rawurlencode($pair['token'])),true,303);exit;
    }
    $ready=true;
}catch(Throwable $error){
    $message=$error instanceof DomainException?$error->getMessage():'Registraci se nepodařilo připravit. Původní registrace zůstává platná. Zkuste odkaz otevřít znovu.';
}
?>
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="apple-mobile-web-app-capable" content="yes"><title><?= $change?'Změna telefonu':($profile?'Přidání prohlížeče':'Registrace telefonu') ?></title>
<link rel="stylesheet" href="<?= h(cb_public_url('style/modal_alert.css?v='.filemtime(__DIR__.'/../style/modal_alert.css'))) ?>">
<?php if($ready): ?><link rel="manifest" crossorigin="use-credentials" href="<?= h($self.'?manifest=1') ?>"><?php endif; ?></head>
<body class="modal-page"><div class="modal" role="status"><h2><?= $change?'Změna registrovaného telefonu':($profile?'Přidání prohlížeče telefonu':'Registrace mobilního telefonu') ?></h2>
<?php if(!$ready): ?><p><?= h($message) ?></p><a class="modal-btn" href="<?= h(cb_login_url()) ?>">Zpět k přihlášení</a>
<?php else: ?><?php if($profile): ?><p>Otevřete odkaz v prohlížeči, který chcete přidat. Ostatní prohlížeče zůstanou platné.</p><?php endif; ?><p id="phoneInfo">Otevřete tento odkaz na telefonu, který chcete registrovat.</p>
<div id="iphoneInfo" hidden><p>Přidejte Comeback na plochu pomocí nabídky prohlížeče „Přidat na plochu“. Potom jej otevřete z ikony a registrace bude pokračovat.</p></div>
<p>Odkaz platí do <strong><?= h(cb_odkaz_plati_do($deadline)) ?></strong>.</p>
<form method="post" action="<?= h($self) ?>" id="phoneEmail" hidden><input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>"><button class="modal-btn" type="submit"><?= $change?'Změnit mobil':($profile?'Přidat tento prohlížeč':'Registrovat z mobilu') ?></button></form>
<noscript><p>Pro dokončení registrace povolte JavaScript.</p></noscript>
<script>
/* E-mail se ověří až v cílovém mobilním prostředí, bez dalšího potvrzovacího dialogu. */
(function(){var ios=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1),mobile=ios||/Android/.test(navigator.userAgent),standalone=!!navigator.standalone||matchMedia('(display-mode: standalone)').matches;
if(ios&&!standalone){document.getElementById('iphoneInfo').hidden=false;document.getElementById('phoneInfo').hidden=true;return;}
// Odkaz se nespotřebuje v e-mailovém prohlížeči, který neumí potřebná oznámení.
if(mobile&&(!('Notification'in window)||!('serviceWorker'in navigator)||!('PushManager'in window))){document.getElementById('phoneInfo').textContent='Tento prohlížeč nepodporuje potřebná oznámení. Otevřete původní odkaz z emailu v jiném prohlížeči na tomto telefonu.';return;}
if(mobile){document.getElementById('phoneInfo').textContent='Ověřuji email a připravuji registraci…';document.getElementById('phoneEmail').requestSubmit();}})();
</script><?php endif; ?></div></body></html>
