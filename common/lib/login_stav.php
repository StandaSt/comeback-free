<?php
declare(strict_types=1);
// Vyhodnocuje platnost a stav přihlášení včetně aktivity do 10 minut; seskupuje profily a řadí Aktivní a Online nahoru bez dotazů a zápisů.

/** Přihlášení platí šest hodin od poslední skutečné akce, bez pevného ranního konce. */
function cb_login_platnost_do(int $start): DateTimeImmutable
{
    return (new DateTimeImmutable('@' . ($start + 6 * 60 * 60)))->setTimezone(new DateTimeZone('Europe/Prague'));
}

/** Vyhodnocuje poslední login profilu; skutečná akce do 10 minut má přednost před kontaktem zařízení. */
function cb_login_stav(array $row, DateTimeImmutable $now, int $contactTimeout = 300): array
{
    $tz = new DateTimeZone('Europe/Prague');
    // Aktivita patří poslednímu loginu; starší sloučené přihlášení mu nesmí prodloužit platnost.
    $activity = max($row['latest_login'], (string)($row['session_activity'] ?? $row['last_action'] ?? ''));
    $until = cb_login_platnost_do((new DateTimeImmutable($activity, $tz))->getTimestamp());
    $reason = (string)($row['duvod_ukonceni'] ?? $row['duvod_zruseni'] ?? '');
    $ended = !empty($row['ukonceno']) || !empty($row['zruseno']);
    $state = ['text'=>'system', 'tooltip'=>'Přihlášení již není aktuální.', 'online'=>false];
    if ($ended && $reason === 'logout_manual') {
        return ['text'=>'Odhlásil se', 'tooltip'=>'Uživatel použil tlačítko Odhlásit.', 'online'=>false];
    }
    if ($ended && in_array($reason, ['zmena_hesla', 'reset_hesla'], true)) {
        return ['text'=>'Změna hesla', 'tooltip'=>$reason === 'reset_hesla'
            ? 'Přihlášení bylo ukončeno při obnově hesla.' : 'Přihlášení bylo ukončeno změnou hesla.', 'online'=>false];
    }
    if (($ended && in_array($reason, ['timeout', 'logout_auto'], true)) || (!$ended && $now >= $until)) {
        return ['text'=>'Time out', 'tooltip'=>'Přihlášení skončilo po 6 hodinách bez uživatelské akce.', 'online'=>false];
    }
    if ($ended || (int)$row['duvod'] !== 2 || empty($row['device_login'])) {
        if ($reason === 'nahrazeno_prihlasenim') $state['tooltip'] = 'V tomto profilu prohlížeče proběhlo nové přihlášení.';
        return $state;
    }
    // Aktivní je platný login s nedávnou skutečnou akcí, i když už zařízení přestalo komunikovat.
    if (new DateTimeImmutable($activity, $tz) >= $now->modify('-10 minutes')) {
        return ['text'=>'Aktivní', 'tooltip'=>'Poslední skutečná akce proběhla před nejvýše 10 minutami.', 'online'=>true];
    }
    $lastSeen = !empty($row['last_seen']) ? new DateTimeImmutable($row['last_seen'], $tz) : null;
    $online = $lastSeen !== null && $lastSeen >= $now->modify('-' . $contactTimeout . ' seconds');
    return $online
        ? ['text'=>'Online', 'tooltip'=>'Zařízení komunikuje se serverem, ale poslední skutečná akce je starší než 10 minut.', 'online'=>true]
        : ['text'=>'Offline', 'tooltip'=>'Zařízení déle než ' . $contactTimeout . ' sekund nekomunikuje. Přihlášení zatím platí.', 'online'=>false];
}

/** Opakovaný login zachová první přihlášení dne; poslední akce zahrnuje i nové přihlášení. */
function cb_login_prehled_seskupit(array $logins): array
{
    $groups = [];
    foreach ($logins as $row) {
        $key = $row['id_user'] . ':' . $row['profile_key'];
        $action = max($row['latest_login'], (string)($row['last_action'] ?? ''));
        if (!isset($groups[$key])) {
            $row['login_time'] = $row['latest_login'];
            $row['last_action'] = $action;
            $groups[$key] = $row;
            continue;
        }
        $previous = $groups[$key];
        $first = min($previous['login_time'], $row['latest_login']);
        $action = max($previous['last_action'], $action);
        if ((int)$row['latest_id'] > (int)$previous['latest_id']) $groups[$key] = $row;
        $groups[$key]['id_login'] = min((int)$previous['id_login'], (int)$row['id_login']);
        $groups[$key]['login_time'] = $first;
        $groups[$key]['last_action'] = $action;
    }
    return array_values($groups);
}

/** Stav vyhodnotíme jednou; Aktivní a Online mají přednost, uvnitř skupin rozhoduje poslední akce od nejnovější. */
function cb_login_prehled_seradit(array $rows, DateTimeImmutable $now, int $contactTimeout = 300): array
{
    foreach ($rows as &$row) $row['login_state'] = cb_login_stav($row, $now, $contactTimeout);
    unset($row);
    usort($rows, static fn(array $a, array $b): int => ((int)$b['login_state']['online'] <=> (int)$a['login_state']['online'])
        ?: strcmp($b['last_action'], $a['last_action'])
        ?: strcmp($a['cele_jmeno'], $b['cele_jmeno']) ?: ((int)$b['id_login'] <=> (int)$a['id_login']));
    return $rows;
}
