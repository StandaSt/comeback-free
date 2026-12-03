<?php
declare(strict_types=1);

/* Ucel: Sdili casove zarazeni pobocky do pracovni oblasti mezi HR a Provozem.
 * Volajici overuje pravo a vlastni transakci; zde se zamykaji vazby a chrani historie i MAIN osob.
 */
require_once __DIR__ . '/hr_mista_prace.php';
require_once __DIR__ . '/firemni_pristup.php';

// Po zmene overime kazdou hranici ucinnosti, ne jen dnesni stav; intervaly jsou uzavrene vcetne posledniho dne.
function cb_hr_mista_over_casovou_osu(mysqli $db, int $idPerson, string $od): void
{
    $dates=[$od=>true];
    foreach (['hr_misto_vykonu_prace','hr_pracoviste_main','hr_slot','hr_funkce'] as $table) {
        $stmt=$db->prepare("SELECT platnost_od,platnost_do FROM $table WHERE id_person=? AND platny=1");
        $stmt->bind_param('i',$idPerson); $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            if (!empty($row['platnost_od']) && $row['platnost_od']>=$od) $dates[$row['platnost_od']]=true;
            if (!empty($row['platnost_do']) && $row['platnost_do']>=$od && $row['platnost_do']<'9999-12-31') {
                $dates[(new DateTimeImmutable($row['platnost_do']))->modify('+1 day')->format('Y-m-d')]=true;
            }
        }
        $stmt->close();
    }
    // Budouci presun pobocky mezi oblastmi je rovnez hranici pokryti MAIN.
    $result=$db->query('SELECT platnost_od,platnost_do FROM pobocka_oblast_prace WHERE platny=1 AND zruseno IS NULL');
    foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
        if ($row['platnost_od']>=$od) $dates[$row['platnost_od']]=true;
        if ($row['platnost_do']!==null && $row['platnost_do']>=$od && $row['platnost_do']<'9999-12-31') {
            $dates[(new DateTimeImmutable($row['platnost_do']))->modify('+1 day')->format('Y-m-d')]=true;
        }
    }
    $result->free(); ksort($dates);
    foreach (array_keys($dates) as $date) {
        $errors=cb_hr_zarazeni_chyby($db,$idPerson,$date);
        // Rozpracovana karta bez slotu i pozice musi jit doplnovat po blocich; rozpor existujicich vazeb nepovolime.
        $errors=array_values(array_diff($errors,['Chybí pracovní slot nebo manažerská pozice.']));
        if ($errors!==[]) throw new CbUserVisibleException('Chyba od '.(new DateTimeImmutable($date))->format('d.m.Y').': '.implode(' ',$errors));
    }
}

// Nezmenena oblast nevytvari verzi; novy presun nesmi prepsat uz naplanovanou budoucnost.
function cb_hr_pobocka_oblast_plan(array $rows, int $region, string $od): array
{
    $plan = cb_hr_casovy_plan($rows, cb_hr_den($od), 'id_pobocka_oblast_prace');
    $current = $plan['puvodni'];
    $plan['zmena'] = !$current || (int)$current['id_oblast_prace'] !== $region;
    if (!$plan['zmena']) return $plan;
    foreach ($rows as $row) {
        if ((int)$row['platny'] !== 1 || !empty($row['zruseno'])) continue;
        if ($row['platnost_od'] > $od || ($row['platnost_do'] !== null && $row['platnost_do'] >= $od)) {
            throw new CbUserVisibleException('Pobočka má již naplánovanou změnu oblasti.');
        }
    }
    return $plan;
}

// Uklada novou verzi v transakci volajiciho; firemni rozsah a kontrola MAIN plati pro oba moduly.
function cb_hr_pobocka_oblast_ulozit(mysqli $db, int $branch, int $region, string $od, int $idUser, bool $vcetneNeaktivnich = false): void
{
    $od = cb_hr_den($od);
    $firms=implode(',',array_map('intval',cb_firemni_pristup_firmy($db,$idUser,true)))?:'0';
    $db->query('SELECT id_oblast_prace FROM cis_oblast_prace ORDER BY id_oblast_prace FOR UPDATE')->free();
    $aktivniSql = $vcetneNeaktivnich ? '' : ' AND aktivni=1';
    $stmt=$db->prepare("SELECT id_pob FROM pobocka WHERE id_pob=?$aktivniSql AND id_firma IN ($firms) FOR UPDATE");
    $stmt->bind_param('i',$branch); $stmt->execute(); $ok=$stmt->get_result()->num_rows===1; $stmt->close();
    if (!$ok) throw new CbUserVisibleException('Pobočka není v povoleném firemním rozsahu.');
    if ($db->query('SELECT 1 FROM cis_oblast_prace WHERE aktivni=1 AND id_oblast_prace='.(int)$region)->num_rows!==1) throw new CbUserVisibleException('Vyberte aktivní oblast.');
    $stmt=$db->prepare('SELECT * FROM pobocka_oblast_prace WHERE id_pob=? AND platny=1 AND zruseno IS NULL ORDER BY platnost_od FOR UPDATE');
    $stmt->bind_param('i',$branch); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    $plan = cb_hr_pobocka_oblast_plan($rows, $region, $od);
    if (!$plan['zmena']) return;
    $current = $plan['puvodni'];
    if ($current) {
        $key=(int)$current['id_pobocka_oblast_prace'];
        if ($current['platnost_od']===$od) $db->query("UPDATE pobocka_oblast_prace SET platny=0,zruseno=NOW() WHERE id_pobocka_oblast_prace=$key");
        else {
            $pred=(new DateTimeImmutable($od))->modify('-1 day')->format('Y-m-d');
            $stmt=$db->prepare('UPDATE pobocka_oblast_prace SET platnost_do=? WHERE id_pobocka_oblast_prace=?'); $stmt->bind_param('si',$pred,$key); $stmt->execute(); $stmt->close();
        }
    }
    $stmt=$db->prepare('INSERT INTO pobocka_oblast_prace(id_pob,id_oblast_prace,platnost_od,id_user_zadal) VALUES(?,?,?,?)');
    $stmt->bind_param('iisi',$branch,$region,$od,$idUser); $stmt->execute(); $stmt->close();
    // Uzavrena historie a neaktivni osoby nesmeji blokovat dnesni zmenu oblasti pobocky.
    $stmt=$db->prepare('SELECT DISTINCT m.id_person FROM hr_pracoviste_main m JOIN hr_person p ON p.id_person=m.id_person
        WHERE m.id_pob=? AND m.platny=1 AND m.zruseno IS NULL AND p.aktivni=1 AND p.testovaci=0
        AND (m.platnost_do IS NULL OR m.platnost_do>=?)');
    $stmt->bind_param('is',$branch,$od); $stmt->execute(); $people=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    foreach ($people as $person) { cb_hr_osobu_zamkni($db,(int)$person['id_person']); cb_hr_mista_over_casovou_osu($db,(int)$person['id_person'],$od); }
}
