<?php
/* Upravy zadani zachovaji historii; vlastni soukrome zaznamy ridi nastaveni kalendare. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_zadani_upravit(mysqli $db,int $user,array $d): int
{
    $title=uk_text($d,'nazev',200);$text=uk_text($d,'popis',20000,false);$reason=uk_text($d,'duvod',4000);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$d,$title,$text,$reason){
        $allowed=$t['soukrome']?uk_muze_kalendar($db,$user):uk_ma_pravo($db,$user,502);
        if(!uk_zastupce($db,$user,(int)$t['zadavatel'])||!$allowed||$t['stav']==='uzavreno')throw new DomainException('Zadání nemůžete upravit.');
        $due=uk_datum((string)($d['termin']??''),!$t['soukrome']);
        uk_sql($db,'UPDATE uk_zadani SET nazev=?,popis=?,termin=? WHERE id=?',[$title,$text,$due,(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,'upraveno',$reason,['puvodni_nazev'=>$t['nazev'],'nazev'=>$title,'puvodni_popis'=>$t['popis'],'popis'=>$text,'predchozi_termin'=>$t['termin'],'termin'=>$due]);
        uk_notifikace($db,(int)$t['id'],[(int)$t['odpovedny']],'uprava:'.$t['id'].':'.$t['verze'],'Změna zadání nebo termínu',$title);
    });
}
