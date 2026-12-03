<?php
declare(strict_types=1);
// Regresni kontrola skutecneho seznamu chybejicich reportu; fiktivni data, bez pripojeni nebo zapisu do DB.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../provoz/lib/denni_report_data.php';

// Vysledky ctecich dotazu ziji pouze v pameti.
class ReportOpenResult extends mysqli_result
{
    private int $index = 0;
    public function __construct(private array $rows) {}
    public function fetch_assoc(): array|null|false { return $this->rows[$this->index++] ?? null; }
    public function fetch_all(int $mode = MYSQLI_NUM): array { return $this->rows; }
    public function free(): void {}
}
// Parametry skutecne funkce se pouziji k vyberu ulozenych reportu z fixture.
class ReportOpenStmt extends mysqli_stmt
{
    private array $params = [];
    public function __construct(private ReportOpenDb $db) {}
    public function bind_param(string $types, mixed &...$vars): bool { $this->params = &$vars; return true; }
    public function execute(?array $params = null): bool { return true; }
    public function close(): true { return true; }
    public function get_result(): mysqli_result|false
    {
        [$branch, $from, $to] = $this->params;
        return new ReportOpenResult(array_values(array_filter($this->db->saved,
            static fn(array $r): bool => $r['id_pob'] === $branch && $r['datum_reportu'] >= $from && $r['datum_reportu'] <= $to)));
    }
}
// Neznamy dotaz test ukonci, takze nelze omylem spustit zapis ani pouzit skutecnou DB.
class ReportOpenDb extends mysqli
{
    public function __construct(public array $starts, public array $saved = [], public array $closed = []) {}
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if ($query === 'SELECT id_pob,prvni_obj FROM pobocka') return new ReportOpenResult($this->starts);
        if ($query === 'SELECT mesic, den FROM pobocka_zavreno ORDER BY mesic ASC, den ASC') return new ReportOpenResult($this->closed);
        throw new RuntimeException('Nepovoleny dotaz: ' . $query);
    }
    public function prepare(string $query): mysqli_stmt|false
    {
        if (!str_contains($query, 'SELECT DISTINCT datum_reportu') || !str_contains($query, 'FROM reporty_is')) throw new RuntimeException('Nepovoleny dotaz.');
        return new ReportOpenStmt($this);
    }
}
$checks = 0;
// Porovnavame konkretni vysledne dny, nejen pritomnost kontroly ve zdrojovem kodu.
$over = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
$db = new ReportOpenDb([
    ['id_pob'=>11, 'prvni_obj'=>'2026-12-01'],
    ['id_pob'=>42, 'prvni_obj'=>'2026-12-02'],
    ['id_pob'=>43, 'prvni_obj'=>'2027-01-01'],
    ['id_pob'=>44, 'prvni_obj'=>null],
    ['id_pob'=>1, 'prvni_obj'=>'2020-01-01'],
    ['id_pob'=>7, 'prvni_obj'=>'2020-01-01'],
]);
$today = new DateTimeImmutable('2026-12-03', new DateTimeZone('Europe/Prague'));
$dates = static fn(int $branch): array => cb_denni_report_missing_notice_dates($db, $branch, $today);
$over($dates(11) === ['2026-12-01','2026-12-02'], 'Vrsovice nesmi pozadovat listopadove reporty.');
$over($dates(42) === ['2026-12-02'], 'Jina pobocka nebo fransiza pouzije vlastni otevreni vcetne prvniho dne.');
$over($dates(43) === [], 'Budouci otevreni nevytvari chybejici reporty.');
$over($dates(44) === [], 'Nevyplnene otevreni nevytvari chybejici reporty.');
$over($dates(999) === [], 'Neznama pobocka nevytvari chybejici reporty.');
$over($dates(7) === [], 'Vyroba nema restauracni povinne reporty.');
$old = $dates(1);
$over(count($old) === 12 && $old[0] === '2026-11-21' && end($old) === '2026-12-02', 'Existujici pobocce zustava cely puvodni kontrolovany rozsah.');
$db->saved = [['id_pob'=>11, 'datum_reportu'=>'2026-12-01']];
$over($dates(11) === ['2026-12-02'], 'Ulozeny report po otevreni neni chybejici.');
$db->closed = [['mesic'=>12, 'den'=>2]];
$over($dates(11) === [], 'Zavreny den se nevyzaduje ani po otevreni.');
$over(cb_denni_report_missing_notice_dates($db, 11, new DateTimeImmutable('2026-12-01')) === [], 'V den otevreni nejsou starsi reporty vyzadovany.');
echo "OK: $checks kontrol, bez pristupu do DB.\n";
