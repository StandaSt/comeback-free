<?php
declare(strict_types=1);
/* Účel: Upozorní na končící dokumenty a při odesílání chrání jejich evidenci před souběžným mazáním. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$args = array_slice($argv, 1);
if (!in_array($args, [[], ['--dry-run'], ['--odeslat']], true)) {
    fwrite(STDERR, "Použití: php hr_dokumenty_pripominka.php [--dry-run|--odeslat]\n");
    exit(2);
}
$apply = $args === ['--odeslat'];
require_once __DIR__.'/../../common/lib/app.php';
require_once __DIR__.'/../../common/lib/system.php';
require_once __DIR__.'/../hr_db/hr_zamestnanci_pristup.php';
require_once __DIR__.'/../hr_lib/hr_dokumenty_sprava.php';
require_once __DIR__.'/../../common/notifikace/info_odesilac.php';
$PROSTREDI = $apply ? 'SERVER' : 'LOCAL';
try {
    if ($apply) {
        require_once __DIR__.'/../hr_lib/hr_dokumenty_zamek.php';
        $documentLock = hr_dokumenty_zamek();
    }
    $db = db();
    if (!$apply) $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    if (!hr_dokumenty_sprava_pripravena($db)) {
        echo "Připomínky čekají na migraci dokumentů HR.\n";
        exit;
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Prague'));
    $from = $today->format('Y-m-d');
    $to = $today->modify('+30 days')->format('Y-m-d');
    $stmt = $db->prepare('SELECT d.id_dokument,d.verze,d.id_person,d.platnost_do FROM hr_dokument d
        JOIN hr_person p ON p.id_person=d.id_person AND p.testovaci=0 AND p.aktivni=1
        WHERE d.platny=1 AND d.zruseno IS NULL AND d.platnost_do BETWEEN ? AND ? ORDER BY d.platnost_do');
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $documents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $scopes = [];
    if ($documents) {
        $users = $db->query('SELECT DISTINCT p.id_user FROM hr_person p JOIN user u ON u.id_user=p.id_user
            WHERE p.aktivni=1 AND p.testovaci=0 AND EXISTS(SELECT 1 FROM hr_pristupovy_profil r WHERE r.id_person=p.id_person)')->fetch_all(MYSQLI_ASSOC);
        foreach ($users as $user) {
            $id = (int)$user['id_user'];
            $rights = cb_db_prava_cti($db, $id);
            foreach ([300,301,307] as $right) {
                $state = $rights['prava_stav'][$right] ?? null;
                if ($state === null || ($state === 1 && !isset($rights['prava'][$right]))) continue 2;
            }
            $scopes[$id] = hr_zamestnanci_pobocka_sql($db, $id);
        }
    }
    $matches = 0;
    $visibility = [];
    foreach ($documents as $document) {
        $person = (int)$document['id_person'];
        foreach ($scopes as $user=>$scope) {
            // Na kartě může končit více příloh, osobní rozsah stačí pro tuto dvojici ověřit jednou.
            $visible = $visibility[$person][$user] ??= $db->query("SELECT 1 FROM hr_person p WHERE p.id_person={$person} AND {$scope}")->num_rows === 1;
            if (!$visible) continue;
            $matches++;
            if (!$apply) continue;
            // Do upozornění ani na zamčenou obrazovku nepřenášíme názvy souborů ani osobní údaje.
            $key = 'hr-dokument:'.$document['id_dokument'].':'.$document['verze'].':'.$document['platnost_do'].':'.$user;
            cb_info_odeslat([$user], 'hr_dokument_platnost', 'Končí platnost dokumentu HR',
                'V HR je dokument, jehož platnost skončí nejpozději za 30 dní. Podrobnosti uvidíte po přihlášení v přehledu dokumentů.',
                [], null, cb_root_url('index.php?m=hr&page=dokumenty&konci=1'), '', $key, false);
        }
    }
    if (!$apply) $db->rollback();
    echo json_encode(['rezim'=>$apply?'odeslani':'pouze_cteni','dokumenty'=>count($documents),'pripominky'=>$matches], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
