<?php
declare(strict_types=1);

/*
 * Ucel souboru: Obsahuje jediny seznam prav, ktera jsou skutecne zapojena v aplikaci.
 * E-mail pouziva prava 800, 801 a 802 pro vstup, spolecnou postu a spravu pripojeni.
 * Administrace tento seznam pouze cte; stav se nikde rucne neuklada.
 * Soubezna prihlaseni jsou povolena vsem a nemaji vlastni pravo.
 * Právo 704 zpřístupňuje statistiku využití Co-Linku.
 * Pri zapojeni dalsiho prava do kontrol pristupu se jeho ID doplni take sem.
 * Co-Tým používá řadu 500; rezervy 502/505/506/508/509 se jako zapojené neoznačují.
 * Kalendář řídí vstup 500 a schopnost levelu nastavená ve Správě úkolů.
 * Veřejné info v Provozu používá právo 221; původní právo 110 se nepoužívá.
 * Právo 320 rozšiřuje osobní rozsah HR a 321 povoluje správu typů dokumentů.
 * Co-Tym znovu pouziva 501/503/504; nova prava 510/513/515 doplnuji projekty a pozvanky.
 */

if (!function_exists('cb_prava_funkcni_ids')) {
    /** Administrace rozlisuje zapojena prava vcetne schopnosti Co-Tymu bez zmen ostatnich bloku. */
    function cb_prava_funkcni_ids(): array
    {
        return [
            100, 101, 102, 103, 105, 106, 107, 109,
            200, 201, 202, 203, 204, 208, 209, 210, 211, 212, 213, 214, 215, 216, 217, 220, 221,
            300, 301, 305, 306, 307, 311, 312, 313, 314, 316, 318, 319, 320, 321,
            400, 403, 404, 405, 407, 409,
            500, 501, 503, 504, 507, 510, 513, 515,
            600, 601, 602, 604, 605,
            700, 701, 702, 703, 704,
            800, 801, 802,
        ];
    }
}

if (!function_exists('cb_pravo_je_funkcni')) {
    function cb_pravo_je_funkcni(int $idPravo): bool
    {
        return in_array($idPravo, cb_prava_funkcni_ids(), true);
    }
}
