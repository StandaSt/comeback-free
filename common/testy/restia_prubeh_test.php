<?php
declare(strict_types=1);
namespace RestiaPrubehTest;

/* Izolovane overuje skutecne mereni a prubeh celeho importu. DB a HTTP nahrazuje pametovymi
 * objekty; jediny testovaci soubor v tmp po sobe vzdy odstrani. */
use RuntimeException;
require_once __DIR__ . '/../../provoz/lib/restia_prubeh.php';
if (PHP_SAPI !== 'cli') exit;

/** Kazde tvrzeni pojmenuje pozadovane chovani loaderu nebo serveroveho mereni. */
function over(bool $ok, string $popis): void
{
    if (!$ok) {
        $GLOBALS['assertFailures'][] = $popis;
        throw new RuntimeException($popis);
    }
    $GLOBALS['checks']++;
}

/** Nacte skutecnou ridici funkci bez bootstrapu, ktery by spustil skutecny import. */
function nactiBeh(): void
{
    $tokens = token_get_all(file_get_contents(__DIR__ . '/../../provoz/lib/restia_online.php'));
    for ($i = 0; $i < count($tokens); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $start = $i; $j = $i + 1;
        while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || $tokens[$j][1] !== 'cb_restia_online_run') continue;
        $code = ''; $depth = 0; $opened = false;
        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i]; $code .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { $opened = true; $depth++; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        eval('namespace RestiaPrubehTest; use Throwable; ' . $code);
        return;
    }
    throw new RuntimeException('Chybi ridici funkce importu.');
}

/** Adapter meni pouze cestu souboru; veskere mereni a ukladani provadi produkcni trida. */
class CbRestiaPrubeh
{
    private \CbRestiaPrubeh $skutecny;
    public function __construct(int $id) { $this->skutecny = new \CbRestiaPrubeh($id, $GLOBALS['path']); }
    public function zacitPobocku(int $id, string $nazev): void { $this->skutecny->zacitPobocku($id, $nazev); }
    public function dokoncitPobocku(bool $ok): void { $this->skutecny->dokoncitPobocku($ok); }
    public function dokoncit(bool $ok): void { $this->skutecny->dokoncit($ok); }
}
/** Pouze zapnuti importu; jakykoliv jiny SQL dotaz je chyba testu. */
class mysqli
{
    public function query(string $sql): Result
    {
        if (!str_contains($sql, 'SELECT restia_online')) throw new RuntimeException('Neocekavane SQL.');
        return new Result();
    }
}
class Result
{
    public function fetch_assoc(): array { return ['restia_online' => 1]; }
    public function free(): void {}
}
/** Fiktivni zdroje testu odpovidaji dvema pobockam; Vrsovice nacitaji dva dny. */
function db(): mysqli { return new mysqli(); }
function cb_restia_online_get_auth(): array { return []; }
function cb_restia_online_active_id_akce($db): int { return 412; }
function cb_restia_online_current_workday_date(): string { return '2026-12-03'; }
function cb_restia_online_active_branches($db): array
{
    return [['id_pob' => 11, 'nazev' => 'Vršovice', 'prvni_obj' => '2026-12-02'], ['id_pob' => 3, 'nazev' => 'Zličín']];
}
function cb_restia_online_import_dates($db, $id, $today, $first): array
{
    return $id === 11 ? ['2026-12-02', $today] : [$today];
}
/** Prubeh se kontroluje jeste uvnitr importu, pred jeho dokoncenim a odpovedi klientovi. */
function cb_restia_online_import_day($db, $auth, $branch, $date): array
{
    $stav = \CbRestiaPrubeh::nacist(412, $GLOBALS['path']);
    $last = end($stav['branches']);
    over($last['id_pob'] === $branch['id_pob'] && $last['status'] === 'running', 'Pobocka je viditelna uz behem importu dne');
    if ($branch['id_pob'] === 3) {
        over($stav['branches'][0]['status'] === ($GLOBALS['orderError'] ? 'error' : 'done'), 'Dokoncene Vrsovice zustavaji pri aktualizaci Zlicina');
        $GLOBALS['firstMs'] = $stav['branches'][0]['elapsed_ms'];
    }
    usleep(30000);
    if ($GLOBALS['fatal']) throw new RuntimeException('Test chyby HTTP.');
    return ['errors' => $GLOBALS['orderError'] ? 1 : 0, 'nove' => 1, 'aktualizace' => 0, 'ignore' => 0,
        'created_from' => $date . 'T07:00:00Z', 'created_to' => '2026-12-04T07:00:00Z'];
}
function cb_restia_online_insert_branch_progress(...$args): void {}
function cb_restia_online_progress_emit(...$args): void {}

$checks = 0; $fatal = false; $orderError = false; $firstMs = null; $assertFailures = [];
$path = tempnam(__DIR__ . '/../tmp', 'restia_test_');
try {
    nactiBeh();
    $start = hrtime(true);
    $vysledek = cb_restia_online_run();
    $elapsed = (hrtime(true) - $start) / 1000000;
    $stav = \CbRestiaPrubeh::nacist(412, $path);
    over($vysledek['chyba'] === '' && $stav['finished'], 'Uspesny beh je dokonceny');
    over(array_column($stav['branches'], 'status') === ['done', 'done'], 'Obe pobocky zustanou hotove v puvodnim poradi');
    $times = array_column($stav['branches'], 'elapsed_ms');
    over($times[0] >= 60 && $times[1] >= 30 && abs(array_sum($times) - $elapsed) < 30, 'Casy odpovidaji skutecnemu mereni a zahrnuji oba dny Vrsovic');
    over($times[0] === $firstMs, 'Cas hotove pobocky se pri dalsi pobocce nemeni');
    over(\CbRestiaPrubeh::nacist(411, $path) === [], 'Cizi beh nedostane stare radky');
    $orderError = true;
    cb_restia_online_run();
    $stav = \CbRestiaPrubeh::nacist(412, $path);
    over(array_column($stav['branches'], 'status') === ['error', 'error'], 'Chyby objednavek se neoznaci jako aktualizovano');
    $orderError = false; $fatal = true;
    $vysledek = cb_restia_online_run();
    $stav = \CbRestiaPrubeh::nacist(412, $path);
    over($stav['finished'] && count($stav['branches']) === 1 && $stav['branches'][0]['status'] === 'error'
        && $vysledek['chyba'] !== '', 'Vyjimka ukonci rozpracovanou pobocku chybou');
    file_put_contents($path, '{poskozeny JSON');
    over(\CbRestiaPrubeh::nacist(412, $path) === [], 'Poskozeny docasny stav nezastavi cteni');
    over(\CbRestiaPrubeh::nacist(412, $path . '.chybi') === [], 'Chybejici docasny stav je prazdny');
    if ($assertFailures) throw new RuntimeException(implode('; ', $assertFailures));
    echo 'OK: ' . $checks . ' kontrol, mereno ' . number_format($elapsed, 2, ',', '') . " ms, bez DB a site\n";
} finally {
    unlink($path);
}
