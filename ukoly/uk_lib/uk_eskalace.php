<?php
/* Nejblizsi obsazeny vyssi level v pusobnosti HR; nad nejvyssim levelem nikoho nevymyslime. */
declare(strict_types=1);
require_once __DIR__.'/uk_zadani_vytvorit.php';
function uk_vyssi_level(mysqli $db,int $user): array
{
    $p=uk_identita($db,$user);if(!$p['level'])return [];
    return uk_vyssi_nez_level($db,(int)$p['level']['id'],$user);
}
// Odmitnuta fronta eskaluje nad osloveny level vedeni, nikoli nad nizsi level autora pozadavku.
function uk_vyssi_nez_level(mysqli $db,int $level,int $scopeUser): array
{
    $l=uk_sql($db,'SELECT poradi FROM uk_level WHERE id=?',[$level])->get_result()->fetch_assoc();if(!$l)return [];
    $levels=uk_sql($db,'SELECT id FROM uk_level WHERE aktivni=1 AND poradi<? ORDER BY poradi DESC',[(int)$l['poradi']])->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($levels as $l){
        $users=array_values(array_filter(uk_clenove_levelu($db,(int)$l['id']),static fn($id)=>uk_pusobnost($db,$id,$scopeUser)));
        if($users)return $users;
    }
    return [];
}
