<?php
/* Atomicke prijeti jednim prijemcem a zacatek jeho odpovednosti. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_prijeti(mysqli $db,int $user,array $d): int
{
    return uk_transakce($db,$user,$d,static function($t)use($db,$user){
        if(!uk_ma_pravo($db,$user,504)||!in_array($t['stav'],['nabidnuto','namitka','resi'],true))throw new DomainException('Zadání nyní nelze přijmout.');
        $offer=uk_sql($db,'SELECT * FROM uk_nabidka WHERE zadani=? AND prijemce=?',[(int)$t['id'],$user])->get_result()->fetch_assoc();
        if(!$offer||$offer['reakce']!=='ceka')throw new DomainException('Nejste aktuálním příjemcem nabídky.');
        uk_sql($db,"UPDATE uk_nabidka SET reakce=IF(prijemce=?,'prijal','uzavrena') WHERE zadani=?",[$user,(int)$t['id']]);
        uk_sql($db,"UPDATE uk_zadani SET stav='resi',resitel=?,odpovedny=? WHERE id=?",[$user,$user,(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,'prijato','',['predchozi_odpovedny'=>(int)$t['odpovedny'],'novy_odpovedny'=>$user]);
        uk_notifikace($db,(int)$t['id'],[(int)$t['zadavatel'],(int)$t['odpovedny']],'prijeti:'.$t['id'].':'.$t['verze'],'Zadání přijato',$t['nazev']);
    });
}
