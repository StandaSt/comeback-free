<?php
declare(strict_types=1);
// Bez zapisu do DB overuje casovou oblast pobocky a vstupy otevreni v nastaveni Provozu.
class CbUserVisibleException extends RuntimeException {}
require_once __DIR__ . '/../lib/hr_pobocka_oblast.php';
require_once __DIR__ . '/../../provoz/lib/nastaveni_pobocky.php';

$checks = 0;
// Selhani ma ukoncit CLI nenulovym kodem i pri vypnutych PHP assertions.
function over(bool $ok, string $popis): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($popis);
    $checks++;
}
// Scenare chyb overuji skutecne odmitnuti, ne pouze podobu navratu.
function odmitne(callable $fn, string $popis): void
{
    try { $fn(); } catch (DomainException|InvalidArgumentException|CbUserVisibleException $e) { over(true, $popis); return; }
    over(false, $popis);
}
$row = ['id_pobocka_oblast_prace'=>7, 'id_oblast_prace'=>1, 'platnost_od'=>'2026-01-01', 'platnost_do'=>null, 'platny'=>1, 'zruseno'=>null];
$day = '2026-12-03';
over(cb_hr_pobocka_oblast_plan([], 1, $day)['zmena'], 'Chybejici oblast lze doplnit.');
over(!cb_hr_pobocka_oblast_plan([$row], 1, $day)['zmena'], 'Stejna oblast nevytvari duplicitu.');
$plan = cb_hr_pobocka_oblast_plan([$row], 2, $day);
over($plan['zmena'] && $plan['pred']==='2026-12-02' && !$plan['storno'], 'Presun uzavre historii pred zmenou.');
$sameDay = array_replace($row, ['platnost_od'=>$day]);
over(cb_hr_pobocka_oblast_plan([$sameDay], 2, $day)['storno'], 'Oprava stejneho dne nevytvari obraceny interval.');
$future = array_replace($row, ['id_pobocka_oblast_prace'=>8, 'id_oblast_prace'=>2, 'platnost_od'=>'2027-01-01']);
$limited = array_replace($row, ['platnost_do'=>'2026-12-31']);
over(!cb_hr_pobocka_oblast_plan([$limited, $future], 1, $day)['zmena'], 'Ulozeni nezmenene oblasti zachova budouci plan.');
odmitne(fn()=>cb_hr_pobocka_oblast_plan([$limited, $future], 2, $day), 'Novy presun nesmi prepsat budouci plan.');
odmitne(fn()=>cb_hr_pobocka_oblast_plan([$row, $sameDay], 2, $day), 'Prekryv nelze potichu opravit.');
over(cb_hr_pobocka_oblast_plan([array_replace($row, ['platny'=>0])], 1, $day)['zmena'], 'Zrusena verze nevytvari dnesni clenstvi.');
$input = ['kod'=>'Vršovice', 'nazev'=>'Vršovice', 'ulice'=>'Moskevská 1482/67', 'mesto'=>'Praha', 'oblast'=>'Praha', 'psc'=>'101 00', 'id_oblast_prace'=>'1', 'prvni_obj'=>'2026-12-01'];
foreach (cb_pobocka_provoz_weekdays() as $dayRow) $input[$dayRow['key']] = '01:00';
$valid = cb_provoz_nastaveni_validace($input);
over($valid['prvni_obj']==='2026-12-01' && $valid['id_oblast_prace']===1, 'Datum a oblast projdou do ulozeni.');
over(cb_provoz_nastaveni_validace(array_replace($input, ['prvni_obj'=>'']))['prvni_obj']===null, 'Prazdne otevreni je NULL.');
odmitne(fn()=>cb_provoz_nastaveni_validace(array_replace($input, ['prvni_obj'=>'2026-02-30'])), 'Neexistujici den se odmitne.');
odmitne(fn()=>cb_provoz_nastaveni_validace(array_replace($input, ['id_oblast_prace'=>'0'])), 'Prazdna pracovni oblast se odmitne.');
odmitne(fn()=>cb_provoz_nastaveni_validace(array_replace($input, ['id_oblast_prace'=>'1x'])), 'Oblast se nesmi potichu pretypovat.');
echo "OK: $checks kontrol, bez pristupu do DB.\n";
