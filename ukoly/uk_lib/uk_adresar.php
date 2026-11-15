<?php
/* Nabidka osob z aktivniho HR; vyber ucastniku umi poradi prijmeni-jmeno bez zmen ostatnich seznamu. */
declare(strict_types=1);
require_once __DIR__.'/uk_prava.php';
// Poradi zobrazeni i ceske razeni ucastniku pouziva stejny tvar jmena ze spolecne knihovny.
function uk_adresar(mysqli $db,int $user,bool $surnameFirst=false): array
{
    $order=$surnameFirst?'jmeno COLLATE utf8mb4_czech_ci,p.id_person':'jmeno';
    $rows=uk_sql($db,'SELECT p.id_user,p.id_person,'.cb_osoba_jmeno_sql('p.id_person',$surnameFirst).' jmeno FROM hr_person p WHERE p.aktivni=1 AND p.testovaci=0 AND p.id_user IS NOT NULL ORDER BY '.$order)->get_result()->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter($rows,static fn($p)=>(int)$p['id_user']===$user||(uk_ma_pravo($db,(int)$p['id_user'],500)&&uk_pusobnost($db,$user,(int)$p['id_user']))));
}
