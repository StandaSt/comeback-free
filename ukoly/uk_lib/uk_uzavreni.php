<?php
/* Potvrzeni vysledku nebo vraceni k dopracovani zadavatelem ci opravnenym zastupcem. */
declare(strict_types=1);
require_once __DIR__.'/uk_transakce.php';
function uk_uzavreni(mysqli $db,int $user,array $d): int
{
    $return=($d['akce']??'')==='vratit';$text=uk_text($d,'duvod',4000,$return);
    return uk_transakce($db,$user,$d,static function($t)use($db,$user,$return,$text){
        if($t['stav']!=='hotovo'||!uk_ma_pravo($db,$user,509)||!uk_zastupce($db,$user,(int)$t['zadavatel']))throw new DomainException('Nemůžete potvrdit výsledek tohoto úkolu.');
        uk_sql($db,'UPDATE uk_zadani SET stav=? WHERE id=?',[$return?'resi':'uzavreno',(int)$t['id']]);
        uk_historii_vlozit($db,(int)$t['id'],$user,$return?'vraceno':'uzavreno',$text);
        uk_notifikace($db,(int)$t['id'],[(int)$t['resitel']],'kontrola:'.$t['id'].':'.$t['verze'],$return?'Úkol vrácen k dopracování':'Úkol uzavřen',$t['nazev']);
    });
}
