<?php
/* Adapter potvrzenych operaci do existujici evidence cinnosti, bez kopirovani obsahu zadani. */
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/cinnost_napojeni.php';
function uk_cinnost(mysqli $db,int $task,int $user,string $action): void
{
    if(!cb_cinnost_napojeni_pripraveno())return;
    if(!empty($_SESSION['login_ok'])&&(int)($_SESSION['cb_user']['id_user']??0)===$user)$identity=CbCinnostIdentita::zIs();
    elseif(function_exists('co_identita')){$identity=CbCinnostIdentita::zCoLinku();if($identity->idUser!==$user)throw new RuntimeException('Nesouhlasí identita činnosti.');}
    else return;
    cb_cinnost_napojeni_zapsat('ukoly',$action==='vytvoreno'?13:12,['identita'=>$identity,'id_cil_typ'=>9,'cil_id'=>$task]);
}
