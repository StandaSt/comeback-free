<?php
declare(strict_types=1);
/* Normalizuje dobrovolnou diagnostiku prohlížeče a mapuje ji na samostatné sloupce user_spy; nikdy nerozhoduje o autorizaci ani ověřování telefonu. */

/** Pevný seznam sloupců a vazebních typů sdílí zapisovač i čtecí Administrace; klient nesmí vybírat SQL identifikátory. */
function cb_zarizeni_diagnostika_pole(): array
{
    return [
        'typ'=>['zarizeni_typ','s'], 'volba'=>['zobrazeni_volba','s'], 'zdroj'=>['rozpoznani_zdroj','s'],
        'profil'=>['prohlizec_profil','s'], 'platforma'=>['system_platforma','s'], 'platforma_verze'=>['system_verze','s'],
        'model'=>['zarizeni_model','s'], 'architektura'=>['system_architektura','s'], 'bitnost'=>['system_bitnost','s'],
        'prohlizece'=>['prohlizec_verze','s'], 'vendor'=>['prohlizec_vyrobce','s'], 'form_factors'=>['zarizeni_typy_prohlizece','s'],
        'viewport_w'=>['okno_sirka','i'], 'viewport_h'=>['okno_vyska','i'],
        'avail_w'=>['displej_dostupna_sirka','i'], 'avail_h'=>['displej_dostupna_vyska','i'],
        'visual_w'=>['viditelna_sirka','i'], 'visual_h'=>['viditelna_vyska','i'],
        'color_depth'=>['barevna_hloubka','i'], 'pixel_depth'=>['pixel_hloubka','i'],
        'dpr'=>['displej_meritko','d'], 'orientace'=>['displej_orientace','s'], 'uhel'=>['displej_otoceni','i'],
        'visual_scale'=>['okno_priblizeni','d'], 'touch_points'=>['dotyk_body','i'],
        'coarse'=>['ukazatel_hruby','i'], 'hover'=>['ukazatel_najeti','i'],
        'any_coarse'=>['ukazatel_hruby_dostupny','i'], 'any_hover'=>['ukazatel_najeti_dostupne','i'],
        'ua_mobile'=>['prohlizec_hlasi_mobil','i'], 'standalone'=>['aplikace_samostatne','i'],
        'jadra'=>['procesor_logicka_jadra','i'], 'pamet_gb'=>['pamet_gb','d'],
        'jazyky'=>['prohlizec_jazyky','s'], 'casove_pasmo'=>['casove_pasmo','s'], 'cookies'=>['cookies_povoleny','i'],
    ];
}

/** Výsledek databázového dotazu převádí zpět na diagnostická pole bez interpretace JSON. */
function cb_zarizeni_diagnostika_z_radku(array $row): array
{
    $data = [];
    foreach (cb_zarizeni_diagnostika_pole() as $key=>$column) {
        if (isset($row['diag_'.$key])) $data[$key] = $row['diag_'.$key];
    }
    return cb_zarizeni_diagnostika($data);
}

/** Přijímá jen známá pole a omezené hodnoty; žádná identita nebo oprávnění nepocházejí z klienta. */
function cb_zarizeni_diagnostika(mixed $raw): array
{
    if (!is_array($raw)) return [];
    $out = [];
    $flags = ['is_touch','coarse','hover','standalone','any_coarse','any_hover','cookies','ua_mobile'];
    foreach (array_merge(['screen_w','screen_h','viewport_w','viewport_h','touch_points','avail_w','avail_h','visual_w','visual_h','color_depth','pixel_depth','uhel','jadra'], $flags) as $key) {
        if (!isset($raw[$key])) continue;
        $max = in_array($key, $flags, true) ? 1 : ($key === 'touch_points' ? 100 : 32767);
        $min = in_array($key, ['screen_w','screen_h','viewport_w','viewport_h','avail_w','avail_h','visual_w','visual_h','jadra'], true) ? 1 : 0;
        $value = filter_var($raw[$key] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
        if ($value !== false) $out[$key] = $value;
    }
    foreach (['typ'=>['mobil','pc'], 'volba'=>['auto','mobil','pc'], 'zdroj'=>['uzivatel','prohlizec_a_ovladani','prohlizec']] as $key=>$values) {
        if (in_array($raw[$key] ?? null, $values, true)) $out[$key] = $raw[$key];
    }
    foreach (['dpr','visual_scale','pamet_gb'] as $key) {
        if (!isset($raw[$key])) continue;
        $value = filter_var($raw[$key], FILTER_VALIDATE_FLOAT);
        if ($value !== false && is_finite($value) && $value > 0 && $value <= 1024) $out[$key] = round($value, 4);
    }
    // Délky odpovídají jednotlivým SQL sloupcům; klientská diagnostika nesmí způsobit chybu přihlášení přetečením textu.
    foreach (['platforma'=>120,'model'=>120,'platforma_verze'=>80,'architektura'=>32,'bitnost'=>16,'prohlizece'=>500,'vendor'=>160,'form_factors'=>160,'orientace'=>32,'jazyky'=>500,'casove_pasmo'=>80] as $key=>$length) {
        if (is_string($raw[$key] ?? null)) $out[$key] = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $raw[$key]) ?? '', 0, $length);
    }
    if (is_string($raw['profil'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $raw['profil'])) $out['profil'] = $raw['profil'];
    return $out;
}

/** Administrace popisuje samostatné databázové sloupce srozumitelnými názvy. */
function cb_zarizeni_diagnostika_popis(array $data): array
{
    $labels = ['profil'=>'Diagnostické ID profilu prohlížeče','zdroj'=>'Způsob rozpoznání','platforma_verze'=>'Verze platformy',
        'architektura'=>'Architektura','bitnost'=>'Bitnost','prohlizece'=>'Prohlížeč a verze (Client Hints)',
        'vendor'=>'Dodavatel prohlížeče','form_factors'=>'Typy zařízení hlášené prohlížečem','avail_w'=>'Dostupná šířka displeje','avail_h'=>'Dostupná výška displeje',
        'color_depth'=>'Barevná hloubka','pixel_depth'=>'Hloubka pixelu','dpr'=>'Poměr fyzických a CSS pixelů',
        'orientace'=>'Orientace','uhel'=>'Úhel otočení','visual_w'=>'Viditelná šířka okna','visual_h'=>'Viditelná výška okna','visual_scale'=>'Přiblížení okna',
        'touch_points'=>'Počet dotykových bodů','jadra'=>'Dostupná logická jádra','pamet_gb'=>'Orientační paměť v GB',
        'jazyky'=>'Jazyky','casove_pasmo'=>'Časové pásmo'];
    $out = [];
    foreach ($labels as $key=>$label) $out[$label] = isset($data[$key]) && $data[$key] !== '' ? (string)$data[$key] : 'nezjištěno';
    foreach (['ua_mobile'=>'Prohlížeč sám hlásí mobil','any_coarse'=>'Dostupný hrubý ukazatel','any_hover'=>'Dostupné najetí ukazatelem','cookies'=>'Povolené cookies','standalone'=>'Spuštění z ikony aplikace'] as $key=>$label) {
        $out[$label] = !isset($data[$key]) ? 'nezjištěno' : ($data[$key] ? 'ano' : 'ne');
    }
    return $out;
}

/** Starší session nesmí vydávat rozměry minulého zařízení za právě probíhající přihlášení. */
function cb_zarizeni_diagnostika_ze_session(): array
{
    $saved = $_SESSION['cb_zarizeni_diagnostika'] ?? [];
    if (!is_array($saved) || (int)($saved['kdy'] ?? 0) < time()-1800) return [];
    // UA slouží pouze ke správnému přiřazení telemetrie, nikoli jako bezpečnostní důkaz.
    if (($saved['ua'] ?? '') !== ($_SERVER['HTTP_USER_AGENT'] ?? '')) return [];
    return cb_zarizeni_diagnostika($saved['data'] ?? null);
}

/** Vrací pouze skutečně dostupné známé sloupce; chybějící nebo částečné SQL nesmí ovlivnit přihlášení. */
function cb_zarizeni_diagnostika_schema(mysqli $db): array
{
    static $cache = [];
    $id = spl_object_id($db);
    if (array_key_exists($id, $cache)) return $cache[$id];
    try {
        $result = $db->query('SHOW COLUMNS FROM user_spy');
        $available = [];
        if ($result) while ($row = $result->fetch_assoc()) $available[(string)$row['Field']] = true;
        if ($result) $result->free();
        return $cache[$id] = array_filter(cb_zarizeni_diagnostika_pole(), static fn(array $column): bool => isset($available[$column[0]]));
    } catch (Throwable $e) { return $cache[$id] = []; }
}
