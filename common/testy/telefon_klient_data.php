<?php
declare(strict_types=1);
/* Vykreslí skutečnou registrační stránku pro izolovaný test JavaScriptu; bootstrap používá pouze paměť bez mysqli. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
auth_test_functions(__DIR__.'/../mobil/mobil_registrace.php');
if(($argv[1]??'')==='cekani'){
    $_SESSION['cb_2fa_token']=str_repeat('a',64);$_SESSION['cb_2fa_push_odeslan']=true;
    $source=preg_replace('~require_once[^;]+;|\bexit;~','',file_get_contents(__DIR__.'/../modaly/modal_overeni.php'));
    eval('?>'.$source);exit;
}
if(($argv[1]??'')==='email'){
    auth_test_functions(__DIR__.'/../lib/email_login.php');db()->devices[70]['aktivni']=0;
    cb_login_email_odeslat(db(),db()->users[7],'provoz','parovani');
    preg_match('/[?]t=([a-f0-9]{64})/',db()->mails[0][4],$match);
    $_SESSION['cb_registrace_email_odkaz']=$match[1];$_GET=[];$_SERVER['REQUEST_METHOD']='GET';
    define('CB_TELEFON_EMAIL_UCEL','parovani');define('CB_TELEFON_EMAIL_VSTUP','registrace_email_vstup.php');
    $source=preg_replace('~require(?:_once)?[^;]+;~','',file_get_contents(__DIR__.'/../lib/telefon_email_stranka.php'));
    eval('?>'.$source);exit;
}
$_GET=['t'=>str_repeat('c',64)];$_SERVER['REQUEST_METHOD']='GET';
$source=file_get_contents(__DIR__.'/../mobil/mobil_registrace.php');
eval(substr($source,strpos($source,'$token=is_string($_GET')));
