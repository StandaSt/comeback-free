<?php
declare(strict_types=1);
/* Účel: Bez DB ověří rozdíly směn IS/Google a čtvrthodinové časy sdílené plánovačem a šablonami. */
require_once __DIR__ . '/../lib/chyby.php';
require_once __DIR__ . '/../../provoz/lib/prehled_hodin_porovnani.php';
require_once __DIR__ . '/../../smeny/sm_lib/sm_sablony_kontext.php';
require_once __DIR__ . '/../../smeny/sm_lib/sm_planovani_obsazeni.php';

// Kontroly míří na ztracené čtvrthodiny, chybějící směny a rozdíly skryté měsíčním součtem.
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$row = ['datum_reportu' => '2026-10-01', 'id_pob' => 1, 'pobocka' => 'Pobočka', 'id_user' => 42,
    'jmeno' => 'Test', 'prijmeni' => 'Osoba', 'slot' => 1, 'smena_od' => '16:00:00', 'smena_do' => '23:30:00',
    'pauza' => 0.5, 'odpracovano' => 7.0];
$filters = ['cele_jmeno' => '', 'slot' => ''];
$model = ps_hodiny_porovnani_model([$row], [$row], $filters);
$check($model['people'] === [], 'Shodné směny se nemají hlásit.');
$google = array_replace($row, ['smena_do' => '23:45:00', 'odpracovano' => 7.25]);
$model = ps_hodiny_porovnani_model([$row], [$google], $filters);
$check($model['different_items'] === 1 && $model['people'][0]['differences'][0]['difference'] === -0.25, 'Rozdíl 23:30/23:45.');
$check($model['people'][0]['detail_is_hours'] === 7.0 && $model['people'][0]['detail_google_hours'] === 7.25
    && $model['people'][0]['detail_difference'] === -0.25, 'Součet detailu musí odpovídat hodinám a rozdílu zobrazeného dne.');
$sameDay = array_replace($row, ['datum_reportu' => '2026-10-03']);
$withSame = ps_hodiny_porovnani_model([$row, $sameDay], [$google, $sameDay], $filters);
$check($withSame['people'][0]['detail_is_hours'] === 7.0 && $withSame['people'][0]['is'] === 14.0,
    'Součet detailu nesmí zahrnout shodné skryté dny z měsíčního součtu.');
$day2 = array_replace($row, ['datum_reportu' => '2026-10-02']);
$day2Google = array_replace($day2, ['smena_do' => '23:15:00', 'odpracovano' => 6.75]);
$model = ps_hodiny_porovnani_model([$row, $day2], [$google, $day2Google], $filters);
$check($model['is'] === $model['google'] && $model['different_items'] === 2, 'Opačné denní rozdíly musí zůstat viditelné.');
$zero = array_replace($row, ['odpracovano' => 0]);
$model = ps_hodiny_porovnani_model([$zero], [], $filters);
$check($model['people'][0]['differences'][0]['reason'] === 'Pouze IS', 'Nulové hodiny nejsou chybějící směna.');
$model = ps_hodiny_porovnani_model([], [$google], $filters);
$check($model['people'][0]['differences'][0]['reason'] === 'Pouze Google', 'Směna jen na Google nesmí zmizet.');
$model = ps_hodiny_porovnani_model([$row], [array_replace($row, ['id_user' => null])], $filters);
$check(count($model['people']) === 2 && $model['different_items'] === 2, 'Shodné jméno neopravňuje spárování osoby bez ID.');
$model = ps_hodiny_porovnani_model([$row], [array_replace($row, ['pauza' => 0.25])], $filters);
$check($model['different_items'] === 1, 'Rozdílná přestávka musí zůstat viditelná.');
$model = ps_hodiny_porovnani_model([$row, $day2], [$day2, $row], $filters);
$check($model['people'] === [], 'Pořadí načtení nesmí tvořit falešné rozdíly.');
$model = ps_hodiny_porovnani_model([$row], [$google], ['cele_jmeno' => 'jiné', 'slot' => '']);
$check($model['people'] === [] && $model['is'] === 0.0, 'Filtr osoby musí platit pro oba zdroje.');
$model = ps_hodiny_porovnani_model([$row], [$google], ['cele_jmeno' => '', 'slot' => '2']);
$check($model['people'] === [], 'Filtr pozice musí platit pro oba zdroje.');
$model = ps_hodiny_porovnani_model([$row], [array_replace($row, ['id_pob' => 2])], $filters);
$check($model['different_items'] === 2, 'Pobočky se nesmějí navzájem vyrušit.');

foreach (['10:15', '10:45', '23:45', '00:15', '03:45'] as $time) {
    $check(cb_smeny_sablony_cas_overit($time, false) > 0, 'Čtvrthodina musí projít serverovou validací: ' . $time);
}
$check(cb_smeny_sablony_cas_overit('04:00', true) === 1680, 'Konec provozního dne.');
try {
    cb_smeny_sablony_cas_overit('23:40', true);
    $check(false, 'Běžné minuty mimo čtvrthodiny nemají projít.');
} catch (CbUserVisibleException) { $check(true, 'Odmítnutí času mimo krok.'); }
$check(cb_smeny_sablony_cas_overit('23:40', true, '23:40') === 1420, 'Přesná zavírací doba zůstává povolená.');
$times = cb_smeny_sablony_casy('23:45', false);
$check(in_array('23:15', $times, true) && in_array('23:30', $times, true) && !in_array('23:45', $times, true), 'Začátky před zavřením po 15 minutách.');
$check(in_array('23:45', cb_smeny_sablony_casy('23:45', true), true), 'Konec 23:45 musí být v nabídce.');
$branch = ['kod' => 'Test', 'sloty_nazvy' => [1 => 'Pizzař'], 'end_ct' => '01:00'];
$week = ['days' => [['date' => '2026-10-01'], ['date' => '2026-10-02'], ['date' => '2026-10-03'], ['date' => '2026-10-04']]];
$branch['end_po'] = '01:00';
$interval = cb_smeny_planovani_interval($branch, $week,
    ['datum' => '2026-10-01', 'id_slot' => 1, 'cas_od' => '10:15', 'cas_do' => '23:45']);
$check($interval['zacatek'] === '2026-10-01 10:15:00' && $interval['konec'] === '2026-10-01 23:45:00', 'Skutečný interval přiřazení směny zachová čtvrthodiny.');
$interval = cb_smeny_planovani_interval($branch, $week,
    ['datum' => '2026-10-01', 'id_slot' => 1, 'cas_od' => '18:15', 'cas_do' => '00:45']);
$check($interval['konec'] === '2026-10-02 00:45:00', 'Skutečné přiřazení směny po půlnoci zachová čtvrthodinu i datum.');
echo 'OK: ' . $checks . " kontrol, bez DB a síťových zápisů.\n";
