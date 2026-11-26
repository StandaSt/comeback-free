<?php
/* Co-Tým: příjemci a texty pracovních upozornění ukládaných spolu s akcí. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';

/** Příjemcem je účet určený typem a ID. Klíč události chrání opakovaný zápis. */
function uk_tym_oznameni(mysqli $db, array $actor, int $task, string $kind, string $key, array $people, ?int $branch = null): void
{
    $message = [
        'zadani' => 'V Co-Týmu máte nově přidělený úkol.',
        'projekt_zadani' => 'V Co-Týmu máte nově přidělený projekt.',
        'odevzdano' => 'Úkol byl odevzdán ke kontrole.',
        'odevzdana_vetev' => 'Předaná práce byla odevzdána ke kontrole.',
        'potvrzena_vetev' => 'Odevzdání předané práce bylo potvrzeno.',
        'uzavrit' => 'Dokončení úkolu bylo potvrzeno.',
        'vratit' => 'Práce byla vrácena k dopracování.',
        'zrusit' => 'Úkol byl uzavřen bez dokončení.',
        'prijmout' => 'Řešitel přijal přidělenou práci.',
        'postup' => 'V úkolu je nový záznam o práci.',
        'komentar' => 'V úkolu je nová zpráva.',
        'priloha' => 'V úkolu je nová příloha.',
        'uprava' => 'Zadání nebo termín úkolu se změnil.',
    ][$kind];
    $unique = [];
    foreach ($people as $person) {
        if (!uk_tym_je($actor, (int)$person['typ'], (int)$person['id'])) {
            $unique[uk_tym_klic($person)] = $person;
        }
    }
    if (!$unique) return;

    // Dávka neobsahuje název, popis ani osobní údaje z úkolu.
    $params = [];
    foreach ($unique as $person) {
        array_push($params, $key, (int)$person['id'], (int)$person['typ'], $task, $branch, $kind, 'Co-Tým', $message);
    }
    $rows = implode(',', array_fill(0, count($unique), '(?,?,?,?,?,?,?,?)'));
    uk_sql($db, 'INSERT INTO uk_upozorneni(klic,uzivatel,uzivatel_typ,zadani,prideleni,druh,nadpis,obsah) VALUES '.$rows.' ON DUPLICATE KEY UPDATE id=id', $params);
}

/** Aktivní účastníci zadaných větví, bez historicky odebraných členů. */
function uk_tym_aktivni_osoby(array $context, array $branches): array
{
    $lookup = array_fill_keys($branches, true);
    $people = [];
    foreach ($context['ucastnici'] as $member) {
        if ($member['odebran'] === null && isset($lookup[(int)$member['prideleni']])) {
            $people[] = ['typ'=>(int)$member['uzivatel_typ'], 'id'=>(int)$member['uzivatel']];
        }
    }
    return $people;
}

/** Společné zprávy a zprávy větve mají stejná pravidla jako historie a přílohy. */
function uk_tym_oznamit_zmenu(mysqli $db, array $actor, array $context, string $kind, ?int $branch = null): void
{
    $task = $context['zadani'];
    $project = $context['projekt'];
    $ids = [];
    foreach ($context['prideleni'] as $assignment) {
        if ((int)$assignment['zadani'] === (int)$task['id'] || ($project && (int)$assignment['zadani'] === (int)$project['id'])) {
            $ids[] = (int)$assignment['id'];
        }
    }
    $people = uk_tym_aktivni_osoby($context, $ids);
    $people[] = ['typ'=>(int)$task['zadavatel_typ'], 'id'=>(int)$task['zadavatel']];
    if ($project) $people[] = ['typ'=>(int)$project['zadavatel_typ'], 'id'=>(int)$project['zadavatel']];
    $eligible = [];
    foreach ($people as $person) {
        $key = uk_tym_klic($person);
        if (isset($eligible[$key])) continue;
        $access = uk_tym_opravneni($person, $task, $project, $context['prideleni'], $context['ucastnici']);
        $eligible[$key] = $access['vidi'] && uk_tym_obsah_viditelny($access, $branch) ? $person : false;
    }
    uk_tym_oznameni($db, $actor, (int)$task['id'], $kind, 'tym:'.$task['id'].':'.((int)$task['verze']+1).':'.$kind, array_filter($eligible), $branch);
}
