<?php
declare(strict_types=1);
namespace RestiaDoplneniTest;

/* Izolovany regresni test automatickeho doplneni Restie. Skutecne funkce pracuji pouze
 * s pametovou evidenci a fiktivnim HTTP; test neotevira DB, sit ani produkcni bootstrap. */
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
if (PHP_SAPI !== 'cli') exit;
const CB_RESTIA_ONLINE_LIMIT = 2;
require_once __DIR__ . '/../../provoz/lib/format_datum_cas.php';

/** Nacte skutecne funkce do oddeleneho namespace bez spusteni importu pri require souboru. */
function nacti(array $names): void
{
    $tokens = token_get_all(file_get_contents(__DIR__ . '/../../provoz/lib/restia_online.php'));
    $loaded = [];
    for ($i = 0; $i < count($tokens); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $start = $i;
        $j = $i + 1;
        while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $names, true)) continue;
        $loaded[] = $tokens[$j][1];
        $code = ''; $depth = 0; $opened = false;
        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            $code .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { $depth++; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        eval('namespace RestiaDoplneniTest; use DateTimeImmutable; use DateTimeZone; use RuntimeException; use Throwable; ' . $code);
    }
    if (array_diff($names, $loaded)) throw new RuntimeException('Chybi testovana funkce.');
}

/** Vysledek SELECTu drzi jen testovaci radky. */
class mysqli_result
{
    public int $num_rows;
    public function __construct(private array $rows) { $this->num_rows = count($rows); }
    public function fetch_assoc(): ?array { return array_shift($this->rows); }
    public function free(): void {}
}

/** Falesne spojeni odmitne vse mimo ocekavane dotazy a savepointy. */
class mysqli
{
    public function prepare(string $sql): Statement { return new Statement($sql); }
    public function query(string $sql): bool
    {
        if (!preg_match('/^(SAVEPOINT |RELEASE SAVEPOINT |ROLLBACK TO SAVEPOINT )/', $sql)) {
            throw new RuntimeException('Neocekavany dotaz: ' . $sql);
        }
        return true;
    }
    public function begin_transaction(): void {}
    public function commit(): void {}
    public function rollback(): void {}
}

/** Simuluje SELECTy nad obj_import se stejnymi filtry jako produkce; nezapisuje do skutecne DB. */
class Statement
{
    private array $params = [];
    private array $rows = [];
    public function __construct(private string $sql) {}
    public function bind_param(string $types, &...$params): void { $this->params = &$params; }
    public function execute(): void
    {
        $p = $this->params;
        if (str_contains($this->sql, 'FROM objednavky_restia o')) {
            $this->rows = $GLOBALS['missingNames'] ? [['found' => 1]] : [];
            return;
        }
        if (!str_contains($this->sql, 'FROM obj_import')) throw new RuntimeException('Neocekavany SELECT.');
        $this->rows = array_values(array_filter($GLOBALS['imports'], function ($r) use ($p) {
            if (str_contains($this->sql, 'SELECT datum_od')) {
                return $r['id_pob'] === $p[1] && $r['typ_importu'] === $p[0] && $r['stav'] === $p[2];
            }
            if ($r['id_pob'] !== $p[0] || $r['stav'] !== 'ok' || $r['pocet_chyb'] !== 0) return false;
            if (str_contains($this->sql, 'plny_den=1')) {
                return $r['typ_importu'] === 'online' && $r['datum_od'] === $p[1] && $r['datum_do'] === $p[2]
                    && str_contains($r['poznamka'], ' plny_den=1');
            }
            return in_array($r['typ_importu'], ['online', 'historie'], true)
                && $r['datum_od'] >= $p[1] && $r['datum_od'] < $p[2];
        }));
        if (str_contains($this->sql, 'ORDER BY datum_od DESC')) {
            usort($this->rows, fn($a, $b) => strcmp($b['datum_od'], $a['datum_od']));
            $this->rows = array_slice($this->rows, 0, 1);
        }
    }
    public function get_result(): mysqli_result { return new mysqli_result($this->rows); }
    public function close(): void {}
}

/** Pomocna kontrola vzdy uvede konkretni porusenou vlastnost. */
function over(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
/** Zalozi zaznam importu v pameti pro presne zadany provozni den a pobocku. */
function zaznam(string $day, string $type = 'online', int $branch = 11, string $note = '', int $errors = 0): array
{
    $range = cb_restia_online_day_range_utc($day);
    return ['id_pob' => $branch, 'typ_importu' => $type, 'stav' => 'ok', 'pocet_chyb' => $errors,
        'datum_od' => $range['from_db'], 'datum_do' => $range['to_db'],
        'dokonceno' => $GLOBALS['now'], 'poznamka' => $note];
}
/** Cas testu je pevny; otevrene objednavky a posledni spolecny beh lze menit nezavisle. */
function cb_restia_online_current_workday_date(): string { return $GLOBALS['today']; }
function cb_restia_online_first_open_created_at(...$args): string { return $GLOBALS['firstOpen']; }
function cb_restia_online_status_updated_from(...$args): array { return ['from_db' => $GLOBALS['lastFrom']]; }
function cb_restia_online_day_lock_acquire(...$args): string { return 'test-lock'; }
function cb_restia_online_day_lock_release(...$args): void {}
function cb_restia_online_try_flush_api(...$args): void {}
function cb_restia_online_error_log(...$args): void {}
function db_zapis_log_chyby(...$args): void {}
function cb_restia_online_format_date_cs(string $date): string { return $date; }
/** Evidenci dokoncenych behu uklada pouze do pameti a zachova jeden zaznam pro pobocku a den. */
function cb_restia_online_obj_import_begin($db, $branch, $from, $to): int
{
    $key = $branch . ':' . substr($from, 0, 10);
    $GLOBALS['pending'] = [$key, $branch, $from, $to];
    return 1;
}
function cb_restia_online_obj_import_finish($db, $id, $count, $new, $changed, $errors, $note): void
{
    [$key, $branch, $from, $to] = $GLOBALS['pending'];
    $GLOBALS['imports'][$key] = ['id_pob' => $branch, 'typ_importu' => 'online', 'stav' => 'ok',
        'pocet_chyb' => $errors, 'datum_od' => $from, 'datum_do' => $to,
        'dokonceno' => $GLOBALS['now'], 'poznamka' => $note];
}
/** Transport filtruje testovaci objednavky skutecnym intervalem a strankuje po dvou. */
function cb_restia_get($endpoint, $query, $pos, $note): array
{
    $GLOBALS['requests'][] = $query;
    if ($GLOBALS['httpFail']) return ['ok' => 0, 'http_status' => 503, 'body' => 'test'];
    $orders = array_values(array_filter($GLOBALS['source'], fn($o) =>
        $o['createdAt'] >= $query['createdFrom'] && $o['createdAt'] < $query['createdTo']));
    return ['ok' => 1, 'http_status' => 200, 'total_count' => count($orders),
        'body' => json_encode(['data' => array_slice($orders, ($query['page'] - 1) * $query['limit'], $query['limit'])])];
}
/** Existujici objednavky predava skutecne vetvi importu pro preskoceni uzavrenych zaznamu. */
function cb_restia_online_existing_order_map($db, $ids): array { return array_intersect_key($GLOBALS['stored'], array_flip($ids)); }
function cb_restia_online_courier_needs_sync(...$args): bool { return false; }
/** Testovaci ulozeni pouziva Restia ID a umoznuje nasimulovat chybu jedine objednavky. */
function cb_restia_online_upsert_order($db, $branch, $order, $existing): array
{
    if ($order['id'] === $GLOBALS['failOrder']) throw new RuntimeException('Test chyby objednavky.');
    $GLOBALS['stored'][$order['id']] = ['id_obj' => count($GLOBALS['stored']) + 1, 'cas_uzavreni' => '2026-12-03 14:00:00'];
    return ['id_obj' => $GLOBALS['stored'][$order['id']]['id_obj'], 'is_new' => true];
}
function cb_restia_online_sync_children(...$args): void {}
function cb_restia_online_log_order(...$args): string { return 'test'; }

$checks = 0;
$today = '2026-12-03'; $now = '2026-12-03 15:00:00';
$lastFrom = '2026-12-03 14:58:00'; $firstOpen = ''; $missingNames = false;
$httpFail = false; $failOrder = ''; $requests = []; $stored = []; $source = [];
nacti(['cb_restia_online_import_dates', 'cb_restia_online_last_imported_workday_date',
    'cb_restia_online_created_from_for_day', 'cb_restia_online_day_range_utc',
    'cb_restia_online_normalize_ymd', 'cb_restia_online_next_date', 'cb_restia_online_local_to_utc_z',
    'cb_restia_online_import_day', 'cb_restia_online_get_orders', 'cb_restia_online_extract_orders']);
$conn = new mysqli();
$branch = ['id_pob' => 11, 'nazev' => 'Vršovice', 'active_pos_id' => 'test-pos', 'prvni_obj' => '2026-12-02'];
$imports = ['11:2026-12-03' => zaznam($today)];
$range = cb_restia_online_day_range_utc($today);
over(cb_restia_online_import_dates($conn, 11, $today, $branch['prvni_obj']) === ['2026-12-02', $today], 'Dnesni casteczne OK nezakryje vcerejsek');
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range) === $range, 'Stare casteczne OK nezkrati dnesek');
$imports = [];
over(cb_restia_online_import_dates($conn, 11, $today, $branch['prvni_obj']) === ['2026-12-02', $today], 'Nova pobocka zacne od otevreni');
$imports = [zaznam($today, 'online', 3, ' plny_den=1')];
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range) === $range, 'Uplny dnesek jine pobocky neopravnuje ke zkraceni');
$imports = [zaznam('2026-12-02', 'online', 11, ' plny_den=1')];
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range) === $range, 'Znacka vcerejska nezkrati novy provozni den');
$imports = [];
$imports['11:2026-12-03'] = zaznam($today);

// Vcetne prvni vcerejsi objednavky, noci, zacatku dneska a drive stazene dnesni objednavky.
foreach (['2026-12-02T07:00:00.000Z', '2026-12-02T19:00:00.000Z', '2026-12-03T02:00:00.000Z',
    '2026-12-03T07:00:00.000Z', '2026-12-03T09:00:00.000Z', '2026-12-03T13:59:00.000Z'] as $i => $time) {
    $source[] = ['id' => 'obj-' . $i, 'createdAt' => $time];
}
$stored['obj-5'] = ['id_obj' => 1, 'cas_uzavreni' => $now];
$dates = cb_restia_online_import_dates($conn, 11, $today, $branch['prvni_obj']);
foreach ($dates as $date) cb_restia_online_import_day($conn, [], $branch, $date);
over(count($stored) === 6 && count(array_diff(array_column($source, 'id'), array_keys($stored))) === 0, 'Skutecny import doplni vsechny stranky vcerejska i dneska');
over($stored['obj-5']['id_obj'] === 1, 'Existujici uzavrena objednavka se znovu nevklada ani nemeni');
over(count($requests) === 4 && $requests[0]['createdFrom'] === '2026-12-02T07:00:00.000Z'
    && $requests[2]['createdFrom'] === '2026-12-03T07:00:00.000Z', 'Oba dny se dotazuji od 08:00 vcetne strankovani');
over(str_contains($imports['11:2026-12-03']['poznamka'], ' plny_den=1'), 'Uspesne doplneni potvrdi plny zacatek dneska');
over(cb_restia_online_import_dates($conn, 11, $today, $branch['prvni_obj']) === [$today], 'Dalsi beh uz vcerejsek neopakuje');
$short = cb_restia_online_created_from_for_day($conn, 11, $today, $range);
over($short['from_db'] === $lastFrom, 'Po doplneni se obnovi kratky prubezny interval');
cb_restia_online_import_day($conn, [], $branch, $today);
over(substr_count($imports['11:2026-12-03']['poznamka'], ' plny_den=1') === 1, 'Prubezny import zachova prave jednu znacku');
$firstOpen = '2026-12-03 10:00:00';
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range)['from_db'] === $firstOpen, 'Otevrena starsi objednavka zustava v prubeznem rozsahu');
$firstOpen = '';

// Neuspesny dnesek po uspesnem vcerejsku musi znovu nacist i drive vynechany zacatek.
$imports['11:2026-12-03'] = zaznam($today);
$httpFail = true;
try { cb_restia_online_import_day($conn, [], $branch, $today); throw new RuntimeException('Chyba HTTP se ztratila.'); }
catch (RuntimeException $e) { over(str_contains($e->getMessage(), 'HTTP=503'), 'Chyba HTTP zustava chybou'); }
$httpFail = false;
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range) === $range, 'Po chybe HTTP se opakuje cely dnesek');
$stored = []; $failOrder = 'obj-3';
$failed = cb_restia_online_import_day($conn, [], $branch, $today);
over($failed['errors'] === 1 && !str_contains($imports['11:2026-12-03']['poznamka'], ' plny_den=1'), 'Chyba jedine objednavky nepotvrdi uplne nacteni');
over(cb_restia_online_created_from_for_day($conn, 11, $today, $range) === $range, 'Po chybe objednavky se opakuje cely dnesek');
$failOrder = '';
cb_restia_online_import_day($conn, [], $branch, $today);
over(count($stored) === 3 && str_contains($imports['11:2026-12-03']['poznamka'], ' plny_den=1'), 'Opakovani doplni chybnou objednavku bez duplicit');

// Historie ostatnich pobocek, starsi mezery a chyby se nesmeji povazovat za pokryti Vrsovic.
$imports = [zaznam('2026-12-01', 'historie'), zaznam('2026-12-02', 'historie', 3), zaznam($today)];
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-01') === ['2026-12-02', $today], 'Hotova historie se neopakuje, cizi pobocka nezakryje mezeru');
$imports[] = zaznam('2026-12-02', 'online', 11, '', 1);
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-01') === ['2026-12-02', $today], 'Den s chybnou objednavkou zustane k doplneni');
$imports = [zaznam('2026-12-02')]; $imports[0]['dokonceno'] = '2026-12-02 20:00:00';
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-02') === ['2026-12-02', $today], 'Vcerejsi prubezny import nenahradi uzavreni celeho dne');
$imports = [zaznam('2026-12-01', 'historie'), zaznam('2026-12-02', 'historie'), zaznam($today)];
$imports[0]['datum_od'] = '2026-12-01 06:00:00';
$imports[0]['datum_do'] = '2026-12-02 05:59:59';
$imports[1]['datum_od'] = '2026-12-02 06:00:00';
$imports[1]['datum_do'] = '2026-12-03 05:59:59';
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-01') === [$today], 'Kompletni historie zustane bez opakovani');
$missingNames = true;
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-01') === ['2026-12-02', $today], 'Zachovano doplneni chybejicich nazvu polozek');
$missingNames = false;
over(cb_restia_online_import_dates($conn, 11, $today, '') === [$today], 'Chybejici datum otevreni zachova dosavadni chovani');
$imports = [];
over(cb_restia_online_import_dates($conn, 11, $today, '2026-12-04') === [$today], 'Budouci datum otevreni nevytvori zaporny rozsah');
$today = '2026-10-25';
$dst = cb_restia_online_day_range_utc('2026-10-24');
over((new DateTimeImmutable($dst['to_z']))->getTimestamp() - (new DateTimeImmutable($dst['from_z']))->getTimestamp() === 25 * 3600, 'Prechod na zimni cas zachova cely provozni den');
echo 'OK: ' . $checks . " kontrol, bez DB a site\n";
