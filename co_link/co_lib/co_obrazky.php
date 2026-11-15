<?php
/* Co-Link: kontrola interních odkazů na obrázky; každý musí patřit k přílohám stejné zprávy. */
declare(strict_types=1);

/** Sdílený seznam rastrových typů bezpečných pro zobrazení v prvku img; SVG není povoleno. */
function co_obrazek_mime(string $mime): bool
{
    return in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true);
}

/** Kontroluje také ručně sestavené požadavky, nikoli jen obsah vytvořený naším editorem. */
function co_obrazky_overit(string $text, array $files): void
{
    $at = strrpos($text, "\n\x1eCO1:");
    if ($at !== false) $text = substr($text, 0, $at);
    preg_match_all('/!\[obrázek\]\(co:([1-9][0-9]{0,9})\)/u', $text, $matches);
    if (count($matches[1]) > 20) throw new DomainException('Do zprávy lze vložit nejvýše 20 obrázků.', 400);
    $allowed = [];
    foreach ($files as $file) if (co_obrazek_mime((string)$file['mime'])) $allowed[(int)$file['id']] = true;
    foreach ($matches[1] as $id) {
        if (!isset($allowed[(int)$id])) throw new DomainException('Vložený obrázek nepatří k přílohám této zprávy.', 400);
    }
}
