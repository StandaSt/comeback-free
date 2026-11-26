<?php
/* Co-Tým: krátkodobé obnovení rozepsaných formulářů po odmítnutí zápisu. */
declare(strict_types=1);

/** Návrh je vázaný na přihlášený účet, úkol a konkrétní akci. */
function uk_tym_rozepsano_ulozit(array $actor, int $id, array $data): void
{
    $action = $data['akce'] ?? '';
    if ($id < 1 || !in_array($action, ['komentar','postup','dokoncit'], true) || !is_string($data['obsah'] ?? null)) return;
    $_SESSION['uk_tym_rozepsano'][$id] = [
        'ucet'=>uk_tym_klic($actor), 'do'=>time()+1800, 'akce'=>$action,
        'prideleni'=>(int)($data['prideleni'] ?? 0),
        'rozhodnuti'=>is_string($data['rozhodnuti'] ?? null) ? $data['rozhodnuti'] : '',
        'obsah'=>mb_substr($data['obsah'], 0, 10000),
        'procenta'=>is_scalar($data['procenta'] ?? null) ? mb_substr((string)$data['procenta'], 0, 8) : '',
    ];
    $_SESSION['uk_tym_rozepsano'] = array_slice($_SESSION['uk_tym_rozepsano'], -10, null, true);
}

/** Po opětovném načtení zůstává návrh do úspěšného uložení nebo vypršení. */
function uk_tym_rozepsano(array $actor, int $id): array
{
    $draft = $_SESSION['uk_tym_rozepsano'][$id] ?? [];
    if (($draft['ucet'] ?? null) === uk_tym_klic($actor) && ($draft['do'] ?? 0) > time()) return $draft;
    unset($_SESSION['uk_tym_rozepsano'][$id]);
    return [];
}
