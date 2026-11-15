<?php
/* Odmitnuti nebo zadost o podklady neukonci ukol a vyzaduje rozhodnuti zadavatele. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_neprijeti(mysqli $db,int $user,array $d): int
{
    $reason=uk_text($d,'duvod',4000);
    $action=($d['akce']??'')==='doplnit_pozadavek'?'podklady':'odmita';
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$reason,$action){
        $o=uk_sql($db,'SELECT * FROM uk_nabidka WHERE zadani=? AND prijemce=?',[(int)$t['id'],$user])->get_result()->fetch_assoc();
        if(!$o||$o['reakce']!=='ceka'||!uk_ma_pravo($db,$user,504))throw new DomainException('Nabídka již není otevřená.');
        uk_sql($db,'UPDATE uk_nabidka SET reakce=?,duvod=? WHERE zadani=? AND prijemce=?',[$action,$reason,(int)$t['id'],$user]);
        $remaining=(int)uk_sql($db,"SELECT COUNT(*) n FROM uk_nabidka WHERE zadani=? AND reakce='ceka'",[(int)$t['id']])->get_result()->fetch_assoc()['n'];
        if($t['fronta_level']!==null&&$remaining===0){
            uk_sql($db,"UPDATE uk_nabidka SET reakce='ceka',precteno=NULL WHERE zadani=?",[(int)$t['id']]);
            uk_sql($db,"UPDATE uk_zadani SET kolo=kolo+1,nabidnuto=NOW() WHERE id=?",[(int)$t['id']]);
            $users=array_map('intval',array_column(uk_sql($db,'SELECT prijemce FROM uk_nabidka WHERE zadani=?',[(int)$t['id']])->get_result()->fetch_all(MYSQLI_ASSOC),'prijemce'));
            uk_notifikace($db,(int)$t['id'],$users,'kolo:'.$t['id'].':'.$t['kolo'],'Požadavek dosud nikdo nepřijal',$t['nazev']);
            require_once __DIR__.'/uk_eskalace.php';
            uk_notifikace($db,(int)$t['id'],uk_vyssi_nez_level($db,(int)$t['fronta_level'],(int)$t['zadavatel']),'odmitli:'.$t['id'].':'.$t['kolo'],'Všichni příjemci odmítli',$t['nazev']);
        }elseif($remaining===0){uk_sql($db,"UPDATE uk_zadani SET stav='namitka' WHERE id=?",[(int)$t['id']]);}
        uk_historii_vlozit($db,(int)$t['id'],$user,$action,$reason);
        uk_notifikace($db,(int)$t['id'],[(int)$t['zadavatel']],'namitka:'.$t['id'].':'.$t['verze'],'Zadání vyžaduje rozhodnutí',$t['nazev']."\n".$reason);
    });
}
