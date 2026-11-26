<?php
/* Co-Tým: odevzdání práce ve větvi, kontrola delegací a uzavření celého zadání. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zapis.php';
require_once __DIR__.'/uk_tym_oznameni.php';
require_once __DIR__.'/uk_tym_vetve_stav.php';

/** Odevzdání a kontrola sdílejí zámek se změnami obsazení a zápisy práce. */
function uk_tym_dokoncit(mysqli $db, array $actor, array $data): int
{
    return uk_tym_zmenit($db, $actor, $data, static function (array $task, array $context) use ($db, $actor, $data): void {
        $id = (int)$task['id'];
        $branch = (int)($data['prideleni'] ?? 0);
        $action = (string)($data['rozhodnuti'] ?? 'odevzdat');
        $text = uk_text($data, 'obsah', 4000);
        $branches = uk_tym_vetve_stav($context);
        $selected = $branches[$branch] ?? null;
        $author = ['typ'=>(int)$task['zadavatel_typ'], 'id'=>(int)$task['zadavatel']];
        $key = 'tym-stav:'.$id.':'.((int)$task['verze']+1);

        if ($task['typ'] === 'projekt' && in_array($action, ['odevzdat','uzavrit','zrusit'], true)) {
            foreach ($context['ukoly'] as $child) {
                if ($child['projekt_id'] && $child['stav'] !== 'uzavreno') {
                    throw new DomainException('Nejdříve uzavřete všechny úkoly projektu.');
                }
            }
        }

        if ($action === 'odevzdat') {
            uk_tym_vyzaduj_pravo($actor, $task['typ'] === 'projekt' ? 'resi_projekty' : 'resi_ukoly');
            uk_tym_vlastni_prideleni($actor, $context, $branch);
            if (!uk_tym_vetev_k_odevzdani($branches, $branch)) {
                throw new DomainException('K odevzdání musí práci přijmout všichni spoluřešitelé a předaná práce musí být potvrzená.');
            }
            uk_sql($db, "UPDATE uk_prideleni SET stav='hotovo' WHERE id=?", [$branch]);
            $branches[$branch]['stav'] = 'hotovo';
            uk_sql($db, 'UPDATE uk_zadani SET posledni_prace=NOW() WHERE id=?', [$id]);
            if (uk_tym_cely_odevzdan($branches)) {
                uk_sql($db, "UPDATE uk_zadani SET stav='hotovo',procenta=100,procenta_rucne=NULL WHERE id=?", [$id]);
                uk_tym_oznameni($db, $actor, $id, 'odevzdano', $key, [$author]);
            } else {
                $issuer = ['typ'=>(int)$selected['zadal_typ'], 'id'=>(int)$selected['zadal']];
                uk_tym_oznameni($db, $actor, $id, 'odevzdana_vetev', $key, [$issuer, $author], $branch);
            }
        } elseif ($action === 'potvrdit_vetev' || $action === 'vratit') {
            if (!$selected || !uk_tym_kontroluje_vetev($actor, $context, $selected)) {
                throw new DomainException('Toto odevzdání nemůžete zkontrolovat.');
            }
            if ($action === 'potvrdit_vetev') {
                if (!$selected['nadrazene_id'] || $selected['stav'] !== 'hotovo') {
                    throw new DomainException('Potvrdit lze jen odevzdanou delegaci.');
                }
                uk_sql($db, "UPDATE uk_prideleni SET stav='uzavreno',uzavreno=NOW() WHERE id=?", [$branch]);
            } else {
                if (!uk_tym_vetev_vratitelna($branches, $branch)) {
                    throw new DomainException('Nejdříve vraťte k dopracování nadřazenou odevzdanou práci.');
                }
                uk_tym_vratit_vetev($db, $task, $data, $branch);
            }
            $kind = $action === 'vratit' ? 'vratit' : 'potvrzena_vetev';
            uk_tym_oznameni($db, $actor, $id, $kind, $key, uk_tym_aktivni_osoby($context, [$branch]), $branch);
        } elseif ($action === 'uzavrit' || $action === 'zrusit') {
            if ($branch || !$context['pristup']['plny']) throw new DomainException('Celé zadání kontroluje jeho zadavatel.');
            if ($action === 'uzavrit' && ($task['stav'] !== 'hotovo' || !uk_tym_cely_odevzdan($branches))) {
                throw new DomainException('Nejdříve dokončete kontrolu všech přidělení.');
            }
            uk_sql($db, "UPDATE uk_zadani SET stav='uzavreno',procenta_rucne=NULL WHERE id=?", [$id]);
            uk_tym_oznameni($db, $actor, $id, $action, $key, uk_tym_aktivni_osoby($context, array_keys($branches)));
        } else {
            throw new DomainException('Neplatné rozhodnutí.');
        }
        $meta = $action === 'vratit' && $task['stav'] === 'hotovo'
            ? ['predtim'=>(int)($task['procenta_rucne']??$task['procenta']), 'procenta'=>(int)$data['procenta']]
            : [];
        uk_tym_historie($db, $id, $actor, $action, $text, $meta, $branch ?: null);
    });
}

/** Vrácení znovu otevře vybranou větev a při vrácení celku eviduje zvolený postup. */
function uk_tym_vratit_vetev(mysqli $db, array $task, array $data, int $branch): void
{
    $id = (int)$task['id'];
    if ($task['stav'] === 'hotovo') {
        $pct = filter_var($data['procenta'] ?? null, FILTER_VALIDATE_INT);
        if ($pct === false || $pct < 0 || $pct > 100) throw new DomainException('Při vrácení potvrďte postup od 0 do 100 %.');
        uk_sql($db, "UPDATE uk_zadani SET stav='resi',procenta=?,procenta_rucne=NULL,posledni_prace=NOW() WHERE id=?", [$pct, $id]);
    } else {
        uk_sql($db, 'UPDATE uk_zadani SET posledni_prace=NOW() WHERE id=?', [$id]);
    }
    uk_sql($db, "UPDATE uk_prideleni SET stav='resi',uzavreno=NULL WHERE id=?", [$branch]);
    // Po vrácení už stará výzva ke kontrole nemá význam.
    uk_sql($db, "UPDATE uk_upozorneni SET odeslano=NOW(),chyba='Odevzdání bylo vráceno' WHERE zadani=? AND odeslano IS NULL AND (druh='odevzdano' OR (druh IN ('odevzdana_vetev','odevzdat') AND prideleni=?))", [$id, $branch]);
}
