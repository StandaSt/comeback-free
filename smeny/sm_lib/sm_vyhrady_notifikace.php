<?php
declare(strict_types=1);
/* Upozorneni na vyhrady ke smenam: prijemcem je autor konkretni publikovane verze.
 * Obsah vychazi z nemenneho oznameni. Spolecny odesilac ulozi informaci a zajisti push.
 * Volajici odesila az po commitu; auditni udalost je trvalym klicem proti duplicitam.
 */
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';

/** I opakovany POST pouzije posledni skutecnou zmenu vyhrad, nikoli novou duplicitni udalost. */
function cb_smeny_vyhrady_udalost(mysqli $db, int $notice): int
{
    $stmt=cb_smeny_planovani_sql($db,"SELECT id_smeny_audit FROM smeny_audit
        WHERE objekt='oznameni' AND id_objektu=? AND akce='oznameni_vyhrady'
        ORDER BY id_smeny_audit DESC LIMIT 1",'i',[$notice]);
    $id=(int)($stmt->get_result()->fetch_assoc()['id_smeny_audit']??0); $stmt->close();
    if($id<=0) throw new RuntimeException('Chybí auditní událost výhrad ke směnám.');
    return $id;
}

/** Zprava obsahuje jen vybrane provozni dny z potvrzovane verze a jednoznacny tyden a pobocku. */
function cb_smeny_vyhrady_zprava(array $notice, array $days, string $name, int $event): array
{
    $content=json_decode($notice['obsah'],true,512,JSON_THROW_ON_ERROR);
    $days=cb_smeny_souhlasy_vyhrady($content,$days);
    $start=new DateTimeImmutable($content['tyden_od'],new DateTimeZone('Europe/Prague'));
    $end=$start->modify('+6 days');
    $dates=array_map(static fn(string $day): string=>(new DateTimeImmutable($day))->format('j. n. Y'),$days);
    $title='Výhrady ke směnám · '.(string)$content['pobocka'];
    $text=$name.' má výhrady k naplánovaným směnám.'
        ."\nPobočka: ".$content['pobocka']
        ."\nTýden: ".$start->format('j. n. Y').'–'.$end->format('j. n. Y')
        ."\nNevyhovující dny: ".implode(', ',$dates)
        ."\nVerze rozpisu: ".(int)$notice['verze']
        ."\nVýhrada směny automaticky neruší. Zkontrolujte je a případnou opravu znovu zveřejněte.";
    return ['title'=>$title,'content'=>$text,'key'=>'smeny_vyhrady:'.$event,
        'metadata'=>['id_smeny_audit'=>$event,'id_smeny_oznameni'=>(int)$notice['id_smeny_oznameni'],
            'id_smeny_rozpis'=>(int)$notice['id_smeny_rozpis'],'verze'=>(int)$notice['verze'],
            'id_person'=>(int)$notice['id_person'],'vyhrady_dny'=>$days]];
}

/** Autor verze pochazi z publikacniho auditu; aktualni hlavicka muze patrit jinemu planovaci. */
function cb_smeny_vyhrady_odeslat(mysqli $db, array $notice, array $days, int $event): array
{
    $stmt=cb_smeny_planovani_sql($db,"SELECT a.id_person_akce,hp.id_user,hp.aktivni
        FROM smeny_audit a LEFT JOIN hr_person hp ON hp.id_person=a.id_person_akce
        WHERE a.objekt='rozpis' AND a.id_objektu=? AND a.akce='zverejneno'
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(a.nova_data),a.nova_data,'{}'),'$.verze')) AS UNSIGNED)=?
        ORDER BY a.id_smeny_audit DESC LIMIT 1",'ii',[(int)$notice['id_smeny_rozpis'],(int)$notice['verze']]);
    $publisher=$stmt->get_result()->fetch_assoc(); $stmt->close();
    $user=(int)($publisher['id_user']??0);
    $stmt=cb_smeny_planovani_sql($db,'SELECT '.cb_osoba_jmeno_sql('hp.id_person',true).' jmeno
        FROM hr_person hp WHERE hp.id_person=?','i',[(int)$notice['id_person']]);
    $name=trim((string)($stmt->get_result()->fetch_assoc()['jmeno']??'')); $stmt->close();
    $message=cb_smeny_vyhrady_zprava($notice,$days,$name!==''?$name:'Pracovník #'.(int)$notice['id_person'],$event);
    if($user<=0 || (int)($publisher['aktivni']??0)!==1) {
        // Bez dostupneho autora zprava nesmi zmizet ani byt prirazena nahodnemu jinemu planovaci.
        $message['content'].="\nPředáno správci: autor této publikace nemá dostupný aktivní účet.";
        $message['metadata']['nedostupny_publikujici']=true;
        $user=1;
    }
    require_once __DIR__.'/../../common/notifikace/notifikace_info.php';
    return cb_info_odeslat([$user],'smeny_vyhrady',$message['title'],$message['content'],
        $message['metadata'],(int)$notice['id_person'],'','',$message['key']);
}
