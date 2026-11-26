<?php
/* E-mail: vyhodnocuje role, MAIN i přímá přiřazení bez omezení tréninkem a bez obcházení poboček nebo práva 800. */
declare(strict_types=1);
require_once __DIR__.'/../common/db/db_user_pobocka.php';

/** Jednotný popis skutečného pravidla pro formulář i porovnání před uložením; nic nedoplňuje do seznamu rolí. */
function em_pristup_pravidlo(?array $stored): array
{
    if($stored===null)return ['mode'=>'default','main'=>false,'training'=>false,'roles'=>[],'users'=>[]];
    $ids=static function(array $values): array {$values=array_values(array_unique(array_map('intval',$values)));sort($values,SORT_NUMERIC);return $values;};
    return ['mode'=>'custom','main'=>!empty($stored['main']),'training'=>!empty($stored['training']),
        'roles'=>$ids($stored['roles']??[]),'users'=>$ids($stored['users']??[])];
}

/** Stejná kontrola chrání nové přiřazení i použití dříve uloženého přímého přístupu. */
function em_pristup_uzivatel_povoleny(mysqli $db, int $user, array $account): bool
{
    return $account['typ']!=='pobocka' || ((int)$account['id_pob']>0 && cb_db_user_ma_pobocku($db,$user,(int)$account['id_pob']));
}

/** Pred migraci zustava puvodni rozsah; nekompletni instalaci nelze pouzit jako duvod k obejiti omezeni. */
function em_pristup_schema(mysqli $db): bool
{
    $found=0;
    foreach(['email_pristup_nastaveni','email_pristup_clen'] as $table){$r=$db->query("SHOW TABLES LIKE '".str_replace('_','\\_',$table)."'");$found+=(int)($r->num_rows===1);}
    if($found===1)throw new EmailChyba('Instalace přístupu ke sdíleným schránkám není dokončená. Dokončete připravené SQL.');
    return $found===2;
}

/** Chybejici sloupec neblokuje cteni posty; nove nastaveni vyzaduje rucni SQL. */
function em_pristup_trenink_schema(mysqli $db): bool
{
    return $db->query("SHOW COLUMNS FROM email_pristup_nastaveni LIKE 'zahrnout_trenink'")->num_rows===1;
}

/** Vyhodnotí přiřazení a role; uložená volba tréninku již nerozhoduje o zpřístupnění schránky. */
function em_pristup_mapa(mysqli $db, array $person): array
{
    if(!em_pristup_schema($db))return [];
    $training=em_pristup_trenink_schema($db);
    $functionRole=isset($person['branch_mail_roles'][(int)($person['function_role']??0)])?(int)$person['function_role']:0;
    $branches=em_pobocky_main($db,$person);
    $match='(c.typ="user" AND c.subjekt=?) OR (c.typ="role" AND c.subjekt IN (SELECT p.id_role FROM hr_pristupovy_profil p JOIN cis_role r ON r.id_role=p.id_role AND r.aktivni=1 WHERE p.id_person=?)) OR (c.typ="role" AND c.subjekt='.(int)$functionRole.' AND a.typ="pobocka")';
    $s=$db->prepare('SELECT n.ucet,n.main_pobocka,'.($training?'n.zahrnout_trenink':'0').' AS zahrnout_trenink,a.typ AS ucet_typ,a.id_pob,c.typ,c.subjekt,CASE WHEN '.$match.' THEN 1 ELSE 0 END prideleno FROM email_pristup_nastaveni n JOIN email_ucet a ON a.id=n.ucet AND a.id_firma=? LEFT JOIN email_pristup_clen c ON c.ucet=n.ucet');
    $s->bind_param('iii',$person['id_user'],$person['id_person'],$person['id_firma']);$s->execute();$out=[];
    foreach($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r){
        $id=(int)$r['ucet'];$out[$id]??=['main'=>(bool)$r['main_pobocka'],'granted'=>false,'roles'=>[],'user'=>false,'training'=>!empty($r['zahrnout_trenink'])];
        if(!$r['prideleno'])continue;
        // Uložené přímé přiřazení nepovoluje poštu mimo aktuálně povolené pobočky osoby.
        if($r['typ']==='user' && !em_pristup_uzivatel_povoleny($db,(int)$person['id_user'],['typ'=>$r['ucet_typ'],'id_pob'=>$r['id_pob']]))continue;
        // Pobočkové vedoucí role nadále vyžadují MAIN; ostatní role zachovávají vlastní pravidlo.
        if($r['typ']==='role' && in_array((int)$r['subjekt'],[5,7],true) && ($r['ucet_typ']??'')==='pobocka'){
            if(empty($person['branch_user']) || !in_array((int)$r['id_pob'],$branches,true))continue;
        }
        $out[$id]['granted']=true;
        if($r['typ']==='role')$out[$id]['roles'][]=(int)$r['subjekt'];elseif($r['typ']==='user')$out[$id]['user']=true;
    }
    return $out;
}
