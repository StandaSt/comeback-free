<?php
/* Co-Link: osobní připomínky zpráv oddělené od přečtení, s kontrolou přístupu a dostupnosti ruční migrace. */
declare(strict_types=1);
require_once __DIR__.'/co_konverzace.php';
require_once __DIR__.'/co_transakce.php';
require_once __DIR__.'/../co_db/co_vyrizeni_pripraveno.php';
require_once __DIR__.'/../co_db/co_vyrizeni_id_nacist.php';
require_once __DIR__.'/../co_db/co_vyrizeni_seznam_nacist.php';
require_once __DIR__.'/../co_db/co_vyrizeni_vlozit.php';
require_once __DIR__.'/../co_db/co_vyrizeni_odstranit.php';
require_once __DIR__.'/../co_db/co_zpravu_pro_zmenu_nacist.php';
/** Chybějící tabulka vrací srozumitelnou chybu dříve, než se začne ukládat zpráva. */
function co_vyrizeni_vyzadovat(): void
{
    if(!co_vyrizeni_pripraveno())co_chyba('Osobní připomínky zatím nejsou připravené.',503);
}
/** Stav se obnovuje napříč zařízeními, bez obsahu zpráv a bez změny přečtení. */
function co_vyrizeni_stav(int $user): array
{
    $ready=co_vyrizeni_pripraveno();
    return ['pripraveno'=>$ready,'zpravy'=>$ready?array_map('intval',array_column(co_vyrizeni_id_nacist($user),'id')):[]];
}
/** Označit lze i vlastní zprávu nebo archiv; zamčená zpráva chrání souběh se smazáním. */
function co_vyrizeni_zmenit(int $user,int $id,bool $marked): array
{
    co_vyrizeni_vyzadovat();
    co_transakce(static function() use($user,$id,$marked): void {
        $message=co_zpravu_pro_zmenu_nacist($id)[0]??[];
        if(!$message)co_chyba('Zpráva neexistuje.',404);
        co_konverzace($user,(int)$message['konverzace']);
        if($marked&&$message['smazano']!==null)co_chyba('Smazanou zprávu nelze připomenout.',409);
        if($marked)co_vyrizeni_vlozit($user,$id);
        else co_vyrizeni_odstranit($user,$id);
    });
    return co_vyrizeni_stav($user);
}
