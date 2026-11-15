<?php
/* Co-Tym: jediny formularovy dispatcher; konkretni operace zustavaji v jednoucelovych knihovnach. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
$id=(int)($_POST['id']??0);$page=['vytvorit'=>'nove','pozvat'=>'lide','prava'=>'lide','nastaveni'=>'nastaveni'][(string)($_POST['akce']??'')]??'';
try{
    [$db,$actor]=uk_tym_http();$action=(string)($_POST['akce']??'');
    if($actor['typ']===1&&($_POST['uk_obal']??'')==='is')define('UK_TYM_V_IS',true);
    switch($action){
        case 'vytvorit':require_once __DIR__.'/../uk_lib/uk_tym_zadani_vytvorit.php';$id=uk_tym_vytvorit($db,$actor,$_POST);break;
        case 'prijmout':case 'postup':case 'komentar':require_once __DIR__.'/../uk_lib/uk_tym_prace.php';uk_tym_prace($db,$actor,$_POST,$action);break;
        case 'predat':require_once __DIR__.'/../uk_lib/uk_tym_predat.php';uk_tym_predat($db,$actor,$_POST);break;
        case 'dokoncit':require_once __DIR__.'/../uk_lib/uk_tym_dokoncit.php';uk_tym_dokoncit($db,$actor,$_POST);break;
        case 'upravit':require_once __DIR__.'/../uk_lib/uk_tym_upravit.php';uk_tym_upravit($db,$actor,$_POST);break;
        case 'priloha':require_once __DIR__.'/../uk_lib/uk_tym_priloha.php';uk_tym_priloha_nahrat($db,$actor,$_POST,$_FILES['priloha']??[]);break;
        case 'pozvat':require_once __DIR__.'/../uk_lib/uk_tym_pozvanka.php';uk_tym_pozvat($db,$actor,$_POST);$page='lide';break;
        case 'prava':require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';uk_tym_externista_prava($db,$actor,$_POST);$page='lide';break;
        case 'nastaveni':require_once __DIR__.'/../uk_lib/uk_tym_sprava.php';uk_tym_nastaveni_ulozit($db,$actor,$_POST);$page='nastaveni';break;
        case 'odhlasit':unset($_SESSION['uk_externi']);$id=0;break;
        default:throw new DomainException('Neplatná akce.');
    }
    $_SESSION['uk_tym_flash']=['ok'=>true,'text'=>'Uloženo.'];
}catch(Throwable $e){
    if(!($e instanceof DomainException))error_log('Co-Tym akce '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
    $_SESSION['uk_tym_flash']=['ok'=>false,'text'=>$e instanceof DomainException?$e->getMessage():'Změnu se nepodařilo uložit. Obnovte stránku.'];
    if(($_POST['akce']??'')==='vytvorit')$_SESSION['uk_tym_form']=array_intersect_key($_POST,array_flip(['nazev','popis','typ','termin','prijemci','projekt_id','klient_id']));
}
header('Location: '.uk_tym_url($id?['id'=>$id]:($page?['page'=>$page]:[])),true,303);
