<?php
/* Vazba ukolu na spolecnou postu; kazdy prijemce musi mit aktualni pristup ke schrance. */
declare(strict_types=1);
require_once __DIR__.'/uk_identita.php';
require_once __DIR__.'/../../email/core.php';
// Kontrola ciziho uzivatele nesmi vyuzit prava odesilatele ze session.
function uk_email_pristup(mysqli $db,int $user,int $account): bool
{
    $rights=cb_db_prava_cti($db,$user);
    if(!isset($rights['prava'][800])||(int)($rights['prava_stav'][800]??0)!==1)return false;
    $a=uk_sql($db,'SELECT * FROM email_ucet WHERE id=? AND aktivni=1',[$account])->get_result()->fetch_assoc();
    if(!$a||!in_array($a['typ'],['pobocka','info'],true))return false;
    try{$p=em_osoba($db,$user);$access=em_pristup_mapa($db,$p);$branches=em_pobocky_main($db,$p);
        $shared=isset($rights['prava'][801])&&(int)($rights['prava_stav'][801]??0)===1;
        return em_vidi_ucet($p,$a,$branches,$shared,$access[$account]??null);
    }catch(DomainException|EmailChyba $e){return false;}
}
function uk_email_klic(array $a,array $ref): string
{
    return (int)$a['id'].':'.hash('sha256',(string)$ref['folder']).':'.(int)$ref['validity'].':'.(int)$ref['uid'];
}
