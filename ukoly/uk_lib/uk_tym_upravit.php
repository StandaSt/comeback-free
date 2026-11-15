<?php
/* Co-Tym: uprava zadani a terminu s kontrolou hranic vsech projektovych ukolu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';

/** Termin projektu nelze zkratit pod termin jeho ukolu; uzivatel musi nejprve srovnat plan. */
function uk_tym_upravit(mysqli $db,array $a,array $d): int
{
    return uk_tym_zmenit($db,$a,$d,static function(array $t,array $c)use($db,$a,$d):void{
        if(!$c['pristup']['plny'])throw new DomainException('Zadání upravuje zadavatel.');
        $title=uk_text($d,'nazev',200);$body=uk_text($d,'popis',20000,false);$reason=uk_text($d,'obsah',4000);
        $due=uk_datum((string)($d['termin']??''),$t['typ']==='projekt');
        if($c['projekt']&&$t['typ']!=='projekt'&&($due===null||$due>$c['projekt']['termin']))throw new DomainException('Úkol musí mít termín nejpozději v termínu projektu.');
        if($t['typ']==='projekt')foreach($c['ukoly'] as $child)if($child['projekt_id']&&$child['termin']>$due)throw new DomainException('Některý úkol má pozdější termín. Nejprve upravte jeho termín.');
        uk_sql($db,'UPDATE uk_zadani SET nazev=?,popis=?,termin=? WHERE id=?',[$title,$body,$due,(int)$t['id']]);
        uk_tym_historie($db,(int)$t['id'],$a,'upraveno',$reason,['nazev'=>$title,'termin'=>$due]);
        uk_tym_oznamit($db,(int)$t['id'],'uprava','tym-uprava:'.$t['id'].':'.((int)$t['verze']+1));
    });
}
