<?php
/* Co-Link: statistika soukromých a skupinových zpráv s právem 704, časovými filtry a evidencí otevření. */
declare(strict_types=1);
require_once __DIR__.'/co_chyba.php';
require_once __DIR__.'/co_lide.php';
require_once __DIR__.'/../co_db/co_vyuziti_pripraveno.php';
require_once __DIR__.'/../co_db/co_vyuziti_navstevu_ulozit.php';
require_once __DIR__.'/../co_db/co_vyuziti_den_ulozit.php';
require_once __DIR__.'/../co_db/co_vyuziti_data_nacist.php';
require_once __DIR__.'/../co_db/co_vyuziti_prilohy_nacist.php';

/** Opakování stejné instance jen obnoví aktivitu; polling tuto službu nevolá. */
function co_vyuziti_aktivita(int $user,int $device,array $data): void
{
    if (co_vyuziti_pripraveno()===null) return;
    $instance=(string)($data['instance']??'');
    if (!preg_match('/^[a-f0-9]{32}$/D',$instance)) co_chyba('Neplatný identifikátor otevření.');
    $platform=(string)($data['platforma']??'nezname');
    if (!in_array($platform,['pc','mobil','nezname'],true)) co_chyba('Neplatný druh zařízení.');
    co_vyuziti_navstevu_ulozit($user,$device,$instance,$platform,($data['prostredi']??'')==='is'?'is':'samostatne');
    co_vyuziti_den_ulozit($user);
}

/** Období jsou kalendářní v Praze; konec je výlučný a budoucí události se nezahrnou. */
function co_vyuziti_obdobi(string $period,?DateTimeImmutable $now=null): array
{
    $now=($now??new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')))->setTimezone(new DateTimeZone('Europe/Prague'));
    $today=$now->setTime(0,0);
    $from=match($period) {
        'dnes'=>$today,'7dni'=>$today->modify('-6 days'),'30dni'=>$today->modify('-29 days'),
        'mesic'=>$today->modify('first day of this month'),'vse'=>new DateTimeImmutable('1970-01-01',new DateTimeZone('Europe/Prague')),
        default=>null
    };
    if ($from===null) co_chyba('Neplatné období statistiky.');
    return [$from->format('Y-m-d H:i:s'),$now->modify('+1 second')->format('Y-m-d H:i:s')];
}

/** Statistiky nepovolují vstup do cizích konverzací a nevracejí obsah zpráv. */
function co_vyuziti_nacist(int $viewer,string $period,int $user=0): array
{
    if (!co_pravo($viewer,700)||!co_pravo($viewer,704)) co_chyba('Nemáte právo zobrazit využití Co-Linku.',403);
    [$from,$to]=co_vyuziti_obdobi($period);
    $since=co_vyuziti_pripraveno();
    if ($since===null) return ['pripraveno'=>false];
    $people=co_lide(); $readers=array_column($people,'id'); $rows=[];
    foreach ($people as $person) $rows[$person['id']]=['uzivatel'=>$person['id'],'jmeno'=>$person['jmeno'],'pristup'=>true];
    foreach (co_vyuziti_data_nacist($from,$to,null,'uzivatel',$readers) as $row) {
        $id=(int)$row['uzivatel'];
        $rows[$id]=array_replace($rows[$id]??['pristup'=>false],$row);
    }
    $numeric=['odeslano','soukrome_out','soukrome_in','skupiny_out','neprectene','pc','mobil','nezname','aktivni_dny'];
    foreach ($rows as &$row) {
        foreach ($numeric as $key) $row[$key]=(int)($row[$key]??0);
        $row['uzivatel']=(int)$row['uzivatel'];
        $row+=['posledni_odeslani'=>null,'posledni_otevreni'=>null];
    }
    unset($row);
    $out=['pripraveno'=>true,'evidence_od'=>$since,'obdobi'=>$period];
    if ($user>0) {
        if (!isset($rows[$user])) co_chyba('Uživatel není ve statistice dostupný.',404);
        return $out+['uzivatel'=>$rows[$user],'dny'=>co_vyuziti_data_nacist($from,$to,$user,'den',$readers),
            'typy'=>co_vyuziti_data_nacist($from,$to,$user,'typ',$readers),'prilohy'=>co_vyuziti_prilohy_nacist($user,$from,$to)];
    }
    return $out+['uzivatele'=>array_values($rows)];
}
