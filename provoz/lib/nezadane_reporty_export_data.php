<?php
// lib/nezadane_reporty_export_data.php * Data pro e-mailovy export nezadanych dennich reportu
// Export obsahuje jen povinné dny od první objednávky; neotevřené pobočky vynechává.
// Rozsah práva 223 drží export uvnitř vlastní firmy.
declare(strict_types=1);
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';
/* Zveřejněný interní týden má přednost před externími směnami pro celou pobočku. */
require_once __DIR__ . '/../../common/lib/smeny_verejny_zdroj.php';

require_once __DIR__ . '/pobocka_provoz.php';

require_once __DIR__ . '/format_datum_cas.php';

const CB_NEZADANE_REPORTY_EXPORT_PRAVO = 211;

function cb_nezadane_reporty_export_ma_pravo(): bool
{
    return function_exists('cb_pravo_ma') && cb_pravo_ma(CB_NEZADANE_REPORTY_EXPORT_PRAVO);
}

function cb_nezadane_reporty_export_period(string $scope): array
{
    $currentWorkday = cb_dt_workday_start(null, 6);
    if ($scope === 'previous') {
        $periodEnd = $currentWorkday->modify('first day of this month')->modify('-1 day');
        $periodStart = $periodEnd->modify('first day of this month');
    } elseif ($scope === 'current') {
        $periodStart = $currentWorkday->modify('first day of this month');
        $periodEnd = $currentWorkday;
    } else {
        throw new RuntimeException('Neplatné období exportu.');
    }

    return [
        'scope' => $scope,
        'from' => $periodStart->format('Y-m-d'),
        'to' => $periodEnd->format('Y-m-d'),
        'label' => cb_dt_format_month_year_cs($periodStart->format('Y-m-d')),
    ];
}

/** Načte oprávněné příjemce exportu s jejich aktuálním celým jménem a titulem. */
function cb_nezadane_reporty_export_recipients(mysqli $conn): array
{
    $result = $conn->query("
        SELECT DISTINCT u.id_user, ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za, u.email
        FROM user AS u
        INNER JOIN hr_pristupovy_profil AS ur ON ur.id_person = u.id_user AND ur.id_role < 4
        INNER JOIN " . cb_osoby_zdroj_sql() . " ou ON ou.id_person = u.id_user AND ou.platny = 1
        WHERE TRIM(u.email) <> ''
        ORDER BY ou.prijmeni ASC, ou.jmeno ASC, u.id_user ASC
    ");

    $recipients = [];
    if ($result instanceof mysqli_result) {
        while ($row = $result->fetch_assoc()) {
            $email = trim((string)($row['email'] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $recipients[] = [
                'id_user' => (int)($row['id_user'] ?? 0),
                'name' => cb_osoba_jmeno($row),
                'email' => $email,
            ];
        }
        $result->free();
    }

    return $recipients;
}

function cb_nezadane_reporty_export_recipient(mysqli $conn, int $idUser): ?array
{
    if ($idUser <= 0) {
        return null;
    }

    $stmt = $conn->prepare("
        SELECT u.id_user, ou.jmeno, ou.prijmeni,ou.druhe_jmeno,ou.titul_za, u.email
        FROM user AS u
        INNER JOIN " . cb_osoby_zdroj_sql() . " ou ON ou.id_person = u.id_user AND ou.platny = 1
        WHERE u.id_user = ?
          AND TRIM(u.email) <> ''
          AND EXISTS (
              SELECT 1 FROM hr_pristupovy_profil ur WHERE ur.id_person = u.id_user AND ur.id_role < 4
          )
        LIMIT 1
    ");
    if ($stmt === false) {
        return null;
    }

    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result instanceof mysqli_result ? ($result->fetch_assoc() ?: null) : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $stmt->close();

    if (!is_array($row)) {
        return null;
    }

    $email = trim((string)($row['email'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    return [
        'id_user' => (int)($row['id_user'] ?? 0),
        'name' => cb_osoba_jmeno($row),
        'email' => $email,
    ];
}

/** Export sdílí pravidlo veřejných směn s reportem a jeho notifikačním cronem. */
function cb_nezadane_reporty_export_rows(mysqli $conn, string $scope): array
{
    $period = cb_nezadane_reporty_export_period($scope);
    $from = (string)$period['from'];
    $to = (string)$period['to'];
    $closedDates = cb_pobocka_provoz_closed_date_set($conn, $from, $to);

    $branches = [];
    $branchResult = $conn->query("
        SELECT id_pob, nazev
        FROM pobocka p
        WHERE aktivni = 1
          AND id_pob > 0
          AND (" . cb_pobocky_223_sql($conn, (int)($_SESSION['cb_user']['id_user'] ?? 0), 'p', true) . ")
        ORDER BY id_pob ASC
    ");
    if ($branchResult instanceof mysqli_result) {
        while ($row = $branchResult->fetch_assoc()) {
            $idPob = (int)($row['id_pob'] ?? 0);
            if ($idPob > 0) {
                $branches[$idPob] = trim((string)($row['nazev'] ?? ''));
            }
        }
        $branchResult->free();
    }

    $submitted = [];
    $stmtReports = $conn->prepare("
        SELECT datum_reportu, id_pob
        FROM reporty_is
        WHERE platny = 1
          AND datum_reportu >= ?
          AND datum_reportu <= ?
    ");
    if ($stmtReports !== false) {
        $stmtReports->bind_param('ss', $from, $to);
        $stmtReports->execute();
        $resultReports = $stmtReports->get_result();
        if ($resultReports instanceof mysqli_result) {
            while ($row = $resultReports->fetch_assoc()) {
                $submitted[(string)$row['datum_reportu'] . ':' . (int)$row['id_pob']] = true;
            }
            $resultReports->free();
        }
        $stmtReports->close();
    }

    $closingGroups = [];
    $stmtClosers = $conn->prepare("
        SELECT
            sp.datum,
            sp.id_pob,
            " . cb_osoba_jmeno_sql('ou.id_person') . " AS full_name,
            sp.konec AS end_dt
        FROM (" . cb_smeny_verejny_zdroj_sql() . ") sp
        INNER JOIN " . cb_osoby_zdroj_sql() . " ou ON ou.id_person=sp.id_person
        WHERE sp.id_slot = 1
          AND sp.datum >= ?
          AND sp.datum <= ?
        HAVING full_name <> ''
        ORDER BY sp.datum ASC, sp.id_pob ASC, end_dt DESC, full_name ASC
    ");
    if ($stmtClosers !== false) {
        $stmtClosers->bind_param('ss', $from, $to);
        $stmtClosers->execute();
        $resultClosers = $stmtClosers->get_result();
        if ($resultClosers instanceof mysqli_result) {
            while ($row = $resultClosers->fetch_assoc()) {
                $key = (string)$row['datum'] . ':' . (int)$row['id_pob'];
                $name = trim((string)($row['full_name'] ?? ''));
                $endDt = trim((string)($row['end_dt'] ?? ''));
                if ($name === '' || $endDt === '') {
                    continue;
                }
                if (!isset($closingGroups[$key]) || strcmp($endDt, (string)$closingGroups[$key]['end_dt']) > 0) {
                    $closingGroups[$key] = ['end_dt' => $endDt, 'names' => [$name => $name]];
                } elseif ($endDt === (string)$closingGroups[$key]['end_dt']) {
                    $closingGroups[$key]['names'][$name] = $name;
                }
            }
            $resultClosers->free();
        }
        $stmtClosers->close();
    }

    $closers = [];
    foreach ($closingGroups as $key => $group) {
        $names = array_values((array)($group['names'] ?? []));
        $closers[$key] = $names !== [] ? implode(', ', $names) : '—';
    }

    $rows = [];
    $tz = new DateTimeZone('Europe/Prague');
    $day = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $from . ' 06:00:00', $tz);
    $lastDay = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $to . ' 06:00:00', $tz);
    if (!($day instanceof DateTimeImmutable) || !($lastDay instanceof DateTimeImmutable)) {
        throw new RuntimeException('Období exportu se nepodařilo připravit.');
    }

    while ($day <= $lastDay) {
        $date = $day->format('Y-m-d');
        if (isset($closedDates[$date])) {
            $day = $day->modify('+1 day');
            continue;
        }
        foreach ($branches as $idPob => $branchName) {
            if (!cb_pobocka_provoz_report_required((int)$idPob,$date,$conn)) continue;
            $key = $date . ':' . $idPob;
            if (isset($submitted[$key])) {
                continue;
            }
            $rows[] = [
                'date' => $date,
                'date_label' => $day->format('j.n.Y'),
                'weekday' => cb_dt_weekday_name_cs($day),
                'branch' => $branchName !== '' ? $branchName : ('Pobočka ' . $idPob),
                'closer' => $closers[$key] ?? '—',
            ];
        }
        $day = $day->modify('+1 day');
    }

    return ['period' => $period, 'rows' => $rows];
}
