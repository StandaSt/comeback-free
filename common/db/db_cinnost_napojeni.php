<?php
/* Čtecí operace katalogu pro nové modulové adaptéry; při načtení souboru se nic neprovádí. */
declare(strict_types=1);

/** Jedním dotazem vrátí ID skutečně definovaných stránek modulu, bez odvozování ID z názvů. */
function cb_cinnost_db_stranky_modulu(mysqli $db,string $module): array
{
    $s=$db->prepare('SELECT kod,id_stranka FROM cis_cinnost_stranka WHERE modul=? AND aktivni=1');$s->bind_param('s',$module);$s->execute();
    try{$out=[];foreach($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r)$out[$r['kod']]=(int)$r['id_stranka'];return $out;}finally{$s->close();}
}
