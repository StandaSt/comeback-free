<?php
declare(strict_types=1);
/* Bez databáze ověřuje duplicity kontaktů a odmítnutí skutečných HR ukládacích funkcí před prvním zápisem. Spouštět php -n. */
if (extension_loaded('mysqli')) throw new RuntimeException('Test spouštějte pomocí php -n.');
class CbUserVisibleException extends RuntimeException {}

/** Paměťový výsledek poskytuje jen operace používané čtecí kontrolou. */
class HrKontaktResult {
    private int $position = 0;
    public function __construct(private array $rows) {}
    public function fetch_assoc(): ?array { return $this->rows[$this->position++] ?? null; }
    public function free(): void {}
}

/** Povolí pouze čtení kontaktů a původní předběžnou kontrolu user; jakýkoli zápis test ukončí. */
class mysqli {
    public array $emails = [], $phones = [], $queries = [];
    public bool $rolledBack = false;
    public function query(string $sql): HrKontaktResult {
        $this->queries[] = $sql;
        if (!str_contains($sql, 'WHERE platny=1') || !str_contains($sql, 'FOR UPDATE')) throw new RuntimeException('Chybí filtr platnosti nebo zámek.');
        $rows = str_contains($sql, 'FROM hr_email ') ? $this->emails : (str_contains($sql, 'FROM hr_telefon ') ? $this->phones : throw new RuntimeException('Nepovolený dotaz.'));
        return new HrKontaktResult(array_values(array_filter($rows, static fn($r) => $r['platny'] === 1)));
    }
    public function prepare(string $sql): object {
        if ($sql !== 'SELECT id_user FROM user WHERE email = ? LIMIT 1') throw new RuntimeException('Ukládání pokračovalo za kontrolu kontaktů.');
        return new class {
            public function bind_param($types, &...$params): void {}
            public function execute(): void {}
            public function get_result(): HrKontaktResult { return new HrKontaktResult([]); }
            public function close(): void {}
        };
    }
}
require __DIR__ . '/../../hr/hr_db/hr_kontakty_duplicity.php';
$count = 0;
/** Každé nesplněné očekávání vrací neúspěšný proces. */
function kontakt_check(bool $ok): void { global $count; if (!$ok) throw new RuntimeException('Neúspěšná kontrola ' . ($count + 1)); $count++; }
/** Ověří srozumitelné odmítnutí a identifikaci vlastníka, bez zapisování do DB. */
function kontakt_odmitne(callable $action, string $message): void {
    try { $action(); } catch (CbUserVisibleException $e) { kontakt_check(str_contains($e->getMessage(), $message)); return; }
    throw new RuntimeException('Duplicitní kontakt nebyl odmítnut.');
}
foreach (['608 891 898', '+420 608-891-898', '00420 (608) 891898', '420608891898'] as $phone) kontakt_check(hr_kontakt_telefon_klic($phone) === '+420608891898');
kontakt_check(hr_kontakt_telefon_klic('+966 555 123456') === hr_kontakt_telefon_klic('00966 555123456'));
kontakt_check(hr_kontakt_telefon_klic('+421 608891898') !== hr_kontakt_telefon_klic('608891898'));
kontakt_check(hr_kontakt_telefon_klic('') === '');
$db = new mysqli;
$db->emails = [['id_person'=>9, 'email'=>'  TEST@example.cz ', 'platny'=>1]];
kontakt_odmitne(fn() => hr_kontakty_overit($db, 0, 'test@EXAMPLE.cz', []), 'ID 9');
// Stejná osoba smí zachovat vlastní kontakt, historický kontakt jiné osoby neblokuje.
hr_kontakty_overit($db, 9, 'test@example.cz', []);
$db->emails[0]['platny'] = 0;
hr_kontakty_overit($db, 0, 'test@example.cz', []);
kontakt_check(true);
$db->phones = [['id_person'=>12, 'telefon'=>'+420 608891898', 'platny'=>1]];
kontakt_odmitne(fn() => hr_kontakty_overit($db, 0, '', ['00420608891898']), 'ID 12');
hr_kontakty_overit($db, 12, '', ['608891898']);
hr_kontakty_overit($db, 0, '', ['', '+421608891898']);
kontakt_check(true);
kontakt_odmitne(fn() => hr_kontakty_overit($db, 0, '', ['608891898', '+420608891898']), 'vícekrát');
$db->phones = [['id_person'=>13, 'telefon'=>'+966 555123456', 'platny'=>1, 'hlavni'=>0]];
kontakt_odmitne(fn() => hr_kontakty_overit($db, 0, '', ['00966555123456']), 'ID 13');
$db->phones[0]['platny'] = 0;
hr_kontakty_overit($db, 0, '', ['+966555123456']);
kontakt_check(true);

/** Načte tělo skutečné funkce bez startu aplikace, připojení či vedlejších include souborů. */
function kontakt_load_function(string $path, string $name): void {
    $tokens = token_get_all(file_get_contents($path)); $capture = false; $body = ''; $depth = 0; $opened = false;
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_FUNCTION) {
            $next = $i + 1; while (is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) $next++;
            $capture = is_array($tokens[$next]) && $tokens[$next][1] === $name;
        }
        if (!$capture) continue;
        $body .= is_array($token) ? $token[1] : $token;
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
        if ($token === '}' && --$depth === 0 && $opened) { eval($body); return; }
    }
    throw new RuntimeException('Funkce nenalezena: ' . $name);
}
// Nahradíme pouze infrastrukturu a předchozí validace; vlastní ukládací funkce i kontrola jsou skutečné.
function hr_casove_schema_vyzaduj($db): void {}
function cb_hr_main_vyzaduj($db): void {}
function cb_firemni_pristup_uzivatel($db, $id): array { return ['id_firma'=>1]; }
function hr_employee_parse_birth_date($s): string { return ''; }
function hr_employee_validate_birth_number($s): string { return ''; }
function hr_employee_gender_id($db, $v): int { return 0; }
function hr_mista_id($a): array { return $a; }
function hr_employee_validate_title($db, $v, $p): void {}
function hr_zamestnanci_vyzaduj_osobu($db, $u, $p): void {}
function hr_employee_license_date($v, $b): string { return ''; }
function hr_audit_transaction_begin($db): void {}
function hr_audit_transaction_rollback($db): void { $db->rolledBack = true; }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $encoding): int { return strlen($s); } }
require __DIR__ . '/../../hr/hr_lib/telefon.php';
kontakt_load_function(__DIR__ . '/../../hr/hr_db/zamestnanec_ulozeni.php', 'hr_insert_employee');
kontakt_load_function(__DIR__ . '/../../hr/hr_db/hr_zamestnanec_uprava.php', 'hr_update_employee_basic_data');
$data = ['jmeno'=>'Test', 'prijmeni'=>'Osoba', 'email'=>'novy@example.cz', 'datum_nastupu'=>'2026-11-17', 'id_pracovni_vztah_typ'=>1, 'id_pob'=>[1], 'id_main'=>[1], 'id_slot'=>'1', 'telefon'=>'608891898'];
foreach (['zalozeni', 'uprava'] as $mode) {
    foreach (['email', 'telefon'] as $field) {
        $db = new mysqli;
        if ($field === 'email') $db->emails = [['id_person'=>99, 'email'=>'NOVY@example.cz', 'platny'=>1]];
        else $db->phones = [['id_person'=>99, 'telefon'=>'+420608891898', 'platny'=>1]];
        kontakt_odmitne(fn() => $mode === 'zalozeni' ? hr_insert_employee($db, $data, [], 1) : hr_update_employee_basic_data($db, 10, $data, 1), 'ID 99');
        kontakt_check($db->rolledBack);
    }
}
// Vedlejší zahraniční telefon zakládané osoby musí projít stejnou kontrolou.
$db = new mysqli;
$db->phones = [['id_person'=>98, 'telefon'=>'+966555123456', 'platny'=>1]];
kontakt_odmitne(fn() => hr_insert_employee($db, $data + ['telefon_zahranicni'=>'00966555123456'], [], 1), 'ID 98');
kontakt_check($db->rolledBack);
echo 'OK: ' . $count . ' kontrol HR kontaktů a obou ukládacích cest bez DB zápisů.' . PHP_EOL;
