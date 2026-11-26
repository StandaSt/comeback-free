<?php
declare(strict_types=1);
/* Ověřuje jedinečnost platných HR e-mailů a telefonů před založením či úpravou zaměstnance; historické kontakty ponechává. */

/** Sjednotí zápisy téhož čísla pro porovnání, aniž by měnila uložený kontakt. */
function hr_kontakt_telefon_klic(string $telefon): string
{
    $cislice = preg_replace('/[^0-9]+/', '', trim($telefon)) ?? '';
    if ($cislice === '') return '';
    $mezinarodni = str_starts_with(trim($telefon), '+') || str_starts_with($cislice, '00');
    if (str_starts_with($cislice, '00')) $cislice = substr($cislice, 2);
    // České číslo bez předvolby má stejný klíč jako +420 i starší zápis 420 bez plus.
    if (!$mezinarodni && strlen($cislice) === 9) $cislice = '420' . $cislice;
    return '+' . $cislice;
}

/** Čte a zamyká kontakty uvnitř transakce volajícího; vlastní osoba není duplicitou, neaktivní osoby se nevylučují. */
function hr_kontakty_overit(mysqli $db, int $idPerson, string $email, array $telefony): void
{
    $emailKlic = strtolower(trim($email));
    $telefonKlice = [];
    foreach ($telefony as $telefon) {
        $klic = hr_kontakt_telefon_klic((string)$telefon);
        if ($klic === '') continue;
        if (isset($telefonKlice[$klic])) {
            throw new CbUserVisibleException('Stejný telefon je vyplněný vícekrát. Ponechte jej pouze v jednom poli.');
        }
        $telefonKlice[$klic] = true;
    }

    // Stejné pořadí zámků v obou ukládacích cestách brání souběžné kontrole nad starými hodnotami.
    // Procházíme primární index i kvůli zámkům mezer při transakční izolaci REPEATABLE READ.
    $result = $db->query('SELECT id_person, email FROM hr_email FORCE INDEX (PRIMARY) WHERE platny=1 ORDER BY id_email FOR UPDATE');
    try {
        while ($row = $result->fetch_assoc()) {
            if ((int)$row['id_person'] === $idPerson || $emailKlic === '') continue;
            if (strtolower(trim((string)$row['email'])) === $emailKlic) {
                throw new CbUserVisibleException('Tento e-mail už je v HR použitý u jiné osoby (ID ' . (int)$row['id_person'] . ').');
            }
        }
    } finally {
        $result->free();
    }

    // Porovnáváme skutečný telefon i u starších záznamů bez vyplněného normalizovaného sloupce.
    $result = $db->query('SELECT id_person, telefon FROM hr_telefon FORCE INDEX (PRIMARY) WHERE platny=1 ORDER BY id_telefon FOR UPDATE');
    try {
        while ($row = $result->fetch_assoc()) {
            if ((int)$row['id_person'] === $idPerson) continue;
            $klic = hr_kontakt_telefon_klic((string)$row['telefon']);
            if ($klic !== '' && isset($telefonKlice[$klic])) {
                throw new CbUserVisibleException('Tento telefon už je v HR použitý u jiné osoby (ID ' . (int)$row['id_person'] . ').');
            }
        }
    } finally {
        $result->free();
    }
}
