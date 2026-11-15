<?php
/* Zadavatel nebo jeho vyssi zastupce odebere ukol a ihned prevezme odpovednost. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_odebrani(mysqli $db,int $user,array $d): int
{
    $reason=uk_text($d,'duvod',4000);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$reason){
        if(!uk_zastupce($db,$user,(int)$t['zadavatel'])||!uk_ma_pravo($db,$user,502)||!uk_schopnost($db,$user,'odebrat')||$t['stav']==='uzavreno')throw new DomainException('Úkol nemůžete odebrat.');
        uk_sql($db,"UPDATE uk_nabidka SET reakce='uzavrena' WHERE zadani=?",[(int)$t['id']]);
        uk_sql($db,"UPDATE uk_zadani SET odpovedny=?,resitel=?,stav='resi' WHERE id=?",[$user,$user,(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,'odebrano',$reason,['predchozi_odpovedny'=>(int)$t['odpovedny'],'odpovedny'=>$user]);
        uk_notifikace($db,(int)$t['id'],[(int)$t['odpovedny']],'odebrani:'.$t['id'].':'.$t['verze'],'Úkol byl odebrán',$t['nazev']);
    });
}
