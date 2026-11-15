<?php
declare(strict_types=1);
/* Co-Tým: skutečné přihlašovací šablony a návrat z IS bez hesel, databáze, SMTP a push. */
if (PHP_SAPI !== 'cli') exit;
$_SERVER['SCRIPT_NAME'] = '/comeback/index.php';
require_once __DIR__ . '/../../common/lib/app.php';
$_SESSION = [];
$checks = 0;
/** Kontroly ověřují výsledek směrování a uživatelského formuláře, nikoli kopii implementace. */
function vstup_over(bool $value, string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}
$_SESSION['cb_login_target_app'] = ['app'=>'co_tym', 'do'=>time()+1800];
vstup_over(cb_login_target_url() === cb_root_url('ukoly/index.php'), 'Přihlášení IS se musí vrátit do samostatného Co-Týmu.');
$_SESSION['cb_login_target_app']['do'] = time()-1;
vstup_over(cb_login_target_url() === cb_root_url(''), 'Expirovaný návrat nesmí ovlivnit běžné přihlášení.');
vstup_over(!isset($_SESSION['cb_login_target_app']), 'Expirovaný návrat musí být odstraněn.');
$_SESSION['cb_login_target_app'] = ['app'=>'https://cizi.example', 'do'=>time()+1800];
vstup_over(cb_login_target_url() === cb_root_url(''), 'Cizí cíl nesmí projít.');

/** Šablona bez pozvánky nevyžaduje žádný SQL dotaz; mysqli záměrně vůbec nevytváříme. */
function vstup_html(string $choice): string {
    $_SESSION['uk_vstup'] = $choice;
    $db = null;
    ob_start();
    try { require __DIR__.'/../uk_pages/uk_tym_prihlaseni.php'; return (string)ob_get_clean(); }
    catch (Throwable $error) { ob_end_clean(); throw $error; }
}
$choice = vstup_html('vyber');
vstup_over(str_contains($choice, 'Přihlásit účtem IS'), 'Výběr musí nabídnout účet IS.');
vstup_over(str_contains($choice, 'uk_vstup_is.php'), 'Účet IS musí použít vstup s návratem do aplikace.');
vstup_over(!str_contains($choice, 'type="password"'), 'Výběr účtu nesmí zaměnit heslo IS za heslo externisty.');
$external = vstup_html('externi');
vstup_over(str_contains($external, 'type="password"'), 'Externista musí mít vlastní přihlašovací formulář.');
vstup_over(str_contains($external, 'Přihlášení externisty'), 'Externí formulář musí být výslovně označený.');
vstup_over(str_contains($external, 'Zvolit jiný účet'), 'Z externího formuláře musí jít zpět.');
echo 'OK: '.$checks." kontrol vstupu, bez přihlášení a DB.\n";
