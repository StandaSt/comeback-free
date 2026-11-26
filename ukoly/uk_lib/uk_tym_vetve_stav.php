<?php
/* Co-Tým: pracovní stavy aktivních přidělení a pravidla jejich kontroly. */
declare(strict_types=1);

/** Historické větve bez aktivního řešitele se do dokončení nezapočítávají. */
function uk_tym_vetve_stav(array $context): array
{
    $members = [];
    foreach ($context['ucastnici'] as $member) {
        if ($member['odebran'] === null) $members[(int)$member['prideleni']][] = $member;
    }
    $branches = [];
    foreach ($context['prideleni'] as $branch) {
        $id = (int)$branch['id'];
        if ((int)$branch['zadani'] !== (int)$context['zadani']['id'] || empty($members[$id])) continue;
        $branches[$id] = $branch + ['clenove'=>$members[$id]];
    }
    return $branches;
}

/** Spoluřešitelé práci nejprve přijmou a delegace musejí projít kontrolou. */
function uk_tym_vetev_k_odevzdani(array $branches, int $id): bool
{
    if (($branches[$id]['stav'] ?? null) !== 'resi') return false;
    foreach ($branches[$id]['clenove'] as $member) {
        if ($member['prijato'] === null) return false;
    }
    foreach ($branches as $branch) {
        if ((int)$branch['nadrazene_id'] === $id && $branch['stav'] !== 'uzavreno') return false;
    }
    return true;
}

/** Celek čeká na kontrolu po odevzdání přímé práce a potvrzení všech delegací. */
function uk_tym_cely_odevzdan(array $branches): bool
{
    $root = false;
    foreach ($branches as $branch) {
        $delegated = (bool)$branch['nadrazene_id'];
        if ($branch['stav'] !== ($delegated ? 'uzavreno' : 'hotovo')) return false;
        $root = $root || !$delegated;
    }
    return $root;
}

/** Delegaci může zkontrolovat její zadavatel se stále platným přístupem. */
function uk_tym_kontroluje_vetev(array $actor, array $context, array $branch): bool
{
    return $context['pristup']['plny'] || (!empty($context['pristup']['vetve'][(int)$branch['id']])
        && uk_tym_je($actor, (int)$branch['zadal_typ'], (int)$branch['zadal']));
}

/** Po vrácení nadřazené práce může její řešitel otevřít i dříve potvrzenou delegaci. */
function uk_tym_vetev_vratitelna(array $branches, int $id): bool
{
    $branch = $branches[$id];
    if ($branch['stav'] === 'hotovo') return true;
    if ($branch['stav'] !== 'uzavreno' || !$branch['nadrazene_id']) return false;
    $visited = [$id=>true];
    for ($parent=(int)$branch['nadrazene_id']; isset($branches[$parent]); $parent=(int)$branches[$parent]['nadrazene_id']) {
        if (isset($visited[$parent]) || !in_array($branches[$parent]['stav'], ['resi','nabidnuto'], true)) return false;
        $visited[$parent] = true;
    }
    return true;
}
