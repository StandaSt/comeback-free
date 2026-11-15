<?php
/* Odevzdani vysledku resitelem neznamena potvrzene uzavreni. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_hotovo(mysqli $db,int $user,array $d): int
{
    $text=uk_text($d,'duvod',4000);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$text){
        if((int)$t['resitel']!==$user||!in_array($t['stav'],['resi','nabidnuto','namitka'],true)||!uk_schopnost($db,$user,'hotovo'))throw new DomainException('Hotovo může označit oprávněný aktuální řešitel.');
        // Dokud nastupce neprijal, puvodni resitel muze praci dokoncit; cekajici nabidka tim konci.
        $pending=array_map('intval',array_column(uk_sql($db,"SELECT prijemce FROM uk_nabidka WHERE zadani=? AND reakce='ceka'",[(int)$t['id']])->get_result()->fetch_all(MYSQLI_ASSOC),'prijemce'));
        uk_sql($db,"UPDATE uk_nabidka SET reakce='uzavrena' WHERE zadani=? AND reakce='ceka'",[(int)$t['id']]);
        uk_sql($db,"UPDATE uk_zadani SET stav=? WHERE id=?",[$t['soukrome']?'uzavreno':'hotovo',(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,'hotovo',$text);
        if(!$t['soukrome'])uk_notifikace($db,(int)$t['id'],array_merge([(int)$t['zadavatel']],$pending),'hotovo:'.$t['id'].':'.$t['verze'],'Úkol čeká na kontrolu',$t['nazev']);
    });
}
