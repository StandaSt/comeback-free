<?php
// Skládá denní spotřebu do týdnů, měsíců a srovnání dnů týdne bez dalších SQL dotazů.
declare(strict_types=1);

/** Součet a průměr podle skutečného počtu sledovaných dnů se nikdy nezaměňují. */
function pr_sp_historie(array $consumption, string $group): array
{
    $out = [];
    foreach ($consumption['days'] as $date => $day) {
        $d = new DateTimeImmutable($date);
        $key = match ($group) { 'mesic'=>$d->format('Y-m'), 'tyden'=>$d->modify('monday this week')->format('Y-m-d'), 'den_tydne'=>$d->format('N'), default=>$date };
        $out[$key] ??= ['days'=>0, 'resources'=>[], 'products'=>[], 'categories'=>[], 'trzba'=>0.0, 'objednavky'=>0, 'sleva'=>0.0, 'poplatky'=>0.0];
        $out[$key]['days']++;
        foreach (['resources','products','categories'] as $field) {
            foreach ($day[$field] as $id=>$value) { $out[$key][$field][$id] = ($out[$key][$field][$id] ?? 0) + $value; }
        }
        foreach (['trzba','objednavky','sleva','poplatky'] as $field) { $out[$key][$field] += (float)$day[$field]; }
    }
    ksort($out);
    return $out;
}

/** Popisky kategorií neovlivňují identitu výrobků ani receptury. */
function pr_sp_kategorie_nazev(string $code): string
{
    return ['pizza_18'=>'Pizza 18 cm','pizza_32'=>'Pizza 32 cm','pizza_40'=>'Pizza 40 cm',
        'rollsy_slane'=>'Slané rollsy','rollsy_sladke'=>'Sladké rollsy','chleb'=>'Česnekový chléb',
        'menu'=>'Menu','menu_komponenta'=>'Komponenty menu','napoje'=>'Nápoje','dipy'=>'Dipy','balne'=>'Balné v položkách',
        'prilohy'=>'Ostatní přílohy','dezerty'=>'Ostatní dezerty','zmrzliny'=>'Zmrzliny','priplatky'=>'Příplatky a úpravy'][$code] ?? $code;
}
