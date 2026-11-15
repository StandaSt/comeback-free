<?php
declare(strict_types=1);
/* Stránky a jednotné menu Co-Týmu včetně lidí a nastavení podle skutečných práv; původní kalendář a správa zůstávají oddělené. */

// Kalendar kontroluje vstup a schopnost levelu, sprava sve samostatne globalni pravo.
function cb_ukoly_stranka_povolena(int $right, bool $calendar=false): bool
{
    $user=(int)($_SESSION['cb_user']['id_user']??0);
    if(!$user||empty($_SESSION['login_ok'])||!empty($_SESSION['cb_prebrani_prav']))return false;
    if(!isset($_SESSION['prava'][500],$_SESSION['prava'][$right]))return false;
    require_once __DIR__.'/uk_pripraveno.php';
    require_once __DIR__.'/uk_identita.php';
    $db=db();
    if(!uk_pripraveno($db))return false;
    try{return $calendar?uk_muze_kalendar($db,$user):uk_ma_pravo($db,$user,$right);}catch(DomainException){return false;}
}

// Spolecny seznam slouzi aktivnimu menu i sablonam pro prepinani modulu.
function cb_ukoly_pages(): array
{
    require_once __DIR__.'/uk_tym_schema.php';
    if(uk_tym_schema(db())){
        require_once __DIR__.'/uk_tym_auth.php';
        require_once __DIR__.'/uk_tym_sprava.php';
        // Stejný ověřený účet řídí položky levého menu i navigaci samostatné aplikace.
        $actor=uk_tym_auth(db());
        return [
        ['page'=>'prehled','label'=>'Nástěnka'],
        ...((isset($_SESSION['prava'][510])||isset($_SESSION['prava'][501]))?[['page'=>'nove','label'=>'Nové zadání']]:[]),
        ...(cb_ukoly_stranka_povolena(500,true)?[['page'=>'kalendar','label'=>'Kalendář']]:[]),
        ...(cb_ukoly_stranka_povolena(507)?[['page'=>'sprava','label'=>'Správa úkolů']]:[]),
        ...(!empty($actor['prava']['zve_lidi'])?[['page'=>'lide','label'=>'Lidé']]:[]),
        ...($actor&&uk_tym_spravce(db(),$actor)?[['page'=>'nastaveni','label'=>'Nastavení']]:[]),
    ];}
    return [
        ['page' => 'prehled', 'label' => 'Přehled'],
        ['page' => 'nove_zadani', 'label' => 'Nové zadání'],
        ['page' => 'prehled_ukolu', 'label' => 'Přehled úkolů'],
        ['page' => 'ukoly_pro_me', 'label' => 'Úkoly pro mě'],
        ['page' => 'me_pozadavky', 'label' => 'Mé požadavky'],
        ...(cb_ukoly_stranka_povolena(500,true) ? [['page'=>'kalendar','label'=>'Kalendář']] : []),
        ...(cb_ukoly_stranka_povolena(507) ? [['page'=>'sprava','label'=>'Správa úkolů']] : []),
    ];
}

// Pri primem odkazu zustava kontrola zakazane stranky na jejim serverovem vstupu.
function cb_ukoly_current_page(array $pages): array
{
    $page = strtolower(trim((string)($_GET['page'] ?? 'prehled')));
    // Detail nema vlastni polozku menu, ale jde o vyhradni internu routu.
    if($page==='detail')return ['key'=>'detail','title'=>'Detail zadání'];
    if($page==='sprava')return ['key'=>'sprava','title'=>'Správa úkolů'];
    if($page==='kalendar')return ['key'=>'kalendar','title'=>'Kalendář'];
    foreach ($pages as $item) {
        if ((string)$item['page'] === $page) {
            return ['key' => $page, 'title' => (string)$item['label']];
        }
    }
    if ($page === 'uprava_profilu') {
        return ['key' => 'uprava_profilu', 'title' => 'Úprava profilu'];
    }

    return ['key' => 'prehled', 'title' => 'Přehled'];
}
