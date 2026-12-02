<?php
// Přepočítává výrobky včetně menu a připravených storen na suroviny; tržbu storen nezapočítává.
declare(strict_types=1);
require_once __DIR__ . '/pr_sp_klasifikace.php';

/** Pro výrobek musí být explicitní receptura; nulový sýr je platné rozhodnutí, chybějící recept není nula. */
function pr_sp_recept(array $config, int $product, string $date): array
{
    $out = [];
    foreach ($config['receptury'] as $row) {
        if ((int)$row['id_vyrobek'] !== $product || !pr_sp_plati($row, $date)) { continue; }
        $id = (int)$row['id_surovina'];
        if (isset($out[$id])) { throw new RuntimeException('Překrývající se receptury výrobku.'); }
        if (!is_numeric($row['mnozstvi']) || !is_finite((float)$row['mnozstvi']) || (float)$row['mnozstvi']<0) { throw new RuntimeException('Receptura obsahuje neplatné množství.'); }
        $out[$id] = (float)$row['mnozstvi'];
    }
    if ($out === []) { throw new RuntimeException('Chybí receptura výrobku pro ' . $date . '.'); }
    return $out;
}

/** Kategorie tržby zůstávají oddělené od spotřeby nulových komponent menu. */
function pr_sp_spotreba(array $data, array $config): array
{
    $days = [];
    $unknown = [];
    $pizzaIds=[];
    foreach ($config['vyrobky'] as $product) {
        if (in_array($product['kod'],['pizza_18','pizza_32','pizza_40'],true)) { $pizzaIds[]=(int)$product['id_vyrobek']; }
    }
    $mapping = ['_index'=>['code'=>[],'category'=>[]]];
    foreach ($config['mapovani'] as $rule) {
        $mapping['_index'][$rule['typ_zdroje']==='kategorie_id'?'category':'code'][(string)$rule['zdroj_kod']][] = $rule;
    }
    foreach ($data['days'] as $date => $day) {
        $days[$date] = $day + ['resources'=>[], 'products'=>[], 'categories'=>[], 'item_sum'=>0.0, 'control_sum'=>0.0, 'unknown'=>0, 'menu'=>0.0, 'menu_components'=>0.0];
    }
    foreach ($data['items'] as $item) {
        $date = $item['datum'];
        if (!isset($days[$date])) { throw new RuntimeException('Položky bez odpovídajícího denního součtu.'); }
        $amount = (float)$item['castka'];
        $days[$date]['item_sum'] += $amount;
        // Storno má pro tržbu nulu, ale původní cenu položek stále kontrolujeme kvůli úplnosti spotřeby.
        $days[$date]['control_sum'] += (float)($item['kontrolni_castka'] ?? $amount);
        $rule = pr_sp_klasifikace($item, $mapping);
        if ($rule === null) {
            $key = $item['res_item'];
            $unknown[$key] ??= ['code'=>$key, 'name'=>$item['nazev'], 'qty'=>0.0, 'amount'=>0.0];
            $unknown[$key]['qty'] += (float)$item['mnozstvi']; $unknown[$key]['amount'] += $amount;
            $days[$date]['unknown']++;
            continue;
        }
        $cat = $rule['kategorie_kod'];
        $days[$date]['categories'][$cat] = ($days[$date]['categories'][$cat] ?? 0) + $amount;
        if ($rule['zpusob']==='hlavicka_menu') { $days[$date]['menu'] += (float)$item['mnozstvi']; }
        // Restia posílá 18cm menu jako běžný kód pizzy s je_extra=1; přílohy ani chléb nejsou druhou pizzou menu.
        if ($cat==='menu_komponenta' || ((int)$item['je_extra']===1 && $rule['zpusob']==='vyrobek'
            && in_array((int)$rule['id_vyrobek'],$pizzaIds,true))) {
            $days[$date]['menu_components'] += (float)$item['mnozstvi']*(float)$rule['koeficient'];
        }
        if ($rule['zpusob'] !== 'vyrobek') { continue; }
        $product = (int)$rule['id_vyrobek'];
        $qty = (float)$item['mnozstvi'] * (float)$rule['koeficient'];
        $days[$date]['products'][$product] = ($days[$date]['products'][$product] ?? 0) + $qty;
        foreach (pr_sp_recept($config, $product, $date) as $id => $consumption) {
            $days[$date]['resources'][$id] = ($days[$date]['resources'][$id] ?? 0) + $qty * $consumption;
        }
    }
    foreach ($days as &$day) {
        // Nekonzistentní den nesmí být tréninkovým vzorkem s chybně nízkou spotřebou.
        if (abs($day['item_sum']-(float)$day['polozky'])>0.02
            || abs($day['control_sum']-(float)($day['kontrolni_polozky'] ?? $day['polozky']))>0.02
            || abs($day['menu']-$day['menu_components'])>0.001) { $day['unknown']++; }
    }
    unset($day);
    return ['days'=>$days, 'unknown'=>$unknown, 'reports'=>$data['reports']];
}
