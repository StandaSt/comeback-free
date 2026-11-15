<?php
/* Jednotny navrat formulare bez vystaveni internich chyb nebo volneho redirectu. */
declare(strict_types=1);
function uk_odpoved(string $page,callable $operation): void
{
    $id=(int)($_POST['id']??0);
    try{[$db,$user]=uk_http();$result=$operation($db,$user);if(is_int($result))$id=$result;$_SESSION['uk_flash']=['ok'=>true,'text'=>'Uloženo.'];}
    catch(Throwable $e){
        if(!($e instanceof DomainException))error_log('UKOLY '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
        $_SESSION['uk_flash']=['ok'=>false,'text'=>$e instanceof DomainException?$e->getMessage():'Operaci se nepodařilo uložit. Zkuste obnovit stránku.'];
        if(isset($_POST['nazev']))$_SESSION['uk_formular']=array_intersect_key($_POST,array_flip(['nazev','popis','typ','termin','prijemci','klient_id','soukrome','zacatek','konec']));
    }
    if($page==='detail'&&$id<1)$page='nove_zadani';
    header('Location: '.cb_root_url('index.php?m=ukoly&page='.$page.($page==='detail'?'&id='.$id:'')),true,303);exit;
}

