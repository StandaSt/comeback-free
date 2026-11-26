<?php
declare(strict_types=1);

/*
 * Účel souboru: Definuje povolené stránky Administrace a vybere aktuální kostru PP.
 * Vlastní zobrazované panely vcetne vypinatelne diagnostiky zůstávají v admin_includes.
 * Správa změn IS má samostatnou stránku chráněnou právem 112.
 * Systémový přehled má pouze čtecí stránku pod právem 108 a přebírá jeho schválený název.
 */

function cb_admin_pages(): array
{
    return [
        'dohled_problemu' => [
            'file' => __DIR__ . '/../admin_pages/admin_dohled_page.php',
            'title' => 'Systémový přehled',
        ],
        'zmeny_is' => [
            'file' => __DIR__ . '/../admin_pages/admin_verzovani_page.php',
            'title' => 'Změny v IS',
        ],
        'diagnostika_vykonu' => [
            'file' => __DIR__ . '/../admin_pages/admin_diagnostika_page.php',
            'title' => 'Diagnostika výkonu',
        ],
        'historie_cinnosti' => [
            'file' => __DIR__ . '/../admin_pages/admin_cinnost_page.php',
            'title' => 'Historie činnosti',
        ],
        'uzivatele' => [
            'file' => __DIR__ . '/../admin_pages/admin_uzivatele_page.php',
            'title' => 'Správa uživatelů',
        ],
        'prava_roli' => [
            'file' => __DIR__ . '/../admin_pages/admin_prava_roli_page.php',
            'title' => 'Globální práva - oprávnění rolí',
        ],
        'editace_prav' => [
            'file' => __DIR__ . '/../admin_pages/admin_editace_prav_page.php',
            'title' => 'Editovat práva',
        ],
        'individualni_prava' => [
            'file' => __DIR__ . '/../admin_pages/admin_individualni_prava_page.php',
            'title' => 'Individuální práva uživatele',
        ],
        'firma_pridat' => [
            'file' => __DIR__ . '/../admin_pages/admin_firma_pridat_page.php',
            'title' => 'Přidání nové firmy do IS',
        ],
        'spousteni_scriptu' => [
            'file' => __DIR__ . '/../admin_pages/admin_spousteni_scriptu_page.php',
            'title' => 'Ruční spouštění scriptů',
        ],
        'export_db' => [
            'file' => __DIR__ . '/../admin_pages/admin_export_db_page.php',
            'title' => 'Export DB',
        ],
        'log_chyby' => [
            'file' => __DIR__ . '/../admin_pages/admin_log_chyby_page.php',
            'title' => 'Přehled chyb',
        ],
        'uprava_profilu' => [
            'file' => __DIR__ . '/../../common/pages/uprava_profilu.php',
            'title' => 'Úprava profilu',
        ],
    ];
}

function cb_admin_current_page(): array
{
    $pages = cb_admin_pages();
    $page = strtolower(trim((string)($_GET['page'] ?? 'prava_roli')));
    if (!isset($pages[$page])) {
        $page = 'prava_roli';
    }

    return [
        'key' => $page,
        'file' => $pages[$page]['file'],
        'title' => $pages[$page]['title'],
    ];
}
