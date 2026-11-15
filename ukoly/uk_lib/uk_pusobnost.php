<?php
/* Pracovni pusobnost z HR oblasti a MAIN; pristupove role neobchazeji pracovni zarazeni. */
declare(strict_types=1);
require_once __DIR__.'/uk_identita.php';
function uk_pusobnost(mysqli $db,int $viewer,int $target): bool
{
    if($viewer===$target)return true;
    try{$v=uk_identita($db,$viewer); $t=uk_identita($db,$target);}catch(DomainException){return false;}
    if(!in_array((int)$t['id_firma'],cb_firemni_pristup_firmy($db,$viewer),true))return false;
    // Manazer pokryva sve aktualni oblasti, ostatni osoby pouze sve MAIN, nikoli vypomoc.
    $branches=static function(array $person)use($db): array {
        $id=(int)$person['id_person'];
        $function=cb_hr_funkce_osoby($db,$id);
        if(($function['zarazeni']??'')!=='manazerske')return cb_hr_main_ids($db,$id);
        $places=cb_hr_mista_sql();
        return array_map('intval',array_column(uk_sql($db,'SELECT DISTINCT t.id_pob FROM '.$places.' t WHERE t.id_person=? AND '.cb_hr_ucinne_sql('t'),[$id])->get_result()->fetch_all(MYSQLI_ASSOC),'id_pob'));
    };
    return (bool)array_intersect($branches($v),$branches($t));
}
