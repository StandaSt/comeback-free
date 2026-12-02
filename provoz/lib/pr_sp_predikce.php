<?php
// Odhad z aktuálních objednávek podle dnů týdne; rozdíl vůči historické tržbě reportu sám den nevyřadí.
// Bez dostatečných a aktuálních podkladů vrátí nedostupný návrh, nikdy domnělou nulu.
declare(strict_types=1);
require_once __DIR__ . '/pr_sp_spotreba.php';
require_once __DIR__ . '/../../common/lib/format.php';

/** Předpověď nevyplňuje neznámý den nulou a neplete růst cen se změnou skladby výrobků. */
function pr_sp_predikce(array $history, array $config, string $today, string $until, ?float $targetRevenue = null): array
{
    $start = new DateTimeImmutable($today);
    $samples = [];
    $usableDates = [];
    foreach ($history['days'] as $date=>$day) {
        $d = new DateTimeImmutable($date);
        $age = (int)$d->diff($start)->format('%r%a');
        $report=$history['reports'][$date]??null;
        // Report potvrzuje existenci uzavřeného dne; jeho uložená tržba se po pozdějších stornech nemění.
        // Spotřebu i scénář tržby proto odvozujeme z dnešních objednávek, úplnost hlídá kontrola položek a menu.
        if ($age < 1 || $age > 56 || !pr_sp_uplny_den($day,$report)) { continue; }
        $usableDates[]=$date;
        $weekday = $d->format('N');
        $samples[$weekday][] = ['weight'=>9-(int)ceil($age/7), 'day'=>$day];
    }
    $days = []; $warnings = []; $blocking=[];
    $latest = $usableDates === [] ? '' : max($usableDates);
    if ($latest === '' || $latest < $start->modify('-3 days')->format('Y-m-d')) {
        $blocking[] = 'Podklady nejsou aktuální: poslední známý provozní den je ' . ($latest === '' ? 'neurčený' : cb_format('d', $latest)) . '.';
    }
    for ($d=$start; $d->format('Y-m-d')<$until; $d=$d->modify('+1 day')) {
        $date = $d->format('Y-m-d'); $list = $samples[$d->format('N')] ?? [];
        if (count($list)<3) { $blocking[] = 'Pro den ' . cb_format('d', $date) . ' nejsou alespoň tři úplné historické vzorky (k dispozici ' . count($list) . ').'; }
        $weight = array_sum(array_column($list,'weight'));
        $products = []; $revenue = 0.0;
        foreach ($list as $sample) {
            foreach ($sample['day']['products'] as $id=>$qty) { $products[$id] = ($products[$id] ?? 0) + $qty*$sample['weight']; }
            $revenue += (float)$sample['day']['trzba']*$sample['weight'];
        }
        if ($weight>0) { foreach ($products as &$qty) { $qty/=$weight; } unset($qty); $revenue/=$weight; }
        $days[$date] = ['products'=>$products, 'resources'=>[], 'revenue'=>$revenue, 'samples'=>count($list)];
    }
    // Neúplný horizont nelze vydávat za objednávku; scénář tržby chybějící výrobkový mix nenahradí.
    if ($blocking!==[]) {
        return ['ready'=>false,'days'=>[],'warnings'=>array_values(array_unique($blocking)), 'base_revenue'=>null,'factor'=>null];
    }
    $baseRevenue = array_sum(array_column($days,'revenue'));
    $factor = 1.0;
    if ($targetRevenue !== null) {
        if ($baseRevenue<=0) { throw new InvalidArgumentException('Scénář tržby nelze spočítat bez historické tržby.'); }
        $factor = $targetRevenue/$baseRevenue;
        if ($factor>5) { throw new InvalidArgumentException('Odhad tržby je více než pětinásobný proti historii. Zkontrolujte období.'); }
    }
    foreach ($days as $date=>&$day) {
        $day['revenue'] *= $factor;
        foreach ($day['products'] as $id=>&$qty) {
            $qty *= $factor;
            foreach (pr_sp_recept($config,(int)$id,$date) as $resource=>$amount) {
                $day['resources'][$resource] = ($day['resources'][$resource] ?? 0) + $qty*$amount;
            }
        }
        unset($qty);
    }
    unset($day);
    if ($history['unknown'] !== []) { $warnings[] = 'Část historických položek není zařazená. Odhad může být podhodnocený.'; }
    return ['ready'=>true,'days'=>$days, 'warnings'=>array_values(array_unique($warnings)), 'base_revenue'=>$baseRevenue, 'factor'=>$factor];
}

/** Rozdíl tržby vůči reportu neovlivní úplnost. Rozhodují položky, menu a jednoznačné uzavření dne. */
function pr_sp_uplny_den(?array $day, ?array $report): bool
{
    return $day!==null && $day['unknown']<=0 && $report!==null && (int)$report['pocet']===1;
}

/** Najde konkrétní závoz a následující dodávku; pravidla respektují účinnost i přelom roku. */
function pr_sp_termin(array $config, string $orderDate): array
{
    $order = new DateTimeImmutable($orderDate); $events = [];
    for ($d=$order; $d<=$order->modify('+21 days'); $d=$d->modify('+1 day')) {
        $rules = array_values(array_filter($config['zavozy'], static fn($r)=>
            (int)$r['den_objednani']===(int)$d->format('N') && pr_sp_plati($r,$d->format('Y-m-d'))));
        if (count($rules)>1) { throw new RuntimeException('Překrývající se závozový kalendář.'); }
        if ($rules===[]) { continue; }
        $rule = $rules[0];
        $events[] = $rule + ['order'=>$d->format('Y-m-d'), 'delivery'=>$d->modify('+' . (int)$rule['posun_zavozu_dni'] . ' days')->format('Y-m-d')];
    }
    if (count($events)<2 || $events[0]['order']!==$orderDate) { throw new InvalidArgumentException('Vyberte den objednávky podle závozového kalendáře pobočky.'); }
    $event = $events[0];
    $event['until'] = (new DateTimeImmutable($events[1]['delivery']))->modify('+' . (int)$events[1]['preferovane_od_dne'] . ' days')->format('Y-m-d');
    $event['next_delivery'] = $events[1]['delivery'];
    return $event;
}

/** Výchozí datum je první známý objednávací den, žádný kalendář se nedohaduje z názvu pobočky. */
function pr_sp_dalsi_objednavka(array $config, string $today): string
{
    $start = new DateTimeImmutable($today);
    for ($d=$start; $d<=$start->modify('+14 days'); $d=$d->modify('+1 day')) {
        foreach ($config['zavozy'] as $rule) {
            if ((int)$rule['den_objednani']===(int)$d->format('N') && pr_sp_plati($rule,$d->format('Y-m-d'))) { return $d->format('Y-m-d'); }
        }
    }
    throw new InvalidArgumentException('Pro pobočku není nastavený závozový kalendář.');
}
