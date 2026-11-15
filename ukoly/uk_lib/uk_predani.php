<?php
/* Predani resitelem ponecha jeho odpovednost; nove odeslani zadavatelem rozhoduje o prijemci. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_predani(mysqli $db,int $user,array $d): int
{
    $target=(int)($d['prijemce']??0);$reason=uk_text($d,'duvod',4000);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$d,$target,$reason){
        $author=uk_zastupce($db,$user,(int)$t['zadavatel']);
        $solver=(int)$t['resitel']===$user&&$t['stav']==='resi';
        if(in_array($t['stav'],['uzavreno','hotovo'],true)||($t['soukrome']))throw new DomainException('Toto zadání nyní nelze předat.');
        $resend=$author&&uk_sql($db,'SELECT 1 FROM uk_nabidka WHERE zadani=? AND prijemce=?',[(int)$t['id'],$target])->get_result()->num_rows>0;
        $relation=$resend?($t['typ']==='pozadavek'?'pozadat':'zadat'):'predat';
        if(!uk_ma_pravo($db,$user,$resend?502:503)||!($author||$solver)||!uk_ma_pravo($db,$target,504)||!uk_vztah($db,$user,$target,$relation))throw new DomainException('Předání není povolené pravidly levelů nebo působností.');
        if(($t['zdroj_typ']??'')==='email'){
            require_once __DIR__.'/uk_zdroj_email.php';
            if(!uk_email_pristup($db,$target,(int)json_decode($t['zdroj_data'],true)['account']))throw new DomainException('Příjemce nemá přístup ke schránce.');
        }
        if($target===(int)$t['resitel'])throw new DomainException('Tento člověk už úkol řeší.');
        $active=uk_sql($db,"SELECT prijemce FROM uk_nabidka WHERE zadani=? AND reakce<>'uzavrena'",[(int)$t['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
        $sameRecipient=count($active)===1&&(int)$active[0]['prijemce']===$target;
        // Nabidky ponechavame kvuli pristupu k historii, aktivni je pouze nove zvolena osoba.
        uk_sql($db,"UPDATE uk_nabidka SET reakce='uzavrena' WHERE zadani=?",[(int)$t['id']]);
        uk_sql($db,"INSERT INTO uk_nabidka(zadani,prijemce) VALUES(?,?) ON DUPLICATE KEY UPDATE reakce='ceka',precteno=NULL,duvod=NULL",[(int)$t['id'],$target]);
        $responsible=$author?$user:(int)$t['odpovedny'];$sol=$author?null:$t['resitel'];
        $due=array_key_exists('termin',$d)?uk_datum((string)$d['termin'],true):$t['termin'];
        $text=array_key_exists('popis',$d)?uk_text($d,'popis',20000,false):$t['popis'];
        if(!$author&&($due!==$t['termin']||$text!==$t['popis']))throw new DomainException('Zadání a termín mění zadavatel.');
        // Lhuta se resetuje pri zmene prijemce, ne pri pouhem doplneni stejne osobe.
        $offered=$sameRecipient?$t['nabidnuto']:date('Y-m-d H:i:s');
        uk_sql($db,"UPDATE uk_zadani SET stav='nabidnuto',odpovedny=?,resitel=?,termin=?,popis=?,nabidnuto=?,fronta_level=NULL WHERE id=?",[$responsible,$sol,$due,$text,$offered,(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,'predano',$reason,['prijemce'=>$target,'predchozi_odpovedny'=>(int)$t['odpovedny'],'odpovedny'=>$responsible,'predchozi_termin'=>$t['termin'],'termin'=>$due,'predchozi_popis'=>$t['popis'],'popis'=>$text]);
        uk_notifikace($db,(int)$t['id'],[$target,(int)$t['zadavatel']],'predani:'.$t['id'].':'.$t['verze'],'Zadání předáno',$t['nazev']);
    });
}
