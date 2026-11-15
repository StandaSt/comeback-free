<?php
declare(strict_types=1);
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../../common/lib/hr_casova_platnost.php';

/**
 * DB dotazy pro seznam, detail a kontrolu kompletnosti zamestnancu v HR.
 * Seznam, detail i volby filtru respektuji jednotny osobni rozsah HR podle role.
 * Tabulkovy seznam shrnuje pracovni vztahy do jednoho radku a zobrazuje vsechny rovnocenne platne sloty.
 * ID v seznamu hleda presne cislo, vcetne kratkeho ID zadaneho s uvodnimi nulami.
 * Seznam samostatnych pracovnich vztahu slouzi vyberu i upozorneni na prekryv HPP.
 * Karta spojuje audit vsech zmen a starsi historie podle zapisu; ucinnost zachovava v detailech.
 * Kontrola kompletnosti respektuje nepovinnou MAIN u Personal managera.
 * Prehled shrnuje dnes platne benefity osoby i pri vice soubeznych pracovnich vztazich.
 * Detail načítá také evidované skupiny řidičského průkazu a datum jeho platnosti.
 */

require_once __DIR__ . '/hr_zamestnanci_pristup.php';
require_once __DIR__ . '/hr_zamestnanec_historie.php';
// Seznam, detail i kontrola kompletnosti sdili samostatnou historii MAIN.
require_once __DIR__ . '/../../common/lib/hr_pracoviste_main.php';

/**
 * Nacte seznam aktivnich zamestnancu.
 */
function hr_fetch_employees(mysqli $db, int $limit = 100): array
{
    $slotTable = cb_hr_schema_table($db, 'slot');
    $limit = max(1, min($limit, 500));
    $cbUser = $_SESSION['cb_user'] ?? [];
    $idUser = is_array($cbUser) ? (int)($cbUser['id_user'] ?? 0) : 0;
    $branchScopeSql = hr_zamestnanci_pobocka_sql($db, $idUser);
    $allowedFirmy = hr_zamestnanci_firmy($db, $idUser);
    if ($allowedFirmy === []) {
        return [];
    }
    $allowedFirmySql = implode(',', array_map('intval', $allowedFirmy));
    $sql = "
        SELECT
            p.id_person,
            p.osobni_cislo,
            p.overen,
            p.kompletni,
            CASE WHEN p.aktivni = 1 THEN 'aktivni' ELSE 'neaktivni' END AS stav,
            p.vytvoreno AS zadano,
            ou.jmeno,
            ou.druhe_jmeno,
            ou.prijmeni,
            ou.titul_za,
            pv.datum_nastupu,
            pv.id_pracovni_vztah,
            pob.nazev AS pracoviste,
            (
                SELECT GROUP_CONCAT(DISTINCT cs2.slot ORDER BY cs2.slot SEPARATOR ', ')
                FROM {$slotTable} hz2
                INNER JOIN cis_slot cs2 ON cs2.id_slot = hz2.id_slot
                WHERE hz2.id_person = p.id_person
                  AND hz2.platny = 1
                  AND (hz2.platnost_od IS NULL OR hz2.platnost_od <= CURDATE())
                  AND (hz2.platnost_do IS NULL OR hz2.platnost_do >= CURDATE())
            ) AS zarazeni,
            pvt.nazev AS vztah_kod
        FROM hr_person p
        LEFT JOIN " . cb_osoby_zdroj_sql() . " ou
            ON ou.id_person = p.id_person
           AND ou.platny = 1
        LEFT JOIN hr_pracovni_vztah pv
            ON pv.id_person = p.id_person
           AND pv.platny = 1 AND pv.zruseno IS NULL
           AND pv.datum_nastupu <= CURDATE()
           AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni >= CURDATE())
        LEFT JOIN hr_cis_pracovni_vztah_typ pvt
            ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ
        LEFT JOIN " . cb_hr_main_sql($db) . " pp
            ON pp.id_person = p.id_person
           AND pp.platny = 1
           AND pp.hlavni = 1
           AND (pp.platnost_od IS NULL OR pp.platnost_od <= CURDATE())
           AND (pp.platnost_do IS NULL OR pp.platnost_do >= CURDATE())
        LEFT JOIN pobocka pob
            ON pob.id_pob = pp.id_pob
        WHERE p.aktivni = 1
          AND p.id_firma IN ({$allowedFirmySql}) AND {$branchScopeSql}
        ORDER BY p.id_person DESC
        LIMIT ?
    ";

    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $result = $stmt->get_result();

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = hr_normalize_employee_row($row);
    }
    $stmt->close();

    return $rows;
}

/**
 * Vrati hodnotu textoveho filtru seznamu zamestnancu.
 */
function hr_employee_list_filter(string $key): string
{
    $filters = $_GET['hr_emp_f'] ?? [];
    if (!is_array($filters)) {
        return '';
    }

    return trim((string)($filters[$key] ?? ''));
}

/**
 * Nacte seznam zamestnancu pro tabulku vcetne filtru, razeni a strankovani.
 *
 * @return array{per_options: array<int, int>, per_page: int, page_num: int, sort: string, dir: string, filters: array<string, string>, active_filters: array<string, string>, rows: array<int, array<string, mixed>>, total_rows: int, total_pages: int, first_row: int, last_row: int, filter_options: array<string, array<int, string>>}
 */
function hr_fetch_employee_list(mysqli $db): array
{
    $slotTable = cb_hr_schema_table($db, 'slot');
    $queryParams = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
    foreach (['hr_emp_f', 'hr_emp_per', 'hr_emp_p', 'hr_emp_sort', 'hr_emp_dir'] as $key) {
        if (array_key_exists($key, $queryParams)) {
            $_GET[$key] = $queryParams[$key];
        }
    }

    $perOptions = [20, 50, 100, 500];
    $perPage = (int)($queryParams['hr_emp_per'] ?? 20);
    if (!in_array($perPage, $perOptions, true)) {
        $perPage = 20;
    }

    $pageNum = max(1, (int)($queryParams['hr_emp_p'] ?? 1));
    $sortMap = [
        'id' => 'p.id_person',
        'zamestnanec' => cb_osoba_jmeno_sql('ou.id_person',true),
        'zarazeni' => 'zarazeni',
        'pracoviste' => 'pracoviste',
        'vztah' => 'vztah_kod',
        'nastup' => 'pv.datum_nastupu',
        'stav' => 'p.aktivni',
        'overen' => 'p.overen',
        'kompletni' => 'p.kompletni',
    ];
    $sort = (string)($queryParams['hr_emp_sort'] ?? 'id');
    if (!isset($sortMap[$sort])) {
        $sort = 'id';
    }
    $dir = strtolower((string)($queryParams['hr_emp_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

    $filters = [
        'id' => hr_employee_list_filter('id'),
        'zamestnanec' => hr_employee_list_filter('zamestnanec'),
        'zarazeni' => hr_employee_list_filter('zarazeni'),
        'pracoviste' => hr_employee_list_filter('pracoviste'),
        'vztah' => hr_employee_list_filter('vztah'),
        'nastup' => hr_employee_list_filter('nastup'),
        'stav' => hr_employee_list_filter('stav'),
        'overen' => hr_employee_list_filter('overen'),
        'kompletni' => hr_employee_list_filter('kompletni'),
    ];
    if (!in_array($filters['stav'], ['aktivni', 'neaktivni', 'vse'], true)) {
        $filters['stav'] = 'aktivni';
    }
    if (!in_array($filters['overen'], ['overeny', 'neovereny', 'vse'], true)) {
        $filters['overen'] = 'vse';
    }
    if (!in_array($filters['kompletni'], ['kompletni', 'nekompletni', 'vse'], true)) {
        $filters['kompletni'] = 'vse';
    }
    $activeFilters = array_filter($filters, static fn (string $value): bool => $value !== '' && $value !== 'vse');

    // Soubihajici DPP/DPC patri na jednu kartu; agregace pred JOINem chrani i pocet a strankovani.
    $fromSql = "
        FROM hr_person p
        LEFT JOIN " . cb_osoby_zdroj_sql() . " ou
            ON ou.id_person = p.id_person
           AND ou.platny = 1
        LEFT JOIN (
            SELECT v.id_person, MIN(v.datum_nastupu) AS datum_nastupu,
                MAX(v.id_pracovni_vztah) AS id_pracovni_vztah,
                GROUP_CONCAT(DISTINCT t.nazev ORDER BY t.nazev SEPARATOR ', ') AS vztah_kod
            FROM hr_pracovni_vztah v
            LEFT JOIN hr_cis_pracovni_vztah_typ t
                ON t.id_pracovni_vztah_typ = v.id_pracovni_vztah_typ
            WHERE v.platny = 1
              AND v.datum_nastupu <= CURDATE()
              AND (v.datum_ukonceni IS NULL OR v.datum_ukonceni >= CURDATE())
            GROUP BY v.id_person
        ) pv ON pv.id_person = p.id_person
        LEFT JOIN (
            SELECT
                hp.id_person,
                GROUP_CONCAT(DISTINCT pob.nazev ORDER BY hp.hlavni DESC, pob.nazev SEPARATOR ', ') AS pracoviste,
                GROUP_CONCAT(DISTINCT CASE WHEN hp.hlavni=1 THEN pob.nazev END ORDER BY pob.nazev SEPARATOR ', ') AS pracoviste_hlavni
            FROM " . cb_hr_pracoviste_sql($db) . " hp
            INNER JOIN pobocka pob
                ON pob.id_pob = hp.id_pob
            WHERE hp.platny = 1
              AND (hp.platnost_od IS NULL OR hp.platnost_od <= CURDATE())
              AND (hp.platnost_do IS NULL OR hp.platnost_do >= CURDATE())
            GROUP BY hp.id_person
        ) pp
            ON pp.id_person = p.id_person
        LEFT JOIN (
            SELECT
                pz.id_person,
                GROUP_CONCAT(DISTINCT cs.slot ORDER BY cs.slot SEPARATOR ', ') AS zarazeni
            FROM {$slotTable} pz
            INNER JOIN cis_slot cs
                ON cs.id_slot = pz.id_slot
            WHERE pz.platny = 1
              AND (pz.platnost_od IS NULL OR pz.platnost_od <= CURDATE())
              AND (pz.platnost_do IS NULL OR pz.platnost_do >= CURDATE())
            GROUP BY pz.id_person
        ) pz
            ON pz.id_person = p.id_person
    ";

    $cbUser = $_SESSION['cb_user'] ?? [];
    $idUser = is_array($cbUser) ? (int)($cbUser['id_user'] ?? 0) : 0;
    $branchScopeSql = hr_zamestnanci_pobocka_sql($db, $idUser);
    $allowedFirmy = hr_zamestnanci_firmy($db, $idUser);
    $allowedFirmySql = $allowedFirmy === [] ? '0' : implode(',', array_map('intval', $allowedFirmy));
    $where = ['p.id_firma IN (' . $allowedFirmySql . ')', $branchScopeSql];
    $filterSqlMap = [
        'zamestnanec' => cb_osoba_jmeno_sql('ou.id_person',true),
        'zarazeni' => "COALESCE(pz.zarazeni, '')",
        'pracoviste' => "COALESCE(pp.pracoviste, '')",
        'vztah' => "COALESCE(pv.vztah_kod, '')",
        'nastup' => "COALESCE(DATE_FORMAT(pv.datum_nastupu, '%d.%m.%Y'), '')",
    ];
    // ID je identifikator, nikoli cast textu: 3 i 003 oznacuji pouze osobu 3.
    if ($filters['id'] !== '') {
        $idFilter = ltrim($filters['id'], '0');
        $where[] = ctype_digit($filters['id'])
            ? "p.id_person = '" . $db->real_escape_string($idFilter === '' ? '0' : $idFilter) . "'"
            : '1 = 0';
    }
    foreach ($filterSqlMap as $key => $expression) {
        if ($filters[$key] === '') {
            continue;
        }
        $value = $db->real_escape_string($filters[$key]);
        $where[] = $expression . " LIKE '%{$value}%'";
    }
    if ($filters['stav'] === 'aktivni') {
        $where[] = 'p.aktivni = 1';
    } elseif ($filters['stav'] === 'neaktivni') {
        $where[] = 'p.aktivni = 0';
    }
    if ($filters['overen'] === 'overeny') {
        $where[] = 'p.overen = 1';
    } elseif ($filters['overen'] === 'neovereny') {
        $where[] = 'p.overen = 0';
    }
    if ($filters['kompletni'] === 'kompletni') {
        $where[] = 'p.kompletni = 1';
    } elseif ($filters['kompletni'] === 'nekompletni') {
        $where[] = 'p.kompletni = 0';
    }
    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

    $countResult = $db->query("SELECT COUNT(*) AS cnt {$fromSql} {$whereSql}");
    $countRow = $countResult instanceof mysqli_result ? $countResult->fetch_assoc() : null;
    if ($countResult instanceof mysqli_result) {
        $countResult->free();
    }
    $totalRows = max(0, (int)($countRow['cnt'] ?? 0));
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    if ($pageNum > $totalPages) {
        $pageNum = $totalPages;
    }
    $offset = ($pageNum - 1) * $perPage;
    $orderSql = $sortMap[$sort] . ' ' . strtoupper($dir) . ', p.id_person DESC';

    $dataSql = "
        SELECT
            p.id_person,
            p.osobni_cislo,
            p.overen,
            p.kompletni,
            CASE WHEN p.aktivni = 1 THEN 'aktivni' ELSE 'neaktivni' END AS stav,
            p.vytvoreno AS zadano,
            ou.jmeno,
            ou.druhe_jmeno,
            ou.prijmeni,
            pv.datum_nastupu,
            ou.titul_za,
            pv.id_pracovni_vztah,
            pp.pracoviste,
            pp.pracoviste_hlavni,
            pz.zarazeni,
            pv.vztah_kod
        {$fromSql}
        {$whereSql}
        ORDER BY {$orderSql}
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $dataResult = $db->query($dataSql);
    $rows = [];
    if ($dataResult instanceof mysqli_result) {
        while ($row = $dataResult->fetch_assoc()) {
            $rows[] = hr_normalize_employee_row($row);
        }
        $dataResult->free();
    }

    $optionQueries = [
        'zarazeni' => "SELECT DISTINCT cs.slot AS value FROM {$slotTable} pz INNER JOIN hr_person p ON p.id_person = pz.id_person INNER JOIN cis_slot cs ON cs.id_slot = pz.id_slot WHERE pz.platny = 1 AND (pz.platnost_od IS NULL OR pz.platnost_od <= CURDATE()) AND (pz.platnost_do IS NULL OR pz.platnost_do >= CURDATE()) AND p.id_firma IN ({$allowedFirmySql}) AND {$branchScopeSql} AND cs.slot <> '' ORDER BY cs.slot",
        'pracoviste' => "SELECT DISTINCT pob.nazev AS value FROM " . cb_hr_pracoviste_sql($db) . " pp INNER JOIN hr_person p ON p.id_person = pp.id_person INNER JOIN pobocka pob ON pob.id_pob = pp.id_pob WHERE pp.platny = 1 AND (pp.platnost_od IS NULL OR pp.platnost_od <= CURDATE()) AND (pp.platnost_do IS NULL OR pp.platnost_do >= CURDATE()) AND p.id_firma IN ({$allowedFirmySql}) AND {$branchScopeSql} AND pob.nazev <> '' ORDER BY pob.nazev",
        'vztah' => "SELECT DISTINCT pvt.nazev AS value FROM hr_pracovni_vztah pv INNER JOIN hr_person p ON p.id_person = pv.id_person INNER JOIN hr_cis_pracovni_vztah_typ pvt ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ WHERE pv.platny = 1 AND p.id_firma IN ({$allowedFirmySql}) AND {$branchScopeSql} AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni >= CURDATE()) AND pvt.nazev <> '' ORDER BY pvt.nazev",
    ];
    $filterOptions = [];
    foreach ($optionQueries as $key => $sql) {
        $result = $db->query($sql);
        $filterOptions[$key] = [];
        if (!$result instanceof mysqli_result) {
            continue;
        }
        while ($row = $result->fetch_assoc()) {
            $filterOptions[$key][] = (string)$row['value'];
        }
        $result->free();
    }

    return [
        'per_options' => $perOptions,
        'per_page' => $perPage,
        'page_num' => $pageNum,
        'sort' => $sort,
        'dir' => $dir,
        'filters' => $filters,
        'active_filters' => $activeFilters,
        'rows' => $rows,
        'total_rows' => $totalRows,
        'total_pages' => $totalPages,
        'first_row' => $totalRows > 0 ? $offset + 1 : 0,
        'last_row' => min($offset + $perPage, $totalRows),
        'filter_options' => $filterOptions,
    ];
}

/**
 * Nacte aktualni pracovni pomer vcetne uvazku a mzdy.
 */
function hr_fetch_employee_work_relation(mysqli $db, int $idPerson, ?string $datum = null, int $idVztah = 0): ?array
{
    // Stejny zdroj slouzi dnesni karte, planovani i cteni historickeho dne.
    $datum=cb_hr_den($datum);
    $sql = '
        SELECT
            pv.id_pracovni_vztah,
            pv.id_pracovni_vztah_typ,
            pvt.nazev AS vztah,
            pv.datum_nastupu,
            pv.datum_ukonceni,
            pu.id_pracovni_ukonceni,
            u.id_pracovni_uvazek,
            u.uvazek,
            u.hodin_tydne,
            m.id_mzda,
            m.id_mzda_typ,
            m.castka AS mzda_castka
        FROM hr_pracovni_vztah pv
        INNER JOIN hr_cis_pracovni_vztah_typ pvt
            ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ
        LEFT JOIN hr_pracovni_uvazek u
            ON u.id_pracovni_vztah = pv.id_pracovni_vztah
           AND u.platny = 1 AND u.zruseno IS NULL
           AND (u.platnost_od IS NULL OR u.platnost_od<=?) AND (u.platnost_do IS NULL OR u.platnost_do>=?)
        LEFT JOIN hr_mzda m
            ON m.id_pracovni_vztah = pv.id_pracovni_vztah
           AND m.platny = 1 AND m.zruseno IS NULL
           AND (m.platnost_od IS NULL OR m.platnost_od<=?) AND (m.platnost_do IS NULL OR m.platnost_do>=?)
        LEFT JOIN hr_pracovni_ukonceni pu
            ON pu.id_pracovni_vztah = pv.id_pracovni_vztah
        WHERE pv.id_person = ?
          AND pv.platny = 1 AND pv.zruseno IS NULL
          AND pv.datum_nastupu<=? AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni>=?)
          AND (?=0 OR pv.id_pracovni_vztah=?)
        ORDER BY pv.id_pracovni_vztah DESC, u.id_pracovni_uvazek DESC, m.id_mzda DESC
        LIMIT 1
    ';

    $stmt = $db->prepare($sql);
    $stmt->bind_param('ssssissii',$datum,$datum,$datum,$datum,$idPerson,$datum,$datum,$idVztah,$idVztah);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) ? $row : null;
}

/**
 * Nacte celou historii pracovnich pomeru osoby, vcetne posledniho uvazku,
 * mzdy, benefitu a pripadneho ukonceni.
 */
function hr_fetch_employee_work_relation_history(mysqli $db, int $idPerson): array
{
    // Casovy snimek historie odpovida konci vztahu, budoucimu nastupu nebo dnesku.
    $sql = '
        SELECT
            pv.id_pracovni_vztah,
            pvt.nazev AS vztah,
            pv.datum_nastupu,
            pv.datum_ukonceni,
            pv.poznamka,
            pv.platny,
            u.uvazek,
            u.hodin_tydne,
            mt.nazev AS mzda_typ,
            m.castka AS mzda_castka,
            pu.datum_oznameni,
            pu.datum_ukonceni AS ukonceni_datum,
            put.nazev AS ukonceni_typ,
            pu.poznamka AS ukonceni_poznamka,
            GROUP_CONCAT(DISTINCT cb.nazev ORDER BY cb.nazev SEPARATOR ", ") AS benefity
        FROM hr_pracovni_vztah pv
        INNER JOIN hr_cis_pracovni_vztah_typ pvt
            ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ
        LEFT JOIN hr_pracovni_uvazek u
            ON u.id_pracovni_vztah = pv.id_pracovni_vztah
           AND u.platny = 1 AND u.zruseno IS NULL
           AND (u.platnost_od IS NULL OR u.platnost_od<=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
           AND (u.platnost_do IS NULL OR u.platnost_do>=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
        LEFT JOIN hr_mzda m
            ON m.id_pracovni_vztah = pv.id_pracovni_vztah
           AND m.platny = 1 AND m.zruseno IS NULL
           AND (m.platnost_od IS NULL OR m.platnost_od<=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
           AND (m.platnost_do IS NULL OR m.platnost_do>=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
        LEFT JOIN cis_mzda_typ mt
            ON mt.id_mzda_typ = m.id_mzda_typ
        LEFT JOIN hr_benefit b
            ON b.id_pracovni_vztah = pv.id_pracovni_vztah
           AND b.platny = 1 AND b.zruseno IS NULL
           AND (b.platnost_od IS NULL OR b.platnost_od<=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
           AND (b.platnost_do IS NULL OR b.platnost_do>=(CASE WHEN pv.datum_ukonceni<CURDATE() THEN pv.datum_ukonceni WHEN pv.datum_nastupu>CURDATE() THEN pv.datum_nastupu ELSE CURDATE() END))
        LEFT JOIN hr_cis_benefit cb
            ON cb.id_cis_benefit = b.id_cis_benefit
        LEFT JOIN hr_pracovni_ukonceni pu
            ON pu.id_pracovni_vztah = pv.id_pracovni_vztah
        LEFT JOIN hr_cis_pracovni_ukonceni_typ put
            ON put.id_pracovni_ukonceni_typ = pu.id_pracovni_ukonceni_typ
        WHERE pv.id_person = ?
        GROUP BY pv.id_pracovni_vztah
        ORDER BY pv.datum_nastupu DESC, pv.id_pracovni_vztah DESC
    ';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $idPerson);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/** Nacte chronologickou historii zmen pracovnich pomeru zamestnance. */
function hr_fetch_employee_work_timeline(mysqli $db, int $idPerson): array
{
    $sql = '
        SELECT * FROM (
            SELECT pv.vytvoreno AS kdy, CONCAT("Nástup / změna vztahu: ", pvt.nazev) AS akce, pv.datum_nastupu AS plati_od, pv.datum_ukonceni AS plati_do, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ' AS zapsal, pv.poznamka, "hr_pracovni_vztah" AS tabulka, pv.id_pracovni_vztah AS id_zaznamu
            FROM hr_pracovni_vztah pv
            INNER JOIN hr_cis_pracovni_vztah_typ pvt ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ
            LEFT JOIN hr_person autor ON autor.id_user = pv.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1
            WHERE pv.id_person = ?
            UNION ALL
            SELECT m.vytvoreno, CONCAT("Změna mzdy: ", m.castka, " Kč / ", mt.nazev), m.platnost_od, m.platnost_do, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', NULL, "hr_mzda", m.id_mzda
            FROM hr_mzda m INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = m.id_pracovni_vztah INNER JOIN cis_mzda_typ mt ON mt.id_mzda_typ = m.id_mzda_typ LEFT JOIN hr_person autor ON autor.id_user = m.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ?
            UNION ALL
            SELECT u.vytvoreno, CONCAT("Změna úvazku: ", COALESCE(CONCAT(u.hodin_tydne, " h/týdně"), "neuvedeno")), u.platnost_od, u.platnost_do, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', NULL, "hr_pracovni_uvazek", u.id_pracovni_uvazek
            FROM hr_pracovni_uvazek u INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = u.id_pracovni_vztah LEFT JOIN hr_person autor ON autor.id_user = u.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ?
            UNION ALL
            SELECT b.vytvoreno, CONCAT("Přidán benefit: ", cb.nazev), b.platnost_od, b.platnost_do, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', NULL, "hr_benefit", b.id_benefit
            FROM hr_benefit b INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = b.id_pracovni_vztah INNER JOIN hr_cis_benefit cb ON cb.id_cis_benefit = b.id_cis_benefit LEFT JOIN hr_person autor ON autor.id_user = b.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ?
            UNION ALL
            SELECT b.zruseno, CONCAT("Odebrán benefit: ", cb.nazev), b.platnost_do, NULL, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', NULL, "hr_benefit", b.id_benefit
            FROM hr_benefit b INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = b.id_pracovni_vztah INNER JOIN hr_cis_benefit cb ON cb.id_cis_benefit = b.id_cis_benefit LEFT JOIN hr_person autor ON autor.id_user = b.id_user_zrusil LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ? AND b.zruseno IS NOT NULL
            UNION ALL
            SELECT pp.vytvoreno, CONCAT("Přerušení: ", pt.nazev), pp.datum_od, pp.datum_do, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', pp.poznamka, "hr_pracovni_preruseni", pp.id_pracovni_preruseni
            FROM hr_pracovni_preruseni pp INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = pp.id_pracovni_vztah INNER JOIN hr_cis_pracovni_preruseni_typ pt ON pt.id_pracovni_preruseni_typ = pp.id_pracovni_preruseni_typ LEFT JOIN hr_person autor ON autor.id_user = pp.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ?
            UNION ALL
            SELECT pu.vytvoreno, CONCAT("Ukončení: ", put.nazev), pu.datum_ukonceni, pu.datum_ukonceni, ' . cb_osoba_jmeno_sql('uu.id_person',true) . ', pu.poznamka, "hr_pracovni_ukonceni", pu.id_pracovni_ukonceni
            FROM hr_pracovni_ukonceni pu INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = pu.id_pracovni_vztah INNER JOIN hr_cis_pracovni_ukonceni_typ put ON put.id_pracovni_ukonceni_typ = pu.id_pracovni_ukonceni_typ LEFT JOIN hr_person autor ON autor.id_user = pu.id_user_zadal LEFT JOIN ' . cb_osoby_zdroj_sql() . ' uu ON uu.id_person = autor.id_person AND uu.platny = 1 WHERE pv.id_person = ?
        ) timeline
        ORDER BY kdy DESC
    ';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('iiiiiii', $idPerson, $idPerson, $idPerson, $idPerson, $idPerson, $idPerson, $idPerson);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return hr_historie_spojit($db, $idPerson, $rows);
}

/** Spoji historii pomeru, prirazeni, poznamky a jiz autorizovane dokumenty karty. */
function hr_fetch_employee_timeline(mysqli $db, int $idPerson, array $documents): array
{
    $events = hr_fetch_employee_work_timeline($db, $idPerson);
    // Dokumenty se znovu nedotazuji: seznam karty uz respektuje prava a firemni pristup.
    foreach ($documents as $document) {
        $events[] = [
            'kdy' => $document['vytvoreno'], 'akce' => '+ ' . $document['typ'],
            'plati_od' => null, 'plati_do' => null, 'zapsal' => null, 'poznamka' => null,
            'dokument' => $document,
        ];
    }
    foreach ($events as $index => &$event) {
        // Sloupec Zapsano i razeni pouzivaji jen datum zapisu; ucinnost je v podrobnostech.
        $event['datum'] = (string)($event['kdy'] ?? '');
        $event['poradi'] = $index;
    }
    unset($event);
    usort($events, static fn(array $a, array $b): int => strcmp($b['datum'], $a['datum'])
        ?: strcmp((string)$b['kdy'], (string)$a['kdy']) ?: ($a['poradi'] <=> $b['poradi']));
    return $events;
}

/** @return string[] */
function hr_fetch_employee_missing_required_data(mysqli $db, int $idPerson): array
{
    $slotTable = cb_hr_schema_table($db, 'slot');
    $functionTable = cb_hr_schema_table($db, 'funkce');
    $functionFk = cb_hr_funkce_fk($db);
    $missing = [];
    $relation = hr_fetch_employee_work_relation($db, $idPerson);
    if ($relation === null || trim((string)($relation['vztah'] ?? '')) === '' || str_contains((string)$relation['vztah'], 'Doplnit')) {
        $missing[] = 'typ pracovního vztahu';
    }
    if ($relation === null || $relation['uvazek'] === null || $relation['hodin_tydne'] === null) {
        $missing[] = 'úvazek a hodiny týdně';
    }
    if ($relation === null || $relation['id_mzda_typ'] === null || $relation['mzda_castka'] === null) {
        $missing[] = 'typ a výše mzdy';
    }

    $stmt = $db->prepare("SELECT (SELECT COUNT(*) FROM hr_osobni_udaje WHERE id_person = ? AND platny = 1 AND pohlavi IS NOT NULL AND TRIM(pohlavi) <> '') AS pohlavi, (SELECT COUNT(*) FROM hr_email WHERE id_person = ? AND platny = 1 AND hlavni = 1 AND TRIM(email) <> '') AS email");
    $stmt->bind_param('ii', $idPerson, $idPerson);
    $stmt->execute();
    $personal = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((int)($personal['pohlavi'] ?? 0) < 1) {
        $missing[] = 'pohlaví';
    }
    if ((int)($personal['email'] ?? 0) < 1) {
        $missing[] = 'e-mail';
    }
    return $missing;
}

/**
 * Udrzuje ulozeny priznak kompletnosti ve shode se stejnou kontrolou, kterou vidi personalista.
 */
function hr_update_employee_completeness(mysqli $db, int $idPerson): bool
{
    $complete = hr_fetch_employee_missing_required_data($db,$idPerson)===[] && cb_hr_zarazeni_chyby($db,$idPerson)===[] ? 1 : 0;
    $stmt = $db->prepare('UPDATE hr_person SET kompletni = ? WHERE id_person = ? AND kompletni <> ?');
    $stmt->bind_param('iii', $complete, $idPerson, $complete);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();
    return $changed;
}

/** Nacte evidovana preruseni jednoho pracovniho pomeru. */
function hr_fetch_employee_work_interruptions(mysqli $db, int $idPracovniVztah): array
{
    $sql = '
        SELECT pp.id_pracovni_preruseni, pp.datum_od, pp.datum_do, pp.poznamka, pt.nazev AS typ
        FROM hr_pracovni_preruseni pp
        INNER JOIN hr_cis_pracovni_preruseni_typ pt
            ON pt.id_pracovni_preruseni_typ = pp.id_pracovni_preruseni_typ
        WHERE pp.id_pracovni_vztah = ?
        ORDER BY pp.datum_od DESC, pp.id_pracovni_preruseni DESC
    ';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $idPracovniVztah);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/** Nacte aktivni ciselnik typu preruseni nebo ukonceni. */
function hr_fetch_employee_work_event_types(mysqli $db, string $table, string $idColumn): array
{
    $allowed = [
        'hr_cis_pracovni_preruseni_typ' => 'id_pracovni_preruseni_typ',
        'hr_cis_pracovni_ukonceni_typ' => 'id_pracovni_ukonceni_typ',
    ];
    if (($allowed[$table] ?? null) !== $idColumn) {
        throw new InvalidArgumentException('Neplatny ciselnik pracovniho pomeru.');
    }
    $result = $db->query("SELECT {$idColumn} AS id, nazev AS label FROM {$table} WHERE aktivni = 1 ORDER BY nazev");
    return $result->fetch_all(MYSQLI_ASSOC);
}

/**
 * Nacte identifikatory aktualnich benefitu jednoho pracovniho vztahu.
 */
function hr_fetch_employee_work_benefit_ids(mysqli $db, int $idPracovniVztah, ?string $datum = null): array
{
    // Benefity se porovnavaji k ucinnosti zmeny, nikoli podle posledniho zapisu.
    $datum=cb_hr_den($datum);
    $stmt = $db->prepare('SELECT id_cis_benefit FROM hr_benefit WHERE id_pracovni_vztah = ? AND platny = 1 AND zruseno IS NULL AND (platnost_od IS NULL OR platnost_od<=?) AND (platnost_do IS NULL OR platnost_do>=?) ORDER BY id_cis_benefit');
    $stmt->bind_param('iss', $idPracovniVztah,$datum,$datum);
    $stmt->execute();
    $result = $stmt->get_result();
    $ids = [];
    while ($row = $result->fetch_assoc()) {
        $ids[] = (int)$row['id_cis_benefit'];
    }
    $stmt->close();

    return $ids;
}

/** Aktualni benefity autorizovane karty; stejny benefit z vice vztahu se zobrazi jen jednou. */
function hr_fetch_employee_benefits(mysqli $db, int $idPerson): array
{
    $stmt = $db->prepare('SELECT DISTINCT cb.id_cis_benefit, cb.nazev, cb.poradi
        FROM hr_benefit b
        JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah=b.id_pracovni_vztah
        JOIN hr_cis_benefit cb ON cb.id_cis_benefit=b.id_cis_benefit
        WHERE pv.id_person=? AND pv.platny=1 AND pv.zruseno IS NULL
          AND (pv.datum_nastupu IS NULL OR pv.datum_nastupu<=CURDATE())
          AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni>=CURDATE())
          AND b.platny=1 AND b.zruseno IS NULL
          AND (b.platnost_od IS NULL OR b.platnost_od<=CURDATE())
          AND (b.platnost_do IS NULL OR b.platnost_do>=CURDATE())
        ORDER BY cb.poradi, cb.nazev');
    $stmt->bind_param('i', $idPerson);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Nacte detail jednoho zamestnance podle id_person.
 */
function hr_fetch_employee(mysqli $db, int $id): ?array
{
    $slotTable = cb_hr_schema_table($db, 'slot');
    $cbUser = $_SESSION['cb_user'] ?? [];
    $idUser = is_array($cbUser) ? (int)($cbUser['id_user'] ?? 0) : 0;
    if (!hr_zamestnanci_muze_osobu($db, $idUser, $id)) {
        return null;
    }
    $sql = "
        SELECT
            p.id_person,
            p.osobni_cislo,
            p.overen,
            p.kompletni,
            CASE WHEN p.aktivni = 1 THEN 'aktivni' ELSE 'neaktivni' END AS stav,
            p.vytvoreno AS zadano,
            ou.jmeno,
            ou.druhe_jmeno,
            ou.prijmeni,
            ou.titul_pred,
            ou.rodne_prijmeni,
            ou.titul_za,
            ou.foto,
            ou.datum_narozeni,
            ou.rodne_cislo,
            ou.cislo_obcanskeho_prukazu,
            ou.ridicsky_prukaz_skupiny,
            ou.ridicsky_prukaz_platnost_do,
            ou.pohlavi,
            ou.zdr_poj,
            ou.statni_obcanstvi,
            ou.misto_narozeni,
            ou.poznamka,
            pv.datum_nastupu,
            pv.datum_ukonceni,
            pob.nazev AS pracoviste,
            (
                SELECT GROUP_CONCAT(DISTINCT cs2.slot ORDER BY cs2.slot SEPARATOR ', ')
                FROM {$slotTable} hz2
                INNER JOIN cis_slot cs2 ON cs2.id_slot = hz2.id_slot
                WHERE hz2.id_person = p.id_person
                  AND hz2.platny = 1
                  AND (hz2.platnost_od IS NULL OR hz2.platnost_od <= CURDATE())
                  AND (hz2.platnost_do IS NULL OR hz2.platnost_do >= CURDATE())
            ) AS zarazeni,
            pvt.nazev AS vztah_kod,
            pvt.nazev AS vztah_nazev,
            tel.telefon,
            em.email
        FROM hr_person p
        LEFT JOIN " . cb_osoby_zdroj_sql() . " ou
            ON ou.id_person = p.id_person
           AND ou.platny = 1
        LEFT JOIN hr_pracovni_vztah pv
            ON pv.id_person = p.id_person
           AND pv.platny = 1 AND pv.zruseno IS NULL
           AND pv.datum_nastupu<=CURDATE() AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni>=CURDATE())
        LEFT JOIN hr_cis_pracovni_vztah_typ pvt
            ON pvt.id_pracovni_vztah_typ = pv.id_pracovni_vztah_typ
        LEFT JOIN " . cb_hr_main_sql($db) . " pp
            ON pp.id_person = p.id_person
           AND pp.platny = 1
           AND pp.hlavni = 1
           AND (pp.platnost_od IS NULL OR pp.platnost_od <= CURDATE())
           AND (pp.platnost_do IS NULL OR pp.platnost_do >= CURDATE())
        LEFT JOIN pobocka pob
            ON pob.id_pob = pp.id_pob
        LEFT JOIN hr_telefon tel
            ON tel.id_person = p.id_person
           AND tel.platny = 1
           AND tel.hlavni = 1
        LEFT JOIN hr_email em
            ON em.id_person = p.id_person
           AND em.platny = 1
           AND em.hlavni = 1
        WHERE p.id_person = ?
        LIMIT 1
    ";

    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) ? hr_normalize_employee_row($row) : null;
}

/**
 * Nacte aktualni doplnkove udaje pro editaci karty zamestnance.
 */
function hr_fetch_employee_edit_data(mysqli $db, int $idPerson): array
{
    $queries = [
        'adresa_op' => 'SELECT ulice, cp, mesto, psc, stat FROM hr_adresa WHERE id_person = ? AND typ = 0 AND platny = 1 ORDER BY id_adresa DESC LIMIT 1',
        'adresa_dorucovaci' => 'SELECT ulice, cp, mesto, psc, stat FROM hr_adresa WHERE id_person = ? AND typ = 1 AND platny = 1 ORDER BY id_adresa DESC LIMIT 1',
        'nouzovy_kontakt' => 'SELECT jmeno, vztah, telefon, email FROM hr_nouzovy_kontakt WHERE id_person = ? AND platny = 1 AND hlavni = 1 ORDER BY id_nouzovy_kontakt DESC LIMIT 1',
        'bankovni_ucet' => 'SELECT cislo_uctu, kod_banky, iban FROM hr_bankovni_ucet WHERE id_person = ? AND platny = 1 ORDER BY zmena DESC, id_bankovni_ucet DESC LIMIT 1',
        'user_role' => 'SELECT pr.id_role FROM hr_pristupovy_profil pr WHERE pr.id_person = ? AND pr.id_role IN (3, 5, 7, 9) ORDER BY FIELD(pr.id_role, 3, 5, 7, 9) LIMIT 1',
    ];
    $data = [];
    foreach ($queries as $key => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('i', $idPerson);
        $stmt->execute();
        $data[$key] = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
    }
    return $data;
}

/**
 * Doplni radek zamestnance o hodnoty pripravene pro zobrazeni.
 */
function hr_normalize_employee_row(array $row): array
{
    $jmeno = trim((string)($row['jmeno'] ?? ''));
    $druheJmeno = trim((string)($row['druhe_jmeno'] ?? ''));
    $prijmeni = trim((string)($row['prijmeni'] ?? ''));
    // Seznam i detail pouziji stejny osobni udaj; editor nadale pracuje se samostatnymi poli.
    $fullName = cb_osoba_jmeno($row,true);

    return $row + [
        'cele_jmeno' => $fullName !== '' ? $fullName : 'Bez jména',
        'inicialy' => hr_initials($jmeno, $prijmeni),
        'stav_label' => hr_stav_label((string)($row['stav'] ?? '')),
        'stav_badge' => ((string)($row['stav'] ?? '')) === 'aktivni' ? 'hr_success' : 'hr_neutral',
    ];
}

/**
 * Vytvori inicialy ze jmena a prijmeni.
 */
function hr_initials(string $jmeno, string $prijmeni): string
{
    $a = mb_substr(trim($jmeno), 0, 1);
    $b = mb_substr(trim($prijmeni), 0, 1);
    $out = mb_strtoupper($a . $b);
    return $out !== '' ? $out : '?';
}

/**
 * Prevede interni stav zamestnance na text pro zobrazeni.
 */
function hr_stav_label(string $stav): string
{
    return match ($stav) {
        'aktivni' => 'Aktivní',
        'neaktivni' => 'Neaktivní',
        'preruseny' => 'Přerušený',
        'ukonceny' => 'Ukončený',
        default => 'Příprava',
    };
}

/** Nacte vsechny nestornovane vztahy osoby; ucinnost vyhodnoti konkretni formular. */
function hr_fetch_employee_work_relations(mysqli $db, int $idPerson): array
{
    $stmt=$db->prepare('SELECT v.id_pracovni_vztah,v.id_pracovni_vztah_typ,v.datum_nastupu,v.datum_ukonceni,t.nazev AS vztah
        FROM hr_pracovni_vztah v JOIN hr_cis_pracovni_vztah_typ t ON t.id_pracovni_vztah_typ=v.id_pracovni_vztah_typ
        WHERE v.id_person=? AND v.platny=1 AND v.zruseno IS NULL ORDER BY v.datum_nastupu DESC,v.id_pracovni_vztah DESC');
    $stmt->bind_param('i',$idPerson); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    return $rows;
}
