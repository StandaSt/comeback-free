<?php
// Validace změny receptury a otisk verzí chrání před přepisem historie i souběžnou editací.
declare(strict_types=1);
require_once __DIR__ . '/pr_sp_filtry.php';

/** Otisk zahrnuje i budoucí verze; dva otevřené formuláře nesmějí přepsat změny druhého uživatele. */
function pr_sp_otisk(array $recipes): string
{
    return hash('sha256',json_encode($recipes,JSON_THROW_ON_ERROR));
}

/** Uživatel vybírá druh těsta, nikoli hmotnost společné suroviny používané jinými výrobky. */
function pr_sp_zmena_receptury(array $input, array $config, string $today): array
{
    $product = (int)pr_sp_cislo($input['product']??0,1,PHP_INT_MAX,'Výrobek');
    $dough = (int)pr_sp_cislo($input['dough']??0,1,PHP_INT_MAX,'Těsto');
    $products = array_column($config['vyrobky'],null,'id_vyrobek');
    $resources = array_column($config['suroviny'],null,'id_surovina');
    if (empty($products[$product]['aktivni']) || empty($resources[$dough]['aktivni']) || $resources[$dough]['jednotka']!=='ks') {
        throw new InvalidArgumentException('Neplatný výrobek nebo druh těsta.');
    }
    $date = pr_sp_datum($input['effective']??'');
    $now = new DateTimeImmutable($today);
    if ($date<$now->modify('+1 day')->format('Y-m-d') || $date>$now->modify('+365 days')->format('Y-m-d')) {
        throw new InvalidArgumentException('Změna může platit nejdříve od zítřka a nejvýše rok dopředu.');
    }
    $cheese = pr_sp_cislo($input['cheese']??'',0,1000,'Sýr v gramech');
    $amounts = [];
    foreach ($resources as $id=>$row) { $amounts[(int)$id] = $row['jednotka']==='ks' ? ((int)$id===$dough?1.0:0.0) : $cheese; }
    return ['product'=>$product,'date'=>$date,'amounts'=>$amounts];
}

/** Čistý plán změn zachová budoucí verze a uzavírá jen interval obsahující den účinnosti. */
function pr_sp_plan_verzi(array $rows, array $change): array
{
    $operations=[];
    foreach ($change['amounts'] as $resource=>$amount) {
        $versions=array_values(array_filter($rows,static fn($r)=>(int)$r['id_vyrobek']===$change['product'] && (int)$r['id_surovina']===$resource));
        usort($versions,static fn($a,$b)=>strcmp($a['platnost_od'],$b['platnost_od']));
        $previous=null; $same=null; $end=null;
        foreach ($versions as $version) {
            if ($previous!==null && (empty($previous['platnost_do']) || $previous['platnost_do']>=$version['platnost_od'])) {
                throw new RuntimeException('Existující verze receptury se překrývají. Nejprve opravte konfiguraci.');
            }
            $previous=$version;
            if ($version['platnost_od']===$change['date']) { $same=$version; }
            elseif ($version['platnost_od']>$change['date']) {
                $candidate=(new DateTimeImmutable($version['platnost_od']))->modify('-1 day')->format('Y-m-d');
                if ($end===null || $candidate<$end) { $end=$candidate; }
            } elseif (empty($version['platnost_do']) || $version['platnost_do']>=$change['date']) {
                $operations[]=['type'=>'close','id'=>(int)$version['id_receptura'],
                    'end'=>(new DateTimeImmutable($change['date']))->modify('-1 day')->format('Y-m-d')];
            }
        }
        $operations[]=['type'=>$same===null?'insert':'update','id'=>$same===null?null:(int)$same['id_receptura'],
            'resource'=>$resource,'amount'=>$amount,'end'=>$end];
    }
    return $operations;
}
