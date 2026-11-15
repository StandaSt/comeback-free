<?php
declare(strict_types=1);
/* Ucel: Pripravi menu Co-Tymu bez cteni ukolu; technicky klic modulu zustava ukoly. */
require_once __DIR__.'/uk_pages.php';

/** Jediný seznam položek zůstává v definici stránek Úkolů. */
function cb_ukoly_menu_data(): array
{
    return ['title'=>'Co-Tým','aria_label'=>'Menu Co-Týmu','items'=>cb_ukoly_pages()];
}
