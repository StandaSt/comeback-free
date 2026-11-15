<?php
/* Autorizace puvodniho kalendare; pracovni zadani po migraci vzdy overuje objektovy pristup Co-Tymu. */
declare(strict_types=1);
require_once __DIR__.'/uk_pusobnost.php';
require_once __DIR__.'/../uk_db/uk_ukol_nacist.php';
// Level pouze vymezuje vztah; cil musi zaroven patrit do povolene pusobnosti.
function uk_vztah(mysqli $db,int $user,int $target,string $action): bool
{
    $v=uk_identita($db,$user); $t=uk_identita($db,$target);
    if(!$v['level']||!$t['level']||!uk_pusobnost($db,$user,$target))return false;
    static $cache; $cache??=new WeakMap();
    if(!isset($cache[$db])){$rules=[];foreach(uk_sql($db,'SELECT * FROM uk_pravidlo')->get_result()->fetch_all(MYSQLI_ASSOC) as $r)$rules[$r['zdroj'].':'.$r['cil'].':'.$r['akce']]=true;$cache[$db]=$rules;}
    return isset($cache[$db][$v['level']['id'].':'.$t['level']['id'].':'.$action]);
}
function uk_zastupce(mysqli $db,int $user,int $author): bool
{
    if($user===$author)return true;
    try{$v=uk_identita($db,$user);$a=uk_identita($db,$author);}catch(DomainException){return false;}
    return $v['level']&&$a['level']&&(int)$v['level']['poradi']<(int)$a['level']['poradi']&&uk_ma_pravo($db,$user,508)&&uk_vztah($db,$user,$author,'kontrolovat');
}
// Historicky ucastnik ma cely kontext; soukrome zaznamy zustavaji pouze autorovi.
function uk_muze_videt(mysqli $db,int $user,array $task): bool
{
    require_once __DIR__.'/uk_tym_schema.php';
    if(uk_tym_schema($db)){
        require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';
        $a=uk_tym_osoba($db,1,$user);if(!$a)return false;
        try{uk_tym_kontext($db,(int)$task['id'],$a);return true;}catch(DomainException){return false;}
    }
    if(!uk_ma_pravo($db,$user,500))return false;
    if((int)$task['soukrome']===1)return (int)$task['zadavatel']===$user;
    if(($task['zdroj_typ']??'')==='email'){
        require_once __DIR__.'/uk_zdroj_email.php';
        if(!uk_email_pristup($db,$user,(int)(json_decode($task['zdroj_data'],true)['account']??0)))return false;
    }
    if(in_array($user,[(int)$task['zadavatel'],(int)$task['odpovedny'],(int)$task['resitel']],true))return true;
    if(uk_sql($db,'SELECT 1 FROM uk_nabidka WHERE zadani=? AND prijemce=?',[(int)$task['id'],$user])->get_result()->num_rows)return true;
    return uk_zastupce($db,$user,(int)$task['zadavatel'])||uk_pracovni_dohled($db,$user,(int)($task['resitel']?:$task['odpovedny']));
}
// Kalendar a detail pouzivaji shodne pravidlo pro pracovni zaznamy rovnocennych a nizsich levelu.
function uk_pracovni_dohled(mysqli $db,int $viewer,int $target): bool
{
    if($viewer===$target)return true;
    try{$v=uk_identita($db,$viewer);$t=uk_identita($db,$target);}catch(DomainException){return false;}
    $function=cb_hr_funkce_osoby($db,(int)$v['id_person']);
    return ($function['zarazeni']??'')==='manazerske'&&$v['level']&&$t['level']&&(int)$v['level']['poradi']<=(int)$t['level']['poradi']&&uk_pusobnost($db,$viewer,$target);
}
function uk_vyzaduj_viditelnost(mysqli $db,int $user,array $task): void
{
    if(!uk_muze_videt($db,$user,$task))throw new DomainException('K tomuto zadání nemáte přístup.');
}
