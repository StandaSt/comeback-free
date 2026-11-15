<?php
declare(strict_types=1);
/* Účel: Připraví středeční připomínku požadavků na příští týden z nastavení uzávěrky a vybere aktivní pizzaře a kurýry bez omezení pobočkou. */
require_once __DIR__.'/sm_uzaverka.php';
require_once __DIR__.'/../../common/lib/hr_casova_platnost.php';

/** CRON určuje čas odeslání; nastavení Směn určuje pouze termín uvedený ve zprávě. */
function cb_smeny_pozadavky_pripominka_zprava(DateTimeImmutable $now, array $setting): array
{
    $now=$now->setTimezone(new DateTimeZone('Europe/Prague'));
    $monday=$now->modify('monday next week')->setTime(0,0);
    $deadline=cb_smeny_uzaverka_datum($monday,$setting);
    return [
        'title'=>'Připomínka zadání požadavků na směny',
        'content'=>'Deadline na zadání vašich požadavků na následující týden je '.$deadline->format('d.m.Y').' ve '.$deadline->format('G').' hodin.',
        'key'=>'smeny_pozadavky_pripominka:'.$monday->format('Y-m-d'),
        'tyden_od'=>$monday->format('Y-m-d'),'deadline'=>$deadline->format('Y-m-d H:i:s'),
        // Po případném přesunu uzávěrky do minulosti neposíláme výzvu k již uzavřeným požadavkům.
        'otevreno'=>$now<$deadline,
    ];
}

/** Osoba s oběma sloty i více HR záznamy má jediného příjemce; již zadané požadavky se nefiltrují. */
function cb_smeny_pozadavky_pripominka_prijemci(mysqli $db, string $date): array
{
    $date=cb_hr_den($date);
    $stmt=$db->prepare('SELECT DISTINCT hp.id_user FROM hr_person hp
        WHERE hp.aktivni=1 AND hp.testovaci=0 AND hp.id_user>0
          AND EXISTS (SELECT 1 FROM hr_slot s WHERE s.id_person=hp.id_person AND s.id_slot IN (1,2)
            AND s.platny=1 AND s.zruseno IS NULL AND (s.platnost_od IS NULL OR s.platnost_od<=?)
            AND (s.platnost_do IS NULL OR s.platnost_do>=?)) ORDER BY hp.id_user');
    $stmt->bind_param('ss',$date,$date); $stmt->execute();
    $ids=array_map('intval',array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'id_user')); $stmt->close();
    return $ids;
}

/** Trvalý klíč týdne brání druhé rozesílce i při opakovaném či souběžném spuštění CRONu. */
function cb_smeny_pozadavky_pripominka_odeslat(array $users, array $message): array
{
    if (!$message['otevreno'] || $users===[]) return ['odeslano'=>0,'selhalo'=>0];
    require_once __DIR__.'/../../common/notifikace/notifikace_info.php';
    return cb_info_odeslat($users,'smeny_pozadavky_deadline',$message['title'],$message['content'],
        ['tyden_od'=>$message['tyden_od'],'deadline'=>$message['deadline']],null,'','',$message['key']);
}
