<?php
/* Komunikace je soucast nemenne historie a nesmi se ztratit pri predani. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_komentar_pridat(mysqli $db,int $user,array $d): int
{
    $text=uk_text($d,'duvod',10000);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$text){
        uk_historii_vlozit($db,(int)$t['id'],$user,'komentar',$text);
        uk_notifikace($db,(int)$t['id'],array_diff([(int)$t['zadavatel'],(int)$t['odpovedny']],[$user]),'komentar:'.$t['id'].':'.$t['verze'],'Nový komentář',$t['nazev']);
    });
}
