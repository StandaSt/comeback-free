<?php
// Pouze čte rozsah Spotřeby: účinné MAIN a pracoviště, firemní strom a právo 224; společné reporty nemění.
declare(strict_types=1);
require_once __DIR__.'/../lib/pr_sp_pristup.php';
require_once __DIR__.'/../../common/db/db_prava.php';
require_once __DIR__.'/../../common/lib/hr_pracoviste_main.php';
require_once __DIR__.'/../../common/lib/firemni_pristup.php';

/** Převzatý profil zachová svůj snímek, běžný účet čte dnešní skutečná práva a HR. */
function pr_sp_pristup_nacti(mysqli $db, int $user): array
{
    return pr_sp_pristup_pro_stranku($db,$user)['branches'];
}

/** Rozsah poboček a povolení přepínače vycházejí ze stejného čtení aktuálních práv. */
function pr_sp_pristup_pro_stranku(mysqli $db, int $user): array
{
    $empty=['branches'=>[],'can_choose_branch'=>false];
    if ($user<=0) { return $empty; }
    $profile=cb_prebrani_prav_profil($user);
    $rights=$profile??cb_db_prava_cti($db,$user);
    if ($profile!==null) {
        $firm=(int)$profile['id_firma']; $person=0; $roles=$profile['roles'];
    } else {
        $stmt=$db->prepare('SELECT id_person,id_firma FROM hr_person WHERE id_user=? AND aktivni=1');
        $stmt->bind_param('i',$user); $stmt->execute(); $people=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (count($people)!==1) { return $empty; }
        $person=(int)$people[0]['id_person']; $firm=(int)$people[0]['id_firma']; $roles=$rights['roles'];
    }
    $states=$rights['prava_stav']??[];
    if (!array_key_exists(200,$states) || ((int)$states[200]!==0 && !isset($rights['prava'][200]))) { return $empty; }
    // Pobočky bez zahájeného provozu se nezobrazují ani při přímém zadání jejich ID.
    $stmt=$db->prepare('SELECT p.id_pob,p.nazev,p.id_firma,
        EXISTS(SELECT 1 FROM '.cb_hr_main_sql($db).' m WHERE m.id_person=? AND '.cb_hr_ucinne_sql('m').'
            AND m.id_pob=p.id_pob) AS main,
        EXISTS(SELECT 1 FROM '.cb_hr_pracoviste_sql($db).' w WHERE w.id_person=? AND '.cb_hr_ucinne_sql('w').'
            AND w.id_pob=p.id_pob) AS assigned
        FROM pobocka p WHERE p.aktivni=1 AND p.prvni_obj IS NOT NULL AND p.prvni_obj<=CURDATE() ORDER BY p.id_pob');
    $stmt->bind_param('ii',$person,$person); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    if ($profile!==null) {
        $main=array_map('intval',array_column($profile['main_pobocky']??[],'id_pob'));
        $assigned=array_map('intval',$profile['hr_pobocky']??[]);
        foreach ($rows as &$row) { $row['main']=in_array((int)$row['id_pob'],$main,true); $row['assigned']=in_array((int)$row['id_pob'],$assigned,true); } unset($row);
    }
    $has224=pr_sp_zapis_prava($rights);
    return ['branches'=>pr_sp_vyber_pobocek($rows,$roles,$firm,cb_firemni_pristup_firmy($db,$user),$has224),
        'can_choose_branch'=>$has224];
}
