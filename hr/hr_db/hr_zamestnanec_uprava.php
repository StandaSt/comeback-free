<?php
declare(strict_types=1);

/* Audit HR se potvrzuje spolecne se zmenou; neuspesny pokus zustava odlisnou udalosti. */
require_once __DIR__ . '/../hr_lib/hr_audit.php';

/*
 * Ucel souboru: Uklada osobni a kontaktni udaje zamestnance; pristupovou roli zde nikdy nemeni.
 * Pohlavi overuje proti ciselniku a uklada jeho ID, vcetne volby Neuvedeno (0).
 * Cil ulozeni musi spadat do jednotneho osobniho rozsahu HR.
 * Hlavní telefon přijímá mezinárodní předvolbu, česká čísla zachovává jako devět číslic.
 * Před změnou odmítá e-mail či telefon použitý v platných HR kontaktech jiné osoby.
 * ŘP skupiny B vyžaduje platné datum; nové osobní verze zachovávají číslo průkazu a ostatní skupiny.
 */
require_once __DIR__ . '/hr_zamestnanci_pristup.php';
require_once __DIR__ . '/../hr_lib/telefon.php';
require_once __DIR__ . '/hr_kontakty_duplicity.php';

/** Ověří osobní údaje včetně mezinárodního telefonu a uloží nové verze změněných kontaktů. */
function hr_update_employee_basic_data(mysqli $db, int $idPerson, array $data, int $zadalUser): void
{
    if ($idPerson <= 0 || $zadalUser <= 0) {
        throw new CbUserVisibleException('Chybí zaměstnanec nebo platné přihlášení. Obnovte stránku a zkuste to znovu.');
    }
    hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);

    $titulPred = trim((string)($data['titul_pred'] ?? ''));
    $jmeno = trim((string)($data['jmeno'] ?? ''));
    $druheJmeno = trim((string)($data['druhe_jmeno'] ?? ''));
    $prijmeni = trim((string)($data['prijmeni'] ?? ''));
    $rodnePrijmeni = trim((string)($data['rodne_prijmeni'] ?? ''));
    $titulZa = trim((string)($data['titul_za'] ?? ''));
    $osobniCislo = trim((string)($data['osobni_cislo'] ?? ''));
    $datumNarozeni = hr_employee_parse_birth_date((string)($data['datum_narozeni'] ?? ''));
    $rodneCislo = trim((string)($data['rodne_cislo'] ?? ''));
    $cisloObcanskehoPrukazu = trim((string)($data['cislo_obcanskeho_prukazu'] ?? ''));
    $mistoNarozeni = trim((string)($data['misto_narozeni'] ?? ''));
    $statniObcanstvi = trim((string)($data['statni_obcanstvi'] ?? ''));
    $zdrPoj = (int)($data['zdr_poj'] ?? 0);
    $pohlavi = hr_employee_gender_id($db, $data['pohlavi'] ?? null);
    $poznamka = trim((string)($data['poznamka'] ?? ''));
    $telefon = hr_telefon_sestav((string)($data['telefon_predvolba'] ?? '+420'), (string)($data['telefon'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $ridicskyPrukazB = (string)($data['ridicsky_prukaz_b'] ?? '') === '1';
    $ridicskyPrukazDatum = hr_employee_license_date((string)($data['ridicsky_prukaz_platnost_do'] ?? ''), $ridicskyPrukazB);

    if ($jmeno === '' || $prijmeni === '') {
        throw new CbUserVisibleException('Vyplňte jméno a příjmení.');
    }
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new CbUserVisibleException('E-mail nemá platný tvar.');
    }

    hr_audit_transaction_begin($db);
    try {
        // Případná duplicita vrátí celý formulář bez změny osobních údajů nebo historie kontaktů.
        hr_kontakty_overit($db, $idPerson, $email, [$telefon]);
        $stmt = $db->prepare('SELECT id_person, id_user FROM hr_person WHERE id_person = ? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('i', $idPerson);
        $stmt->execute();
        $person = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($person)) {
            throw new CbUserVisibleException('Zaměstnanec nebyl nalezen.');
        }
        $idUser = (int)($person['id_user'] ?? 0);
        if ($idUser > 0 && $email === '') {
            throw new CbUserVisibleException('U osoby s uživatelským účtem nesmí být hlavní e-mail prázdný.');
        }

        if ($osobniCislo !== '') {
            $stmt = $db->prepare('SELECT id_person FROM hr_person WHERE osobni_cislo = ? AND id_person <> ? LIMIT 1');
            $stmt->bind_param('si', $osobniCislo, $idPerson);
            $stmt->execute();
            $duplicate = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($duplicate)) {
                throw new CbUserVisibleException('Osobní číslo již patří jinému zaměstnanci.');
            }
        }

        if ($zdrPoj > 0) {
            $stmt = $db->prepare('SELECT id_pojistovna FROM hr_cis_pojistovny WHERE kod = ? AND aktivni = 1 LIMIT 1');
            $stmt->bind_param('i', $zdrPoj);
            $stmt->execute();
            $healthInsurer = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($healthInsurer)) {
                throw new CbUserVisibleException('Vyberte platnou zdravotní pojišťovnu.');
            }
        }

        $stmt = $db->prepare('SELECT * FROM hr_osobni_udaje WHERE id_person = ? AND platny = 1 ORDER BY id_osobni_udaje DESC LIMIT 1');
        $stmt->bind_param('i', $idPerson);
        $stmt->execute();
        $currentPersonal = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // Checkbox mění pouze přesnou skupinu B; například B1 či BE zůstávají samostatné.
        $puvodniSkupiny = trim((string)($currentPersonal['ridicsky_prukaz_skupiny'] ?? ''));
        $skupiny = preg_split('/[\s,;\/]+/u', $puvodniSkupiny, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $melB = count(array_filter($skupiny, static fn(string $skupina): bool => strcasecmp($skupina, 'B') === 0)) > 0;
        if ($ridicskyPrukazB !== $melB) {
            $skupiny = array_values(array_filter($skupiny, static fn(string $skupina): bool => strcasecmp($skupina, 'B') !== 0));
            if ($ridicskyPrukazB) $skupiny[] = 'B';
            $ridicskyPrukazSkupiny = $skupiny !== [] ? implode(', ', $skupiny) : null;
        } else {
            $ridicskyPrukazSkupiny = $puvodniSkupiny !== '' ? $puvodniSkupiny : null;
        }
        // Společnou platnost ostatních skupin nevymažeme odškrtnutím samotné skupiny B.
        $ridicskyPrukazPlatnost = $ridicskyPrukazB ? $ridicskyPrukazDatum
            : ($ridicskyPrukazSkupiny !== null ? ($currentPersonal['ridicsky_prukaz_platnost_do'] ?? null) : null);
        $ridicskyPrukazCislo = $currentPersonal['ridicsky_prukaz_cislo'] ?? null;

        $samePersonal = is_array($currentPersonal)
            && trim((string)($currentPersonal['titul_pred'] ?? '')) === $titulPred
            && trim((string)$currentPersonal['jmeno']) === $jmeno
            && trim((string)($currentPersonal['druhe_jmeno'] ?? '')) === $druheJmeno
            && trim((string)$currentPersonal['prijmeni']) === $prijmeni
            && trim((string)($currentPersonal['rodne_prijmeni'] ?? '')) === $rodnePrijmeni
            && trim((string)($currentPersonal['titul_za'] ?? '')) === $titulZa
            && (string)($currentPersonal['datum_narozeni'] ?? '') === $datumNarozeni
            && trim((string)($currentPersonal['rodne_cislo'] ?? '')) === $rodneCislo
            && trim((string)($currentPersonal['cislo_obcanskeho_prukazu'] ?? '')) === $cisloObcanskehoPrukazu
            && trim((string)($currentPersonal['misto_narozeni'] ?? '')) === $mistoNarozeni
            && trim((string)($currentPersonal['statni_obcanstvi'] ?? '')) === $statniObcanstvi
            && (int)($currentPersonal['zdr_poj'] ?? 0) === $zdrPoj
            && (int)($currentPersonal['pohlavi'] ?? -1) === $pohlavi
            && trim((string)($currentPersonal['poznamka'] ?? '')) === $poznamka
            && trim((string)($currentPersonal['ridicsky_prukaz_skupiny'] ?? '')) === (string)$ridicskyPrukazSkupiny
            && (string)($currentPersonal['ridicsky_prukaz_platnost_do'] ?? '') === (string)$ridicskyPrukazPlatnost;

        if (!$samePersonal) {
            if (is_array($currentPersonal)) {
                $idOsobniUdaje = (int)$currentPersonal['id_osobni_udaje'];
                $stmt = $db->prepare('UPDATE hr_osobni_udaje SET platny = 0, zruseno = NOW() WHERE id_osobni_udaje = ?');
                $stmt->bind_param('i', $idOsobniUdaje);
                $stmt->execute();
                $stmt->close();
            }

            $foto = is_array($currentPersonal) ? $currentPersonal['foto'] : null;
            $datumNarozeniDb = $datumNarozeni !== '' ? $datumNarozeni : null;
            $rodneCisloDb = $rodneCislo !== '' ? $rodneCislo : null;
            $cisloObcanskehoPrukazuDb = $cisloObcanskehoPrukazu !== '' ? $cisloObcanskehoPrukazu : null;
            $mistoNarozeniDb = $mistoNarozeni !== '' ? $mistoNarozeni : null;
            $statniObcanstviDb = $statniObcanstvi !== '' ? $statniObcanstvi : null;
            $zdrPojDb = $zdrPoj > 0 ? $zdrPoj : null;
            $pohlaviDb = $pohlavi;
            $stmt = $db->prepare('INSERT INTO hr_osobni_udaje (id_person, titul_pred, jmeno, druhe_jmeno, prijmeni, rodne_prijmeni, titul_za, foto, datum_narozeni, rodne_cislo, cislo_obcanskeho_prukazu, zdr_poj, statni_obcanstvi, misto_narozeni, pohlavi, poznamka, id_user_zadal, ridicsky_prukaz_cislo, ridicsky_prukaz_skupiny, ridicsky_prukaz_platnost_do, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1)');
            $types = 'i' . str_repeat('s', 10) . 'i' . str_repeat('s', 2) . 'isisss';
            $stmt->bind_param($types, $idPerson, $titulPred, $jmeno, $druheJmeno, $prijmeni, $rodnePrijmeni, $titulZa, $foto, $datumNarozeniDb, $rodneCisloDb, $cisloObcanskehoPrukazuDb, $zdrPojDb, $statniObcanstviDb, $mistoNarozeniDb, $pohlaviDb, $poznamka, $zadalUser, $ridicskyPrukazCislo, $ridicskyPrukazSkupiny, $ridicskyPrukazPlatnost);
            $stmt->execute();
            $stmt->close();
        }

        $osobniCisloDb = $osobniCislo !== '' ? $osobniCislo : null;
        $stmt = $db->prepare('UPDATE hr_person SET osobni_cislo = ? WHERE id_person = ?');
        $stmt->bind_param('si', $osobniCisloDb, $idPerson);
        $stmt->execute();
        $stmt->close();

        hr_update_employee_main_phone($db, $idPerson, $telefon, $zadalUser);
        hr_update_employee_main_email($db, $idPerson, $email, $zadalUser);
        hr_update_employee_address($db, $idPerson, $data, $zadalUser, 0, 'adresa_');
        hr_update_employee_address($db, $idPerson, $data, $zadalUser, 1, 'dorucovaci_');
        hr_update_employee_emergency_contact($db, $idPerson, $data, $zadalUser);
        hr_update_employee_bank_account($db, $idPerson, $data, $zadalUser);
        // Priznak kompletnosti se meni spolu s osobnimi a kontaktnimi udaji.
        hr_update_employee_completeness($db, $idPerson);

        hr_audit_transaction_commit($db);
        return;
    } catch (Throwable $e) {
        hr_audit_transaction_rollback($db);
        throw $e;
    }
}

function hr_update_employee_address(mysqli $db, int $idPerson, array $data, int $zadalUser, int $typ, string $prefix): void
{
    $address = [
        'ulice' => trim((string)($data[$prefix . 'ulice'] ?? '')),
        'cp' => trim((string)($data[$prefix . 'cp'] ?? '')),
        'mesto' => trim((string)($data[$prefix . 'mesto'] ?? '')),
        'psc' => trim((string)($data[$prefix . 'psc'] ?? '')),
        'stat' => trim((string)($data[$prefix . 'stat'] ?? '')),
    ];
    $stmt = $db->prepare('SELECT id_adresa, ulice, cp, mesto, psc, stat FROM hr_adresa WHERE id_person = ? AND typ = ? AND platny = 1 ORDER BY id_adresa DESC LIMIT 1');
    $stmt->bind_param('ii', $idPerson, $typ); $stmt->execute(); $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $same = is_array($current);
    foreach ($address as $key => $value) { $same = $same && trim((string)($current[$key] ?? '')) === $value; }
    if ($same) { return; }
    if (is_array($current)) { $id = (int)$current['id_adresa']; $stmt = $db->prepare('UPDATE hr_adresa SET platny = 0, zruseno = NOW() WHERE id_adresa = ?'); $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close(); }
    if (!array_filter($address, static fn(string $value): bool => $value !== '')) { return; }
    $stmt = $db->prepare('INSERT INTO hr_adresa (id_person, ulice, cp, mesto, psc, stat, typ, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1)');
    $stmt->bind_param('isssssii', $idPerson, $address['ulice'], $address['cp'], $address['mesto'], $address['psc'], $address['stat'], $typ, $zadalUser); $stmt->execute(); $stmt->close();
}

function hr_update_employee_emergency_contact(mysqli $db, int $idPerson, array $data, int $zadalUser): void
{
    $contact = ['jmeno' => trim((string)($data['nouzovy_jmeno'] ?? '')), 'vztah' => trim((string)($data['nouzovy_vztah'] ?? '')), 'telefon' => trim((string)($data['nouzovy_telefon'] ?? '')), 'email' => trim((string)($data['nouzovy_email'] ?? ''))];
    if (array_filter($contact, static fn(string $value): bool => $value !== '') && $contact['jmeno'] === '') { throw new CbUserVisibleException('U nouzového kontaktu vyplňte jméno.'); }
    if ($contact['email'] !== '' && filter_var($contact['email'], FILTER_VALIDATE_EMAIL) === false) { throw new CbUserVisibleException('E-mail nouzového kontaktu nemá platný tvar.'); }
    $stmt = $db->prepare('SELECT id_nouzovy_kontakt, jmeno, vztah, telefon, email FROM hr_nouzovy_kontakt WHERE id_person = ? AND platny = 1 AND hlavni = 1 ORDER BY id_nouzovy_kontakt DESC LIMIT 1');
    $stmt->bind_param('i', $idPerson); $stmt->execute(); $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $same = is_array($current); foreach ($contact as $key => $value) { $same = $same && trim((string)($current[$key] ?? '')) === $value; } if ($same) { return; }
    if (is_array($current)) { $id = (int)$current['id_nouzovy_kontakt']; $stmt = $db->prepare('UPDATE hr_nouzovy_kontakt SET platny = 0 WHERE id_nouzovy_kontakt = ?'); $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close(); }
    if ($contact['jmeno'] === '') { return; }
    $hlavni = 1; $stmt = $db->prepare('INSERT INTO hr_nouzovy_kontakt (id_person, jmeno, vztah, telefon, email, hlavni, platny, id_user_zadal, vytvoreno) VALUES (?, ?, ?, ?, ?, ?, 1, ?, NOW())');
    $stmt->bind_param('issssii', $idPerson, $contact['jmeno'], $contact['vztah'], $contact['telefon'], $contact['email'], $hlavni, $zadalUser); $stmt->execute(); $stmt->close();
}

function hr_update_employee_bank_account(mysqli $db, int $idPerson, array $data, int $zadalUser): void
{
    $account = ['cislo_uctu' => trim((string)($data['ucet_cislo'] ?? '')), 'kod_banky' => trim((string)($data['ucet_kod_banky'] ?? '')), 'iban' => trim((string)($data['ucet_iban'] ?? ''))];
    if (array_filter($account, static fn(string $value): bool => $value !== '') && $account['cislo_uctu'] === '') { throw new CbUserVisibleException('U bankovního účtu vyplňte číslo účtu.'); }
    $stmt = $db->prepare('SELECT id_bankovni_ucet, cislo_uctu, kod_banky, iban FROM hr_bankovni_ucet WHERE id_person = ? AND platny = 1 ORDER BY zmena DESC, id_bankovni_ucet DESC LIMIT 1');
    $stmt->bind_param('i', $idPerson); $stmt->execute(); $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $same = is_array($current); foreach ($account as $key => $value) { $same = $same && trim((string)($current[$key] ?? '')) === $value; } if ($same) { return; }
    $stmt = $db->prepare('UPDATE hr_bankovni_ucet SET platny = 0, zmena = NOW(), id_user_zadal = ? WHERE id_person = ? AND platny = 1'); $stmt->bind_param('ii', $zadalUser, $idPerson); $stmt->execute(); $stmt->close();
    if ($account['cislo_uctu'] === '') { return; }
    $hlavni = 1; $stmt = $db->prepare('INSERT INTO hr_bankovni_ucet (id_person, cislo_uctu, kod_banky, iban, hlavni, id_user_zadal, zadano, zmena, platny) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)');
    $stmt->bind_param('isssii', $idPerson, $account['cislo_uctu'], $account['kod_banky'], $account['iban'], $hlavni, $zadalUser); $stmt->execute(); $stmt->close();
}

/** Ověří skutečné datum platnosti ŘP; evidovat lze i již prošlý doklad. */
function hr_employee_license_date(string $value, bool $required): ?string
{
    if (!$required) return null;
    $value = preg_replace('/\s+/u', '', trim($value));
    $date = DateTimeImmutable::createFromFormat('!j.n.Y', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || !preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/D', $value) || (int)$date->format('Y') < 1000) {
        throw new CbUserVisibleException('U ŘP sk. B vyplňte platné datum platnosti do ve formátu DD.MM.RRRR.');
    }
    return $date->format('Y-m-d');
}

function hr_employee_parse_birth_date(string $value): string
{
    $value = str_replace(',', '.', trim($value));
    if ($value === '') {
        return '';
    }

    $date = DateTimeImmutable::createFromFormat('!d.m.Y', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('d.m.Y') !== $value || $date > new DateTimeImmutable('today')) {
        throw new CbUserVisibleException('Datum narození zadejte ve formátu DD.MM.RRRR.');
    }

    return $date->format('Y-m-d');
}

/** Zachová historii hlavního telefonu; předává se již ověřené číslo včetně zahraniční předvolby. */
function hr_update_employee_main_phone(mysqli $db, int $idPerson, string $telefon, int $zadalUser): void
{
    $stmt = $db->prepare('SELECT id_telefon, id_telefon_typ, telefon FROM hr_telefon WHERE id_person = ? AND platny = 1 AND hlavni = 1 ORDER BY id_telefon DESC LIMIT 1');
    $stmt->bind_param('i', $idPerson);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (is_array($current) && (string)$current['telefon'] === $telefon) {
        return;
    }
    if (is_array($current)) {
        $idTelefon = (int)$current['id_telefon'];
        $stmt = $db->prepare('UPDATE hr_telefon SET platny = 0, zruseno = NOW() WHERE id_telefon = ?');
        $stmt->bind_param('i', $idTelefon);
        $stmt->execute();
        $stmt->close();
    }
    if ($telefon !== '') {
        $typ = is_array($current) ? (int)$current['id_telefon_typ'] : 1;
        $hlavni = 1;
        $stmt = $db->prepare('INSERT INTO hr_telefon (id_person, id_telefon_typ, telefon, telefon_normalizovany, hlavni, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, ?, NOW(), 1)');
        $stmt->bind_param('iissii', $idPerson, $typ, $telefon, $telefon, $hlavni, $zadalUser);
        $stmt->execute();
        $stmt->close();
    }
}

function hr_update_employee_main_email(mysqli $db, int $idPerson, string $email, int $zadalUser): void
{
    $stmt = $db->prepare('SELECT id_email, id_email_typ, email FROM hr_email WHERE id_person = ? AND platny = 1 AND hlavni = 1 ORDER BY id_email DESC LIMIT 1');
    $stmt->bind_param('i', $idPerson);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (is_array($current) && strcasecmp((string)$current['email'], $email) === 0) {
        return;
    }
    if (is_array($current)) {
        $idEmail = (int)$current['id_email'];
        $stmt = $db->prepare('UPDATE hr_email SET platny = 0, zruseno = NOW() WHERE id_email = ?');
        $stmt->bind_param('i', $idEmail);
        $stmt->execute();
        $stmt->close();
    }
    if ($email !== '') {
        $typ = is_array($current) ? (int)$current['id_email_typ'] : 1;
        $hlavni = 1;
        $stmt = $db->prepare('INSERT INTO hr_email (id_person, id_email_typ, email, hlavni, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, NOW(), 1)');
        $stmt->bind_param('iisii', $idPerson, $typ, $email, $hlavni, $zadalUser);
        $stmt->execute();
        $stmt->close();
    }
}
