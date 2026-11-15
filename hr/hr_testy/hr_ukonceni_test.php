<?php
declare(strict_types=1);
/* Regresní testy konce společných přiřazení při ukončení pracovních vztahů.
 * Používají pouze pole v paměti; nepřipojují databázi a nemění žádná provozní data.
 * Spuštění: php hr/hr_testy/hr_ukonceni_test.php
 */
require_once __DIR__ . '/../../common/lib/hr_casova_platnost.php';
require_once __DIR__ . '/../hr_lib/hr_pracovni_vztah_pravidla.php';

/** Porovná rozhodnutí nad smlouvami, nikoli jen jednotlivé mezivýsledky algoritmu. */
function hr_ukonceni_over(array $vztahy, ?string $ocekavanyKonec, string $popis): void
{
    $konec = hr_pracovni_konec_prirazeni($vztahy);
    if ($konec !== $ocekavanyKonec) {
        throw new RuntimeException($popis . ': očekáváno ' . var_export($ocekavanyKonec, true) . ', vráceno ' . var_export($konec, true));
    }
    echo 'OK: ' . $popis . PHP_EOL;
}

// Hendrych: ukončené HPP i DPČ nesmějí odstranit MAIN pro stále otevřenou DPP.
$hpp = ['datum_nastupu'=>'2026-02-27', 'datum_ukonceni'=>'2026-07-09', 'platny'=>1];
$dpc = ['datum_nastupu'=>'2025-11-12', 'datum_ukonceni'=>'2026-07-09', 'platny'=>1];
$dpp = ['datum_nastupu'=>'2025-11-12', 'datum_ukonceni'=>null, 'platny'=>1];
hr_ukonceni_over([$hpp, $dpc, $dpp], null, 'Otevřená DPP zachová společné místo a MAIN');
hr_ukonceni_over([$hpp], '2026-07-09', 'Poslední smlouva uzavře přiřazení ke svému konci');
hr_ukonceni_over([$hpp, $dpc], '2026-07-09', 'Stejný konec více smluv uzavře přiřazení jen jednou');
$pozdejsi = ['datum_nastupu'=>'2026-01-01', 'datum_ukonceni'=>'2027-02-28', 'platny'=>1];
hr_ukonceni_over([$hpp, $pozdejsi], '2027-02-28', 'Souběžná smlouva s pozdějším koncem neztratí přiřazení');
hr_ukonceni_over([$pozdejsi, $hpp], '2027-02-28', 'Pořadí smluv neovlivní společný konec');
$budouci = ['datum_nastupu'=>'2028-01-01', 'datum_ukonceni'=>null, 'platny'=>1];
hr_ukonceni_over([$hpp, $budouci], null, 'Budoucí otevřená smlouva zachová plán přiřazení');
$budouci['datum_ukonceni'] = '2028-12-31';
hr_ukonceni_over([$hpp, $budouci], '2028-12-31', 'Budoucí uzavřená smlouva posune konec společných přiřazení');
$neplatna = $dpp;
$neplatna['platny'] = 0;
hr_ukonceni_over([$hpp, $neplatna], '2026-07-09', 'Neplatná otevřená smlouva nebrání uzavření');
$zrusena = $dpp;
$zrusena['zruseno'] = '2026-11-12 13:00:00';
hr_ukonceni_over([$hpp, $zrusena], '2026-07-09', 'Zrušená otevřená smlouva nebrání uzavření');
hr_ukonceni_over([], null, 'Bez platných smluv se nevymýšlí datum pro hromadné změny');
echo 'Všechny testy proběhly bez přístupu k databázi.' . PHP_EOL;
