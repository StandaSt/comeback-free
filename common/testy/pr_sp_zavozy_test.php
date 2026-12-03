<?php
declare(strict_types=1);
/* Izolovane overuje skutecne planovani verzi a transakcni zapis kalendare na pametove
 * nahrade DB. Neotevira skutecne spojeni a zadna provozni data nemeni. */
namespace SpZavozyTest;
use RuntimeException;
use Throwable;
require_once __DIR__ . '/../../provoz/lib/pr_sp_zavozy.php';
if (PHP_SAPI !== 'cli') exit;

/** Selhani pojmenuje konkretni pozadovanou ochranu historie nebo vstupu. */
function over(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
/** Overi skutecne vyhozenou chybu, ne jen libovolny nenulovy navrat. */
function odmitne(callable $fn, string $label, int $code = 0): void
{
    try { $fn(); } catch (Throwable $e) { over($code === 0 || $e->getCode() === $code, $label . ': kod chyby'); return; }
    throw new RuntimeException($label);
}
/** Testovaci pravidlo ma stejne sloupce a retezce jako mysqli fetch_assoc. */
function radek(int $id, string $from, ?string $to = null, int $day = 2): array
{
    return ['id_zavoz' => (string)$id, 'id_pob' => '11', 'den_objednani' => (string)$day,
        'posun_zavozu_dni' => '2', 'cas_zavozu_od' => null, 'cas_zavozu_do' => null,
        'pouzitelne_od_dne' => '1', 'preferovane_od_dne' => '2', 'max_stari_dni' => '5',
        'platnost_od' => $from, 'platnost_do' => $to];
}

/** Nacte skutecne DB funkce pod testovacim namespace, pristup a transport maji bezpecne nahrady. */
function nacti(): void
{
    $names = ['pr_sp_zavozy_nacti', 'pr_sp_zavozy_uloz'];
    $tokens = token_get_all(file_get_contents(__DIR__ . '/../../provoz/db/pr_sp_zavozy.php'));
    $found = [];
    for ($i = 0; $i < count($tokens); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $start = $i; $j = $i + 1;
        while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $names, true)) continue;
        $found[] = $tokens[$j][1]; $code = ''; $depth = 0; $opened = false;
        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i]; $code .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { $opened = true; $depth++; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        eval('namespace SpZavozyTest; use Throwable; use RuntimeException; ' . $code);
    }
    if (array_diff($names, $found)) throw new RuntimeException('Chybi testovana DB funkce.');
}

/** Falesne spojeni uklada transakce pouze do pameti a umoznuje simulovat selhani INSERTu. */
class mysqli
{
    public array $rows = [];
    public array $snapshot = [];
    public array $events = [];
    public bool $fail = false;
    public bool $active = true;
    public function prepare(string $sql): Statement { return new Statement($this, $sql); }
    public function begin_transaction(): void { $this->snapshot = $this->rows; $this->events[] = 'begin'; }
    public function commit(): void { $this->events[] = 'commit'; }
    public function rollback(): void { $this->rows = $this->snapshot; $this->events[] = 'rollback'; }
}
class Result
{
    public int $num_rows;
    public function __construct(private array $rows) { $this->num_rows = count($rows); }
    public function fetch_all(int $mode): array { return $this->rows; }
}
/** Pouzije skutecne SQL a jeho svazane parametry; neocekavany prikaz test zastavi. */
class Statement
{
    private array $params = [];
    private array $rows = [];
    public function __construct(private mysqli $db, private string $sql) {}
    public function bind_param(string $types, &...$params): void
    {
        if (strlen($types) !== count($params) || substr_count($this->sql, '?') !== count($params)) throw new RuntimeException('Chybne parametry SQL.');
        $this->params = &$params;
    }
    public function execute(): void
    {
        $p = $this->params;
        if (str_starts_with($this->sql, 'SELECT id_pob')) {
            $this->db->events[] = 'branch-lock';
            $this->rows = $this->db->active ? [['id_pob' => $p[0]]] : [];
        } elseif (str_starts_with($this->sql, 'SELECT *')) {
            $this->db->events[] = 'rows-lock';
            $this->rows = array_values(array_filter($this->db->rows, fn($r) => (int)$r['id_pob'] === $p[0]));
            usort($this->rows, fn($a, $b) => [$a['platnost_od'], (int)$a['id_zavoz']] <=> [$b['platnost_od'], (int)$b['id_zavoz']]);
        } elseif (str_starts_with($this->sql, 'UPDATE pr_sp_zavozy SET platnost_do')) {
            foreach ($this->db->rows as &$r) if ((int)$r['id_zavoz'] === $p[1] && (int)$r['id_pob'] === $p[2]) $r['platnost_do'] = $p[0];
            $this->db->events[] = 'close';
        } elseif (str_starts_with($this->sql, 'INSERT')) {
            if ($this->db->fail) throw new RuntimeException('Simulovana chyba INSERT.');
            $r = radek(count($this->db->rows) + 10, $p[8], $p[9], $p[1]);
            [$r['id_pob'], $r['den_objednani'], $r['posun_zavozu_dni'], $r['cas_zavozu_od'], $r['cas_zavozu_do'],
                $r['pouzitelne_od_dne'], $r['preferovane_od_dne'], $r['max_stari_dni']] = array_slice($p, 0, 8);
            $this->db->rows[] = $r; $this->db->events[] = 'insert';
        } elseif (str_starts_with($this->sql, 'UPDATE pr_sp_zavozy SET posun')) {
            foreach ($this->db->rows as &$r) if ((int)$r['id_zavoz'] === $p[7] && (int)$r['id_pob'] === $p[8]) {
                [$r['posun_zavozu_dni'], $r['cas_zavozu_od'], $r['cas_zavozu_do'], $r['pouzitelne_od_dne'],
                    $r['preferovane_od_dne'], $r['max_stari_dni'], $r['platnost_do']] = array_slice($p, 0, 7);
            }
            $this->db->events[] = 'update';
        } else throw new RuntimeException('Neocekavane SQL.');
    }
    public function get_result(): Result { return new Result($this->rows); }
    public function close(): void {}
}
/** Omitnuti rozsahu probiha pred jakoukoli transakci nebo pokusem o zapis. */
function pr_sp_zavozy_over_pristup(mysqli $db, int $branch): void
{
    if ($branch !== 11 || !$GLOBALS['authorized']) throw new RuntimeException('Pristup odepren.', 403);
}

/** Izolovany endpoint pouziva stejne pametove spojeni a nahrady autorizace; zadny bootstrap IS. */
function db(): mysqli { $GLOBALS['apiDbCalls']++; return $GLOBALS['apiDb']; }
function cb_session_validate_after_login(): bool { return $GLOBALS['apiLoginValid']; }
function pr_sp_muze_editovat(): bool { return $GLOBALS['apiSessionRight']; }
function cb_prebrani_prav_profil($user): ?array { return null; }
function cb_db_prava_cti($db, $user): array { return $GLOBALS['apiFreshRights']; }
function pr_sp_zapis_prava(array $rights): bool { return !empty($rights['allowed']); }
function header($header): void {}
function http_response_code(int $code): void { $GLOBALS['apiStatus'] = $code; }

/** Spusti skutecne telo API bez include konfigurace a zachyti jeho JSON i HTTP stav. */
function api(array $post, string $method = 'POST'): array
{
    $_POST = $post; $_SERVER['REQUEST_METHOD'] = $method;
    $GLOBALS['apiStatus'] = 200;
    $code = file_get_contents(__DIR__ . '/../../provoz/api/pr_sp_zavozy.php');
    $code = substr($code, strpos($code, "header('Content-Type:"));
    ob_start();
    try { eval('namespace SpZavozyTest; use Throwable; use RuntimeException; use InvalidArgumentException; use mysqli_sql_exception; ' . $code); }
    finally { $json = ob_get_clean(); }
    return ['status' => $GLOBALS['apiStatus'], 'body' => json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
}

$checks = 0; $authorized = true;
$today = '2026-12-03';
$input = ['day' => '2', 'effective' => $today, 'until' => '', 'delay' => '2', 'time_from' => '', 'time_to' => '',
    'usable' => '1', 'preferred' => '2', 'max_age' => '5', 'action' => 'nastavit'];
$change = pr_sp_zavozy_zmena($input, $today);
over(pr_sp_zavozy_plan([], $change, $today) === [['type' => 'insert', 'id' => null, 'end' => null]], 'Prvni pravidlo Vrsovic lze zalozit dnes');
foreach (['day'=>'2.5', 'delay'=>'1.5', 'usable'=>'-1', 'max_age'=>'0', 'time_from'=>'25:00', 'effective'=>'2026-02-30', 'until'=>'2026-12-01', 'action'=>'smazat'] as $field => $value) {
    odmitne(fn() => pr_sp_zavozy_zmena(array_replace($input, [$field => $value]), $today), 'Odmitnuti vstupu ' . $field);
}
odmitne(fn() => pr_sp_zavozy_zmena(array_replace($input, ['time_from' => '19:00']), $today), 'Neuplne casove okno');
odmitne(fn() => pr_sp_zavozy_zmena(array_replace($input, ['time_from' => '21:00', 'time_to' => '19:00']), $today), 'Obracene casove okno');
odmitne(fn() => pr_sp_zavozy_zmena(array_replace($input, ['preferred' => '6']), $today), 'Stari testa za mezemi');
odmitne(fn() => pr_sp_zavozy_zmena(array_replace($input, ['effective' => '2026-12-02']), $today), 'Zakaz zpetne ucinnosti');
$rows = [radek(1, '2026-01-01')];
odmitne(fn() => pr_sp_zavozy_plan($rows, $change, $today), 'Existujici dnesek se neprepisuje');
$futureInput = array_replace($input, ['effective' => '2026-12-04', 'time_from' => '19:00', 'time_to' => '21:00']);
$future = pr_sp_zavozy_zmena($futureInput, $today);
$ops = pr_sp_zavozy_plan($rows, $future, $today);
over($ops === [['type'=>'close','id'=>1,'end'=>$today], ['type'=>'insert','id'=>null,'end'=>null]], 'Stara verze se uzavre bez zmeny jejich hodnot');
$scheduled = [radek(1, '2026-01-01', '2026-12-09'), radek(2, '2026-12-10')];
over(pr_sp_zavozy_plan($scheduled, $future, $today)[1]['end'] === '2026-12-09', 'Naplanovana dalsi verze automaticky omezi novou');
odmitne(fn() => pr_sp_zavozy_plan($scheduled, array_replace($future, ['to'=>'2026-12-12']), $today), 'Vyplneny prekryv budoucnosti se odmitne');
over(pr_sp_zavozy_plan($scheduled, array_replace($future, ['from'=>'2026-12-10']), $today) === [['type'=>'update','id'=>2,'end'=>null]], 'Uprava dosud neucinne verze nezmeni historii');
odmitne(fn() => pr_sp_zavozy_plan([radek(1, '2026-01-01'),radek(2, '2026-12-10')], $future, $today), 'Existujici prekryvy se nesmi zamaskovat');
over(pr_sp_zavozy_plan([radek(1, '2026-01-01', '2026-12-02')], $change, $today)[0]['type'] === 'insert', 'Mezera po uzavrene historii dovoluje nove pravidlo');
over(pr_sp_zavozy_plan([radek(1, '2026-01-01', null, 4)], $change, $today)[0]['type'] === 'insert', 'Ostatni dny objednavani se nemeni');
$ending = pr_sp_zavozy_zmena(['day'=>'2','effective'=>'2026-12-04','action'=>'ukoncit'], $today);
over(pr_sp_zavozy_plan($rows, $ending, $today) === [['type'=>'close','id'=>1,'end'=>$today]], 'Ukonceni jen uzavre historii bez mazani');
odmitne(fn() => pr_sp_zavozy_plan([], $ending, $today), 'Nelze ukoncit neexistujici pravidlo');
odmitne(fn() => pr_sp_zavozy_plan([radek(1, '2026-12-04')], $ending, $today), 'Ukonceni nevytvori neplatny interval do pred od');
over(pr_sp_zavozy_otisk($rows) !== pr_sp_zavozy_otisk($scheduled), 'Otisk zahrnuje i budoucnost');

nacti();
$db = new mysqli();
pr_sp_zavozy_uloz($db, 11, $input, pr_sp_zavozy_otisk([]), $today);
over(count($db->rows) === 1 && end($db->events) === 'commit', 'Skutecny zapis vytvori prvni kalendar v jedne transakci');
over(array_slice($db->events, 0, 3) === ['begin','branch-lock','rows-lock'], 'Prvni zapis zamyka i prazdnou pobocku pred ctenim otisku');
$db->rows = $rows; $db->events = [];
pr_sp_zavozy_uloz($db, 11, $futureInput, pr_sp_zavozy_otisk($rows), $today);
over(count($db->rows) === 2 && $db->rows[0]['platnost_do'] === $today && $db->rows[0]['posun_zavozu_dni'] === '2', 'Skutecny zapis zachova starou verzi a vlozi novou');
over($db->rows[1]['cas_zavozu_od'] === '19:00:00' && $db->rows[1]['platnost_od'] === '2026-12-04', 'Ulozi se nove okno a datum');
$db->rows = $rows; $db->fail = true;
odmitne(fn() => pr_sp_zavozy_uloz($db, 11, $futureInput, pr_sp_zavozy_otisk($rows), $today), 'Chyba vlozeni');
over($db->rows === $rows && end($db->events) === 'rollback', 'Chyba vlozeni vrati i uzavreni puvodni verze');
$db->fail = false; $db->rows = $scheduled;
odmitne(fn() => pr_sp_zavozy_uloz($db, 11, $futureInput, pr_sp_zavozy_otisk($rows), $today), 'Soubecne zmenena budoucnost', 409);
over($db->rows === $scheduled && end($db->events) === 'rollback', 'Stary otisk nic neprepise');
$db->rows = $scheduled;
pr_sp_zavozy_uloz($db, 11, array_replace($futureInput, ['effective'=>'2026-12-10','delay'=>'3']), pr_sp_zavozy_otisk($scheduled), $today);
over(count($db->rows) === 2 && $db->rows[0] === $scheduled[0] && $db->rows[1]['posun_zavozu_dni'] === 3, 'Skutecna uprava budouci verze nemeni predchozi historii');
$db->rows = $rows;
pr_sp_zavozy_uloz($db, 11, ['day'=>'2','effective'=>'2026-12-04','action'=>'ukoncit'], pr_sp_zavozy_otisk($rows), $today);
over(count($db->rows) === 1 && $db->rows[0]['platnost_do'] === $today, 'Skutecne ukonceni pravidlo nemaze');
$db->events = []; $authorized = false;
odmitne(fn() => pr_sp_zavozy_uloz($db, 11, $input, pr_sp_zavozy_otisk([]), $today), 'Chybejici opravneni', 403);
over($db->events === [], 'Bez opravneni se nezahaji zapis');
$authorized = true;
odmitne(fn() => pr_sp_zavozy_uloz($db, 3, $input, pr_sp_zavozy_otisk([]), $today), 'Cizi pobocka', 403);
$db->active = false;
odmitne(fn() => pr_sp_zavozy_uloz($db, 11, $input, pr_sp_zavozy_otisk($scheduled), $today), 'Mezitim deaktivovana pobocka', 403);
$apiDb = new mysqli(); $apiDbCalls = 0; $apiLoginValid = true; $apiSessionRight = true;
$apiFreshRights = ['allowed'=>true];
$_SESSION = ['login_ok'=>true,'cb_user'=>['id_user'=>1],'pr_sp_zavozy_token'=>'test-token'];
$post = array_replace($input, ['effective'=>date('Y-m-d'),'branch'=>'11','token'=>'test-token','version'=>pr_sp_zavozy_otisk([])]);
over(api($post, 'GET')['status'] === 405 && $apiDbCalls === 0, 'Skutecne API GET nezahaji DB operaci');
over(api(array_replace($post, ['token'=>'cizi']))['status'] === 403 && $apiDbCalls === 0, 'Skutecne API odmitne CSRF pred DB');
$apiLoginValid = false;
over(api($post)['status'] === 401 && $apiDbCalls === 0, 'Skutecne API odmitne propadlou relaci');
$apiLoginValid = true; $apiSessionRight = false;
over(api($post)['status'] === 403 && $apiDbCalls === 0, 'Skutecne API odmitne chybejici pravo pred DB');
$apiSessionRight = true; $apiFreshRights = [];
over(api($post)['status'] === 403 && $apiDb->events === [], 'Skutecne API znovu overi dnesni prava a nic nezapise');
$apiFreshRights = ['allowed'=>true];
over(api(array_replace($post, ['branch'=>'3']))['status'] === 403 && $apiDb->events === [], 'Skutecne API nepovoli cizi pobocku');
over(api(array_replace($post, ['version'=>'neplatny']))['status'] === 400 && $apiDb->events === [], 'Skutecne API odmitne neplatny otisk');
$answer = api($post);
over($answer['status'] === 200 && $answer['body']['ok'] && count($apiDb->rows) === 1, 'Skutecne API provede autorizovane ulozeni jen v pameti');
over(api($post)['status'] === 409 && count($apiDb->rows) === 1, 'Skutecne API vrati kolizi pri opakovanem starem formulare');
echo 'OK: ' . $checks . " kontrol kalendare, bez DB a site\n";
