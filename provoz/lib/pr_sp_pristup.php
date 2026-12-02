<?php
// Přístup ke Spotřebě: role 5/7 čtou MAIN, aktivní právo 224 dovoluje přehled i editaci v povoleném rozsahu.
declare(strict_types=1);

/** Přijímá role ze session i mapu rolí z aktuálního čtení práv. */
function pr_sp_role_ids(array $roles): array
{
    $ids=[];
    foreach ($roles as $id=>$role) { $ids[]=is_array($role)?(int)($role['id_role']??0):(int)$id; }
    return array_values(array_unique($ids));
}

/** Editor vyžaduje skutečně přidělené aktivní právo; vypnutí kontroly práva není udělení editace. */
function pr_sp_zapis_prava(array $data): bool
{
    $states=$data['prava_stav']??[]; $rights=$data['prava']??[];
    return array_key_exists(200,$states) && ((int)$states[200]===0 || isset($rights[200]))
        && (int)($states[224]??0)===1 && isset($rights[224]);
}

/** MAIN je automatický přístup rolí 5/7 i bez nového práva ve starší relaci. */
function pr_sp_ma_pravo(): bool
{
    if (!isset($_SESSION['prava_stav'][200]) || !function_exists('cb_pravo_ma') || !cb_pravo_ma(200)) { return false; }
    return pr_sp_zapis_prava($_SESSION) || array_intersect([5,7],pr_sp_role_ids($_SESSION['cb_user']['roles']??[]))!==[];
}

/** Automatický přístup vedoucího k MAIN sám o sobě nezpřístupní editor. */
function pr_sp_muze_editovat(): bool
{
    return pr_sp_zapis_prava($_SESSION);
}

/** Stejná čistá pravidla platí pro čtení i editaci, bez rozšíření rozsahem jiného práva. */
function pr_sp_vyber_pobocek(array $rows, array $roles, int $firm, array $companies, bool $has224): array
{
    if ($firm<=0) { return []; }
    $roles=pr_sp_role_ids($roles); $role=$roles===[]?0:min($roles); $out=[];
    $mainOnly=pr_sp_pouze_main($roles,$has224);
    foreach ($rows as $row) {
        $own=(int)$row['id_firma']===$firm;
        $allowed=$mainOnly ? $own && !empty($row['main']) : ($has224 && match($role) {
            1,2=>in_array((int)$row['id_firma'],$companies,true),
            4=>$own,
            3,5,7=>$own && !empty($row['assigned']),
            default=>false,
        });
        if ($allowed) { $id=(int)$row['id_pob']; $out[$id]=['id'=>$id,'name'=>(string)$row['nazev'],'main'=>!empty($row['main'])]; }
    }
    return $out;
}

/** Automatický rozsah vedoucího bez manažerského práva tvoří jeho pracovní MAIN. */
function pr_sp_pouze_main(array $roleIds, bool $has224): bool
{
    return !$has224 && array_intersect([5,7],$roleIds)!==[];
}

/** Server vždy ověří pobočku nezávisle na tom, co nabízí přepínač. */
function pr_sp_over_pobocku(array $branches, int $branch): void
{
    if ($branch <= 0 || !isset($branches[$branch])) {
        throw new InvalidArgumentException('K této pobočce nemáte přístup.');
    }
}

/** Editor znovu načte povolené pobočky; ID z formuláře nesmí rozšířit čtecí rozsah. */
function pr_sp_over_editaci(mysqli $db, int $branch): void
{
    if (!pr_sp_muze_editovat()) { throw new RuntimeException('Pro změnu receptur potřebujete právo 224.', 403); }
    require_once __DIR__ . '/../db/pr_sp_pristup.php';
    $user = (int)($_SESSION['cb_user']['id_user'] ?? 0);
    if (!isset(pr_sp_pristup_nacti($db,$user)[$branch])) {
        throw new RuntimeException('Receptury lze měnit pouze u povolené pobočky.', 403);
    }
}
