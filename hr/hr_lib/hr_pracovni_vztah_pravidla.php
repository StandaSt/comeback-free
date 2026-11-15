<?php
declare(strict_types=1);
/* Pravidla soubehu pracovnich vztahu bez DB: dohody jsou samostatne, HPP se nesmi prekryvat.
 * Otisk zahrnuje i intervaly, aby se souhlas nevztahl na mezitim zmenene vztahy.
 * Společná pracoviště mohou skončit až s posledním platným vztahem včetně budoucích smluv.
 */

/** Najde HPP zasahujici do noveho intervalu; skoncenych vztahu ani dohod se nedotkne. */
function hr_pracovni_hpp_prekryvy(array $vztahy, string $od, ?string $do = null, int $vynechat = 0): array
{
    cb_hr_den($od);
    if ($do !== null) cb_hr_den($do);
    $rows=array_values(array_filter($vztahy,static fn(array $v): bool => (int)$v['id_pracovni_vztah_typ']===1
        && (int)$v['id_pracovni_vztah']!==$vynechat && (int)($v['platny']??1)===1 && empty($v['zruseno'])
        && (empty($v['datum_ukonceni']) || $v['datum_ukonceni']>=$od)
        && ($do===null || $v['datum_nastupu']<=$do)));
    usort($rows,static fn(array $a,array $b): int => (int)$a['id_pracovni_vztah']<=>(int)$b['id_pracovni_vztah']);
    return $rows;
}

/** Souhlas personalisty musi odpovidat presne tem intervalum, ktere byly zobrazeny. */
function hr_pracovni_hpp_otisk(array $vztahy): string
{
    return implode('|',array_map(static fn(array $v): string => $v['id_pracovni_vztah'].':'.$v['datum_nastupu'].':'.($v['datum_ukonceni']??''),$vztahy));
}

/** Otevřený vztah zachová společná přiřazení; jinak rozhoduje nejpozdější konec všech smluv. */
function hr_pracovni_konec_prirazeni(array $vztahy): ?string
{
    $konec = null;
    foreach ($vztahy as $vztah) {
        if ((int)($vztah['platny'] ?? 1) !== 1 || !empty($vztah['zruseno'])) continue;
        if (empty($vztah['datum_ukonceni'])) return null;
        $datum = cb_hr_den((string)$vztah['datum_ukonceni']);
        if ($konec === null || $datum > $konec) $konec = $datum;
    }
    return $konec;
}
