<?php
// Pouze čte konfiguraci surovin, pobočkových receptur, mapování a závozů; žádné automatické migrace.
declare(strict_types=1);

/** Schéma kontrolujeme jen na nové stránce, nikdy při sestavování společného menu. */
function pr_sp_konfigurace(mysqli $db, int $branch): ?array
{
    $tables = ['pr_sp_suroviny', 'pr_sp_vyrobky', 'pr_sp_receptury', 'pr_sp_mapovani', 'pr_sp_zavozy'];
    $result = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('" . implode("','", $tables) . "')");
    if ($result->num_rows !== count($tables)) { return null; }
    $config = [];
    foreach (['suroviny', 'vyrobky', 'receptury', 'mapovani', 'zavozy'] as $name) {
        $sql = 'SELECT * FROM pr_sp_' . $name;
        if (in_array($name, ['receptury', 'mapovani', 'zavozy'], true)) {
            $stmt = $db->prepare($sql . ' WHERE id_pob=? ORDER BY platnost_od,id_' . ['receptury'=>'receptura','mapovani'=>'mapovani','zavozy'=>'zavoz'][$name]);
            $stmt->bind_param('i', $branch); $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        } else { $rows = $db->query($sql)->fetch_all(MYSQLI_ASSOC); }
        $config[$name] = $rows;
    }
    $config['branch'] = $branch;
    return $config;
}

/** Indexy podle ID drží jednotky a názvy mimo výpočetní logiku. */
function pr_sp_index(array $rows, string $key): array
{
    $out = [];
    foreach ($rows as $row) { $out[(int)$row[$key]] = $row; }
    return $out;
}
