<?php
/* Co-Link: předává známé operace jednotné evidenci; změny členů skupiny uchovává samostatný podrobný audit. */
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/cinnost_napojeni.php';

/** Ověřenou identitu zachytíme před změnami; odhlášení poté smí zneplatnit vlastní zařízení i se záznamem autora. */
function co_cinnost_identita_pred_operaci(): ?CbCinnostIdentita
{
    static $identity=null;
    if ($identity===null && cb_cinnost_napojeni_pripraveno()) $identity=CbCinnostIdentita::zCoLinku();
    return $identity;
}

/** Volá pouze autentizovaná služba po kontrole cíle; čerstvé připojení dodává identitu ověřenou tokenem zařízení. */
function co_cinnost(int $user,string $action,?int $object,array $detail=[],?CbCinnostIdentita $identity=null): void
{
    // Zmena clenu ma vlastni detailni co_audit; bez noveho ciselniku ji nevydavame za nastaveni kanalu.
    if ($action === 'skupina_clenove_zmeneni') return;
    if (!cb_cinnost_napojeni_pripraveno()) return;
    // Připojení má vlastní zápis v co_pripoj, protože příchozí cookie může patřit jinému účtu.
    if ($action==='zarizeni_pripojeno' && $identity===null) return;
    $identity??=co_cinnost_identita_pred_operaci();
    if ($identity->idUser!==$user) throw new RuntimeException('Neshoduje se autor činnosti Co-Linku.');
    $id=match($action){
        'co_link_otevren'=>1,'zarizeni_pripojeno'=>50001,'kanal_vytvoren'=>50002,'kanal_nastaven'=>50003,
        'zprava_smazana'=>50004,'zprava_upravena'=>50005,'nastaveni_zmeneno'=>50006,'ztiseni_zmeneno'=>50007,
        'zprava_odeslana'=>20,'priloha_pripojena'=>50008,'zprava_prectena'=>21,
        'reakce_odebrana'=>50009,'reakce_pridana'=>50010,'konverzace_vytvorena'=>50011,
        'zarizeni_odvolano'=>50012,'zarizeni_odhlaseno'=>50013,'push_povolen'=>50014,
        default=>throw new InvalidArgumentException('Neznámá činnost Co-Linku.')};
    $params=['identita'=>$identity];
    $type=match($action){
        'zarizeni_pripojeno','zarizeni_odvolano','zarizeni_odhlaseno','push_povolen'=>13,
        'zprava_odeslana','zprava_prectena','zprava_smazana','zprava_upravena','reakce_odebrana','reakce_pridana'=>6,
        'priloha_pripojena'=>11,
        'kanal_vytvoren','kanal_nastaven'=>5,
        'ztiseni_zmeneno','konverzace_vytvorena'=>match($detail['typ']??''){'soukroma'=>3,'skupina'=>4,default=>5},
        default=>null};
    if ($action==='priloha_pripojena') $object=(int)($detail['priloha']??0);
    if ($type!==null && $object>0) $params+=['id_cil_typ'=>$type,'cil_id'=>$object];
    cb_cinnost_napojeni_zapsat('co_link',$id,$params);
}
