<?php
declare(strict_types=1);
/* Účel: Správa Veřejného info v Provozu s právem 221: ověří druh sdělení a přesný náhled příjemců před zveřejněním a spravuje obsah a platnost.
 * Koncept žije krátce jen v session; do DB se ukládá zpráva a konkrétní příjemci bez JSON filtrů.
 */
require_once __DIR__.'/../../common/db/db_admin_sdeleni.php';
require_once __DIR__.'/../../common/lib/firemni_pristup.php';

/** Chybějící právo ve starší relaci bezpečně odmítneme bez chyby celého menu. */
function cb_provoz_sdeleni_ma_pravo(): bool
{
    return array_key_exists(221, $_SESSION['prava_stav'] ?? []) && cb_pravo_ma(221);
}

/** Stránka i přímé požadavky vyžadují Provoz a právo 221 pro správu Veřejného info. */
function cb_provoz_sdeleni_firmy(mysqli $db, int $user): array
{
    if (!cb_pravo_ma(200)) { throw new CbUserVisibleException('Nemáte přístup do Provozu.',403); }
    if (!cb_provoz_sdeleni_ma_pravo()) { throw new CbUserVisibleException('Nemáte právo spravovat Veřejné info.',403); }
    $firmy=cb_firemni_pristup_firmy($db,$user,true);
    if ($firmy===[]) { throw new CbUserVisibleException('Nemáte povolenou žádnou firmu.'); }
    return $firmy;
}

/** Prázdný či podvržený výběr nesmí nechtěně oslovit všechny uživatele. */
function cb_provoz_sdeleni_ids(mixed $raw, array $allowed): array
{
    if (!is_array($raw)) { throw new CbUserVisibleException('Neplatný výběr příjemců.'); }
    $ids=[];
    foreach ($raw as $id) {
        $value=filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($value===false || !in_array($value,$allowed,true)) { throw new CbUserVisibleException('Výběr obsahuje nepovolenou položku.'); }
        $ids[$value]=$value;
    }
    sort($ids);
    return array_values($ids);
}

/** Sestaví pouze explicitně vybraný režim a zkontroluje délky i platnost před náhledem. */
function cb_provoz_sdeleni_draft(array $post, array $lists): array
{
    foreach (['nadpis','obsah','rezim'] as $key) {
        if (isset($post[$key]) && !is_string($post[$key])) { throw new CbUserVisibleException('Neplatná hodnota formuláře sdělení.'); }
    }
    $title=trim((string)($post['nadpis']??'')); $body=trim((string)($post['obsah']??''));
    $days=filter_var($post['dny']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10]]);
    if ($title==='' || $body==='') { throw new CbUserVisibleException('Vyplňte nadpis a text sdělení.'); }
    if (mb_strlen($title)>120 || mb_strlen($body)>1000) { throw new CbUserVisibleException('Nadpis může mít nejvýše 120 znaků a text 1 000 znaků.'); }
    if ($days===false) { throw new CbUserVisibleException('Platnost musí být 1 až 10 dnů.'); }
    $type=cb_provoz_sdeleni_druh($post['id_druh']??null,$lists['druhy']);
    $mode=(string)($post['rezim']??'');
    if (!in_array($mode,['vsichni','skupina','jednotlivec'],true)) { throw new CbUserVisibleException('Vyberte příjemce sdělení.'); }
    $selection=['rezim'=>$mode];
    if ($mode==='skupina') {
        foreach (['role','sloty','pobocky'] as $key) {
            $selection[$key]=cb_provoz_sdeleni_ids($post[$key]??[],array_map('intval',array_column($lists[$key],'id')));
        }
        if (($selection['role']===[] && $selection['sloty']===[]) || $selection['pobocky']===[]) {
            throw new CbUserVisibleException('Vyberte alespoň jednu roli nebo slot a alespoň jednu pobočku.');
        }
    } elseif ($mode==='jednotlivec') {
        $selection['id_users']=cb_provoz_sdeleni_ids($post['id_users']??[],array_map('intval',array_column($lists['lide'],'id_user')));
        if ($selection['id_users']===[]) { throw new CbUserVisibleException('Vyberte alespoň jednoho uživatele.'); }
    }
    return ['nadpis'=>$title,'obsah'=>$body,'dny'=>$days,'id_druh'=>(int)$type['id'],'druh_nazev'=>$type['nazev'],'vyber'=>$selection];
}

/** Druh ověřujeme proti aktivnímu číselníku, nikoli podle klientem zaslaného názvu. */
function cb_provoz_sdeleni_druh(mixed $raw, array $types): array
{
    $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    foreach ($types as $type) {
        if ($id!==false && (int)$type['id']===$id) { return $type; }
    }
    throw new CbUserVisibleException('Vyberte platný druh sdělení.');
}

/** Publikovat lze pouze přesně ten obsah a seznam, který správce viděl v čerstvém náhledu. */
function cb_provoz_sdeleni_vstup(string $action, int $user): array
{
    $db=db();$firmy=cb_provoz_sdeleni_firmy($db,$user);
    if ($action==='ciselniky' && ($_SERVER['REQUEST_METHOD']??'')==='GET') { return cb_sdeleni_ciselniky($db,$firmy); }
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { throw new CbUserVisibleException('Použijte formulář sdělení.'); }
    cb_crf_vyzaduj();
    if (in_array($action,['upravit','ukoncit'],true)) {
        $id=filter_var($_POST['id_sdeleni']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) { throw new CbUserVisibleException('Neplatné sdělení.'); }
        $obsah=null;
        if ($action==='upravit') {
            // Editace nesmí měnit příjemce, platnost ani potvrzení přečtení.
            foreach (['nadpis','obsah','verze'] as $key) {
                if (!isset($_POST[$key]) || !is_string($_POST[$key])) { throw new CbUserVisibleException('Neplatná hodnota formuláře sdělení.'); }
            }
            $title=trim($_POST['nadpis']);$body=trim($_POST['obsah']);
            if ($title==='' || $body==='') { throw new CbUserVisibleException('Vyplňte nadpis a text sdělení.'); }
            if (mb_strlen($title)>120 || mb_strlen($body)>1000) { throw new CbUserVisibleException('Nadpis může mít nejvýše 120 znaků a text 1 000 znaků.'); }
            $obsah=['nadpis'=>$title,'obsah'=>$body,'verze'=>$_POST['verze']];
        }
        cb_sdeleni_admin_zmenit($db,$firmy,$id,$obsah);
        return ['id_sdeleni'=>$id];
    }
    if ($action==='nahled') {
        unset($_SESSION['cb_sdeleni_draft']);
        $draft=cb_provoz_sdeleni_draft($_POST,cb_sdeleni_ciselniky($db,$firmy));
        $draft['prijemci']=cb_sdeleni_prijemci($db,$firmy,$draft['vyber']);
        if ($draft['prijemci']===[]) { throw new CbUserVisibleException('Výběru neodpovídá žádný aktivní uživatel.'); }
        $draft['token']=bin2hex(random_bytes(24));$draft['do']=time()+600;$draft['autor']=$user;
        $_SESSION['cb_sdeleni_draft']=$draft;
        return ['token'=>$draft['token'],'nadpis'=>$draft['nadpis'],'obsah'=>$draft['obsah'],'dny'=>$draft['dny'],'id_druh'=>$draft['id_druh'],'druh_nazev'=>$draft['druh_nazev'],'prijemci'=>$draft['prijemci']];
    }
    $draft=$_SESSION['cb_sdeleni_draft']??null;
    if (!is_array($draft) || $draft['autor']!==$user || $draft['do']<time() || !hash_equals($draft['token'],(string)($_POST['token']??''))) {
        throw new CbUserVisibleException('Náhled vypršel nebo již byl odeslán. Zobrazte nový náhled příjemců.');
    }
    // I změna či vypnutí druhu po náhledu vyžaduje nový náhled před publikací.
    $type=cb_provoz_sdeleni_druh($draft['id_druh']??null,cb_sdeleni_druhy($db));
    if ($type['nazev']!==$draft['druh_nazev']) {
        unset($_SESSION['cb_sdeleni_draft']);
        throw new CbUserVisibleException('Druh sdělení se změnil. Před zveřejněním obnovte náhled.');
    }
    $fresh=cb_sdeleni_prijemci($db,$firmy,$draft['vyber']);
    if ($fresh!==$draft['prijemci']) { unset($_SESSION['cb_sdeleni_draft']);throw new CbUserVisibleException('Seznam příjemců se změnil. Před zveřejněním obnovte náhled.'); }
    $id=cb_sdeleni_zverejni($db,$user,$draft);
    unset($_SESSION['cb_sdeleni_draft']);
    return ['id_sdeleni'=>$id,'pocet'=>count($draft['prijemci'])];
}
