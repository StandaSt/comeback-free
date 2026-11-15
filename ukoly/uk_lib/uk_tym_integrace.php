<?php
/* Co-Tym: adapter existujicich vstupu Co-Linku a E-mailu bez zmen jejich pracovnich operaci. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zadani_vytvorit.php';

/** Stary format zustava jen na rozhrani; skutecny zapis provadi autorizovana nova logika. */
function uk_tym_zdroj_vytvorit(mysqli $db,int $user,array $d,?array $source): int
{
    $a=uk_tym_osoba($db,1,$user);if(!$a)throw new DomainException('Nemáte přístup do Co-Týmu.');
    $d['typ']='ukol';$d['prijemci']=array_map(static fn($id)=>'1:'.(int)$id,(array)($d['prijemci']??[]));
    // Existujici klienti pouzivaji UUID s pomlckami, nove formulare kompaktni nahodny klic.
    $d['klient_id']=substr(hash('sha256',(string)($d['klient_id']??'')),0,36);
    return uk_tym_vytvorit($db,$a,$d,$source);
}

/** Pro zdrojove aplikace vraci jen interni resitele, nikdy adresar externistu nebo jejich prava. */
function uk_tym_integrace_prijemci(mysqli $db,int $user): array
{
    $a=uk_tym_osoba($db,1,$user);if(!$a||empty($a['prava']['zaklada_ukoly']))return [];
    return array_values(array_filter(uk_tym_adresar($db,$a),static fn($p)=>$p['typ']===1&&!empty($p['prava']['resi_ukoly'])));
}
