<?php
/* Co-Link: ověří přístup k příloze; vlastní rozpracovaný obrázek povolí pouze v režimu náhledu. */
declare(strict_types=1);
require_once __DIR__ . '/../co_db/co_prilohu_nacist.php';
require_once __DIR__ . '/co_obrazky.php';

/** Vrati metadata a cestu az po vsech kontrolach; obsah ani hlavičky zde neposilame. */
function co_priloha_pripravit(int $user, int $id, bool $inline = false): array
{
    $file = co_prilohu_nacist($id);
    // Smazaná zpráva je vždy nedostupná; koncept vidí pouze jeho vlastník jako rastrový náhled.
    if (!$file || $file['smazano'] !== null) co_chyba('Příloha není dostupná.', 404);
    if ($inline && !co_obrazek_mime((string)$file['mime'])) co_chyba('Náhled tohoto typu souboru není povolen.', 404);
    if ($file['zprava'] === null) {
        if (!$inline || (int)$file['vlastnik'] !== $user) co_chyba('Příloha není dostupná.', 404);
    } else {
        if (!$file['konverzace']) co_chyba('Příloha není dostupná.', 404);
        co_konverzace($user, (int)$file['konverzace']);
    }
    // Cestu smi tvorit jen interni nahodny identifikator; puvodni nazev slouzi pouze stazeni.
    if (!preg_match('/^[a-f0-9]{64}$/D', (string)$file['soubor'])) co_chyba('Příloha není dostupná.', 404);
    $path = co_uloziste() . '/' . $file['soubor'];
    if (!is_file($path)) co_chyba('Příloha není dostupná.', 404);
    // Před zobrazením kontrolujeme skutečný obsah, nikoli jen metadata v DB či příponu.
    if ($inline && (new finfo(FILEINFO_MIME_TYPE))->file($path) !== $file['mime']) co_chyba('Obrázek není dostupný.', 404);
    return ['priloha' => $file, 'cesta' => $path];
}
