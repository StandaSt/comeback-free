<?php
declare(strict_types=1);
/* Účel: Po potvrzeném přechodu týdne do definitivního stavu upozorní autora odsouhlasené publikace. Odesílat se smí až po commitu; trvalý klíč brání duplicitám. */

/** Obsah i klíč patří k první definitivně odsouhlasené verzi, nikoli k pozdějším změnám. */
function cb_smeny_definitivni_zprava(array $plan): array
{
    $start=new DateTimeImmutable($plan['tyden_od'],new DateTimeZone('Europe/Prague'));
    $end=$start->modify('+6 days');
    return [
        'title'=>'Celý týden potvrzený · '.$plan['pobocka'],
        'content'=>'Rozpis směn na pobočce '.$plan['pobocka'].' pro týden '.$start->format('j. n. Y').'–'.$end->format('j. n. Y')
            .' je definitivně potvrzený. Všichni zaměstnanci odsouhlasili své naplánované směny bez výhrad.',
        'key'=>'smeny_definitivni:'.(int)$plan['id_smeny_rozpis'].':'.(int)$plan['definitivni_verze'],
    ];
}

/** Autor konkrétní verze se načítá z auditu, aby pozdější zveřejnění nezměnilo příjemce. */
function cb_smeny_definitivni_odeslat(mysqli $db, int $idPlan): array
{
    $stmt=cb_smeny_planovani_sql($db,'SELECT r.*,p.nazev pobocka FROM smeny_rozpis r JOIN pobocka p ON p.id_pob=r.id_pob
        WHERE r.id_smeny_rozpis=? AND r.definitivni_od IS NOT NULL','i',[$idPlan]);
    $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($plan===null) return ['odeslano'=>0,'selhalo'=>0];
    $stmt=cb_smeny_planovani_sql($db,"SELECT hp.id_user,hp.aktivni FROM smeny_audit a
        LEFT JOIN hr_person hp ON hp.id_person=a.id_person_akce
        WHERE a.objekt='rozpis' AND a.id_objektu=? AND a.akce='zverejneno'
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.nova_data),a.nova_data,'{}'),'$.verze')) AS UNSIGNED)=?
        ORDER BY a.id_smeny_audit DESC LIMIT 1",'ii',[$idPlan,(int)$plan['definitivni_verze']]);
    $author=$stmt->get_result()->fetch_assoc(); $stmt->close();
    $message=cb_smeny_definitivni_zprava($plan);
    $user=(int)($author['id_user']??0);
    $metadata=['id_smeny_rozpis'=>$idPlan,'verze'=>(int)$plan['definitivni_verze'],'tyden_od'=>$plan['tyden_od']];
    if ($user<=0 || (int)($author['aktivni']??0)!==1) {
        // Stejně jako u výhrad neztrácíme zprávu při nedostupném autorovi publikace.
        $user=1; $metadata['nedostupny_publikujici']=true;
        $message['content'].="\nPředáno správci: autor této publikace nemá dostupný aktivní účet.";
    }
    require_once __DIR__.'/../../common/notifikace/notifikace_info.php';
    return cb_info_odeslat([$user],'smeny_definitivni',$message['title'],$message['content'],$metadata,null,'','',$message['key']);
}
