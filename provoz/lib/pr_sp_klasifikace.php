<?php
// Přiřazuje kódy a katalogové kategorie k výrobkům; názvy nikdy nejsou důkazem identity.
declare(strict_types=1);

/** Interval zahrnuje oba krajní dny, NULL znamená neomezený konec. */
function pr_sp_plati(array $row, string $date): bool
{
    return $row['platnost_od'] <= $date && (empty($row['platnost_do']) || $row['platnost_do'] >= $date);
}

/** Přesný kód má přednost před kategorií; kolize stejné priority je chyba konfigurace. */
function pr_sp_klasifikace(array $item, array $mapping): ?array
{
    $matches = [];
    // Při ročním přehledu procházíme jen kandidáty stejného kódu či kategorie, nikoli celý katalog.
    $rules = isset($mapping['_index']) ? array_merge($mapping['_index']['code'][(string)$item['res_item']] ?? [],
        $mapping['_index']['category'][(string)$item['kategorie_id']] ?? []) : $mapping;
    foreach ($rules as $rule) {
        if (!pr_sp_plati($rule, $item['datum'])) { continue; }
        $type = $rule['typ_zdroje'];
        $value = $type === 'kategorie_id' ? $item['kategorie_id'] : $item['res_item'];
        if ((string)$rule['zdroj_kod'] !== (string)$value) { continue; }
        $priority = $type === 'kategorie_id' ? 1 : 2;
        $matches[$priority][] = $rule;
    }
    if ($matches === []) { return null; }
    $best = $matches[max(array_keys($matches))];
    if (count($best) !== 1) { throw new RuntimeException('Překrývající se mapování položky ' . $item['res_item'] . '.'); }
    return $best[0];
}
