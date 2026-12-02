<?php
// Validuje šarže zásob a simuluje jejich výdej podle použitelnosti, nejdříve s nejbližším koncem.
declare(strict_types=1);
require_once __DIR__ . '/pr_sp_filtry.php';

/** Zásoba bez data nesmí být automaticky považována za čerstvé těsto. */
function pr_sp_zasoby(array $input, array $resources, string $today, array $event): array
{
    $rows = $input['sp_zasoby'] ?? [];
    if (!is_array($rows) || count($rows)>20) { throw new InvalidArgumentException('Neplatný seznam zásob (nejvýše 20 šarží).'); }
    $lots = [];
    foreach ($rows as $row) {
        if (!is_array($row)) { throw new InvalidArgumentException('Neplatná šarže.'); }
        $qty = pr_sp_cislo($row['qty'] ?? 0,0,100000,'Zásoba');
        if ($qty==0) { continue; }
        $id = (int)pr_sp_cislo($row['resource'] ?? 0,1,PHP_INT_MAX,'Surovina');
        if (!isset($resources[$id])) { throw new InvalidArgumentException('Neznámá surovina.'); }
        $arrival = pr_sp_datum($row['date'] ?? '');
        if ($arrival>(new DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d') || $arrival<(new DateTimeImmutable($today))->modify('-90 days')->format('Y-m-d')) {
            throw new InvalidArgumentException('Datum zásoby je mimo povolený rozsah.');
        }
        $isDough = $resources[$id]['jednotka']==='ks';
        if ($isDough && floor($qty)!=$qty) { throw new InvalidArgumentException('Počet těst musí být celé číslo.'); }
        $expiry = !empty($row['expiry']) ? pr_sp_datum($row['expiry']) :
            (new DateTimeImmutable($arrival))->modify('+' . ($isDough ? (int)$event['max_stari_dni'] : 30) . ' days')->format('Y-m-d');
        if ($expiry<$arrival) { throw new InvalidArgumentException('Konec použitelnosti předchází závozu.'); }
        if ($isDough && $expiry>(new DateTimeImmutable($arrival))->modify('+' . (int)$event['max_stari_dni'] . ' days')->format('Y-m-d')) {
            throw new InvalidArgumentException('Použitelnost těsta přesahuje povolené stáří od závozu.');
        }
        if (!$isDough && empty($row['expiry'])) { throw new InvalidArgumentException('U sýra zadejte poslední použitelný den.'); }
        $lots[] = ['resource'=>$id, 'qty'=>$isDough?$qty:$qty*1000, 'arrival'=>$arrival, 'expiry'=>$expiry,
            'available'=>!$isDough && $arrival>$today?(new DateTimeImmutable($arrival))->modify('+1 day')->format('Y-m-d'):$arrival];
    }
    return $lots;
}

/** Nové šarže lze čerpat nejdříve od dozrání; potvrzená budoucí dodávka nesmí pokrýt dřívější den. */
function pr_sp_vydej(array &$lots, int $resource, float $need, string $date, int $maturity): float
{
    usort($lots,static fn($a,$b)=>strcmp($a['expiry'],$b['expiry']));
    foreach ($lots as &$lot) {
        $ready = (new DateTimeImmutable($lot['arrival']))->modify('+' . $maturity . ' days')->format('Y-m-d');
        $ready = max($ready,$lot['available']??$lot['arrival']);
        if ($lot['resource']!==$resource || $ready>$date || $lot['expiry']<$date || $lot['qty']<=0) { continue; }
        $used = min($need,$lot['qty']); $need-=$used; $lot['qty']-=$used;
        if ($need<=0.000001) { break; }
    }
    unset($lot);
    return max(0,$need);
}
