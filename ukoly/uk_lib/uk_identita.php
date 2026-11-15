<?php
/* Identita a level podle platne pracovni funkce HR; pristupovy profil uctu zustava oddeleny. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../../common/lib/hr_pracoviste_main.php';
require_once __DIR__.'/../../common/lib/firemni_pristup.php';
require_once __DIR__.'/../../common/db/db_prava.php';
// Nesmichavame id_user s id_person; ani shodna cisla nejsou duvodem k zamene.
function uk_identita(mysqli $db,int $user): array
{
    static $cache; $cache??=new WeakMap();$all=$cache[$db]??[];if(isset($all[$user]))return $all[$user];
    $p=uk_sql($db,'SELECT id_person,id_user,id_firma FROM hr_person WHERE id_user=? AND aktivni=1 AND testovaci=0',[$user])->get_result()->fetch_assoc();
    if(!$p) throw new DomainException('Uživatel nemá aktivní osobu v HR.');
    // Platna funkce ma prednost pred technickym profilem (napr. Spravce IT s uctem Admin).
    // Osobam bez evidovane funkce zachovame skupiny jejich HR profilu; neodhadujeme novou pozici.
    $function=cb_hr_funkce_osoby($db,(int)$p['id_person']);
    $roles=$function!==null?[(int)$function['id_role']]:array_map('intval',array_keys(cb_db_user_role_data($db,(int)$p['id_person'],true)));
    $roles=array_values(array_filter($roles,static fn($id)=>$id>0));
    $p['pracovni_role']=$roles;
    $marks=implode(',',array_fill(0,count($roles),'?'));
    $level=$roles?uk_sql($db,'SELECT l.* FROM uk_level l JOIN uk_level_role r ON r.level_id=l.id JOIN cis_role c ON c.id_role=r.role_id AND c.aktivni=1 WHERE r.role_id IN ('.$marks.') AND l.aktivni=1 ORDER BY l.poradi LIMIT 1',$roles)->get_result()->fetch_assoc():null;
    $p['level']=$level?:null;$all[$user]=$p;$cache[$db]=$all;return $p;
}
// Nepovolena nebo dosud nezavedena prava jsou uzavrena, nikoli automaticky povolena.
function uk_ma_pravo(mysqli $db,int $user,int $right): bool
{
    static $cache; $cache??=new WeakMap();$all=$cache[$db]??[];
    if(!isset($all[$user])){$all[$user]=cb_db_prava_cti($db,$user);$cache[$db]=$all;}
    $rights=$all[$user];
    $granted=isset($rights['prava'][500],$rights['prava'][$right]) && (int)($rights['prava_stav'][500]??0)===1 && (int)($rights['prava_stav'][$right]??0)===1;
    $actions=[501=>'zadat',502=>'upravit',503=>'predat',504=>'prijmout',505=>'pozadat',508=>'kontrolovat',509=>'uzavrit'];
    return $granted&&(!isset($actions[$right])||uk_schopnost($db,$user,$actions[$right]));
}
// Kalendar ma jedinou volbu ve Sprave ukolu; technicka role sama pristup nerozsiruje.
function uk_muze_kalendar(mysqli $db,int $user): bool
{
    return uk_ma_pravo($db,$user,500)&&uk_schopnost($db,$user,'kalendar');
}
// Sprava a vstup nejsou zavisle na obsazeni levelu, pracovni schopnosti ano.
function uk_schopnost(mysqli $db,int $user,string $action): bool
{
    $p=uk_identita($db,$user);if(!$p['level'])return false;
    static $cache;$cache??=new WeakMap();
    if(!isset($cache[$db])){$all=[];foreach(uk_sql($db,'SELECT * FROM uk_level_schopnost')->get_result()->fetch_all(MYSQLI_ASSOC) as $r)$all[$r['level_id'].':'.$r['akce']]=true;$cache[$db]=$all;}
    return isset($cache[$db][$p['level']['id'].':'.$action]);
}
