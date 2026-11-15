<?php
/* Co-Link: pouze zakladatel meni cleny skupiny; zamek a puvodni vyber chrani soubezne upravy. */
declare(strict_types=1);
require_once __DIR__ . '/co_konverzace.php';
require_once __DIR__ . '/co_lide.php';
require_once __DIR__ . '/co_transakce.php';
require_once __DIR__ . '/co_audit_kontext.php';
require_once __DIR__ . '/../co_db/co_skupina_cleny_nacist.php';
require_once __DIR__ . '/../co_db/co_skupina_clena_odebrat.php';
require_once __DIR__ . '/../co_db/co_soukromeho_clena_vlozit.php';

/** Zakladatel zustava clenem a nove osoby musi byt v aktivnim adresari Co-Linku. */
function co_skupina_clenove_ulozit(int $user, array $data): void
{
    co_transakce(static function() use ($user, $data): void {
        $id = (int)($data['konverzace'] ?? 0);
        $group = co_konverzace($user, $id, true);
        if ($group['typ'] !== 'skupina' || (int)$group['autor'] !== $user) co_chyba('Členy skupiny může měnit pouze její zakladatel.', 403);
        if (!is_array($data['lide'] ?? null) || !is_array($data['puvodni'] ?? null)) co_chyba('Chybí seznam členů.');
        $members = array_values(array_unique(array_map('intval', $data['lide'])));
        $expected = array_values(array_unique(array_map('intval', $data['puvodni'])));
        $before = array_map('intval', array_column(co_skupina_cleny_nacist($id), 'id'));
        sort($members); sort($expected); sort($before);
        if ($expected !== $before) co_chyba('Členství se mezitím změnilo. Otevřete seznam členů znovu.', 409);
        if (!in_array($user, $members, true)) co_chyba('Zakladatel musí zůstat členem skupiny.');
        if (count($members) < 2 || count($members) > 100) co_chyba('Skupina musí mít 2 až 100 členů.');
        $added = array_diff($members, $before);
        if (array_diff($added, array_column(co_lide(), 'id'))) co_chyba('Přidat lze pouze aktivního uživatele Co-Linku.');
        if ($members === $before) return;
        // Menime jen rozdily, aby existujici clenstvi a vazby zustaly zachovane.
        foreach (array_diff($before, $members) as $member) co_skupina_clena_odebrat($id, $member);
        foreach ($added as $member) co_soukromeho_clena_vlozit($id, $member);
        co_audit($user, 'skupina_clenove_zmeneni', $id, co_audit_kontext($user, $group) + ['pole'=>'Členové skupiny (ID)', 'puvodni'=>implode(', ', $before), 'nova'=>implode(', ', $members)]);
    });
}
