<?php
declare(strict_types=1);
/* Sdružuje ověřené profily telefonu a jejich skutečně pozorované názvy; staré registrace i podepsané cookies zachovává. */
require_once __DIR__.'/prohlizec_nazev.php';

/** Název se zapisuje až po důkazu vlastní cookie; nepřepisuje řádek registrace, její klíče ani historii. */
function cb_telefon_prohlizec_zaznamenej(mysqli $db,int $user,int $profile): void
{
    $name=cb_prohlizec_aktualni();
    if($name==='' || cb_duveryhodne_zarizeni_cookie_id($db,$user,$reason,false,true)!==$profile)return;
    $stmt=cb_zarizeni_sql($db,"SELECT duvod FROM zarizeni_historie WHERE aplikace='is' AND id_user=? AND user_typ=1 AND id_zarizeni=? AND udalost='prohlizec_overen' ORDER BY id DESC LIMIT 1",[$user,$profile]);
    $previous=(string)($stmt->get_result()->fetch_assoc()['duvod']??'');$stmt->close();
    if($previous!==$name)cb_zarizeni_udalost($db,'is',$user,1,$profile,'prohlizec_overen',$name,$user);
}

/** Seznam čte jen platné potvrzené profily a výslovně přizná chybějící jména historických registrací. */
function cb_telefon_overene_prohlizece(mysqli $db,int $user): array
{
    $stmt=cb_zarizeni_sql($db,"SELECT z.id,h.duvod AS prohlizec FROM push_zarizeni z LEFT JOIN zarizeni_historie h ON h.id=(SELECT MAX(p.id) FROM zarizeni_historie p WHERE p.aplikace='is' AND p.id_user=z.id_user AND p.user_typ=1 AND p.id_zarizeni=z.id AND p.udalost='prohlizec_overen') WHERE z.id_user=? AND z.aktivni=1 AND z.overeni_stav='potvrzena' ORDER BY z.id",[$user]);
    $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();$names=[];$unknown=0;
    foreach($rows as $row){$name=(string)($row['prohlizec']??'');if(in_array($name,cb_prohlizec_nazvy(),true))$names[$name]=true;else $unknown++;}
    return ['nazvy'=>array_keys($names),'nezjistene'=>$unknown];
}

/** Pokyny k e-mailu zůstávají svázané s původním požadavkem, nikoli s prohlížečem pozdějšího otevření. */
function cb_telefon_email_prohlizec(mysqli $db,int $user,int $tokenId): string
{
    $stmt=cb_zarizeni_sql($db,"SELECT duvod FROM zarizeni_historie WHERE aplikace='is' AND id_user=? AND user_typ=1 AND id_vazba=? AND udalost='profil_email_prohlizec' ORDER BY id DESC LIMIT 1",[$user,$tokenId]);
    $name=(string)($stmt->get_result()->fetch_assoc()['duvod']??'');$stmt->close();return in_array($name,cb_prohlizec_nazvy(),true)?$name:'';
}

/** Bez doplňujícího schématu zůstává původní přihlášení funkční, nové profily se ale nesmějí vytvářet. */
function cb_telefon_profily_schema(mysqli $db): bool
{
    static $cache=null;$cache??=new WeakMap();
    if(isset($cache[$db]))return $cache[$db];
    $r=$db->query("SHOW COLUMNS FROM push_zarizeni WHERE Field='telefon_id'");
    $ok=$r->num_rows===1;$r->free();
    $r=$db->query("SHOW COLUMNS FROM push_parovani WHERE Field='pridani_profilu'");
    $ok=$ok && $r->num_rows===1;$r->free();$cache[$db]=$ok;return $ok;
}

/** Původní registrace s NULL je kořenem telefonu; její ID ani klíč migrace nepřepisuje. */
function cb_telefon_profil_telefon(mysqli $db,int $user,int $profile): int
{
    if($user<=0 || $profile<=0)return 0;
    $column=cb_telefon_profily_schema($db)?'COALESCE(telefon_id,id)':'id';
    $stmt=cb_zarizeni_sql($db,"SELECT $column telefon FROM push_zarizeni WHERE id=? AND id_user=? AND aktivni=1 AND overeni_stav='potvrzena'",[$profile,$user]);
    $id=(int)($stmt->get_result()->fetch_assoc()['telefon']??0);$stmt->close();return $id;
}

/** QR může schválit kterýkoli platný profil stejného telefonu, nikdy jiný účet nebo ukončená registrace. */
function cb_telefon_profily_shodne(mysqli $db,int $user,int $first,int $second): bool
{
    if($first<=0 || $second<=0)return false;
    $phone=cb_telefon_profil_telefon($db,$user,$first);
    return $phone>0 && $phone===cb_telefon_profil_telefon($db,$user,$second);
}
