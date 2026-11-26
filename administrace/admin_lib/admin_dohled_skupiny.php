<?php
declare(strict_types=1);
/* Seskupuje technické kroky pod vyvolávající uživatelské akce; přesné vazby odlišuje od jednoznačné časové souvislosti starších logů. */

/** ID zdroje určuje význam, nikoli přeložený zobrazovaný text. */
function cb_dohled_je_akce(array $row): bool
{
    $id=$row['id'];
    if(preg_match('/^(akce|cinnost_[a-z_]+|bad|login|email-zadost|2fa):/',$id))return true;
    return str_starts_with($id,'zarizeni:') && in_array($row['code']??'',[
        'email_odkaz_vydan','email_opakovany_pozadavek','email_pozadavek_omezen','email_odkaz_overen',
        'email_odkaz_odmitnut','parovani_zahajeno','vymena_telefonu_zahajena'],true);
}

/** Křížové časové přiřazení nikdy nespojí externí účet s číselně shodným účtem IS. */
function cb_dohled_ucet(array $row): int
{
    return (int)($row['osoba']?:$row['autor']);
}

/** Účel z pevně známých e-mailových toků; obecné události bez účelu se časově nepárují s jinými účely. */
function cb_dohled_ucel(array $row): string
{
    if(($row['code']??'')==='reset_zadost')return 'reset';
    if(str_starts_with($row['id'],'email-'))return 'zmena_emailu';
    $text=mb_strtolower((string)$row['detail'],'UTF-8');
    if(str_contains($text,'nastavení nového hesla')||str_contains($text,'zapomenute_heslo'))return 'reset';
    if(str_contains($text,'změn')&&str_contains($text,'e-mail'))return 'zmena_emailu';
    if(str_contains($text,'první vstup'))return 'pozvanka';
    if(preg_match('/účel:\s*(login|registrace|vymena|profil)\b/u',$text,$m))return $m[1];
    return '';
}

/** Sekundový index omezí párování na blízké akce jednoho účtu místo opakovaného procházení celého období. */
function cb_dohled_index_akci(array $groups): array
{
    $index=[];
    foreach($groups as $key=>$group)$index[cb_dohled_ucet($group)][strtotime($group['cas'])][$key]=$group;
    return ['_cas'=>$index];
}

/** Najde pouze jedinou časově blízkou hlavní akci stejného účtu a příjemce; nejednoznačný případ ponechá nerozřazený. */
function cb_dohled_blizka_akce(array $row,array $groups,callable $accept,int $before=10,int $after=10): ?string
{
    $user=cb_dohled_ucet($row);if($user<=0)return null;
    $at=strtotime($row['cas']);$matches=[];
    if(isset($groups['_cas'])){
        $candidates=[];
        for($second=$at-$after;$second<=$at+$before;$second++)foreach($groups['_cas'][$user][$second]??[] as $key=>$group)$candidates[$key]=$group;
        $groups=$candidates;
    }
    foreach($groups as $key=>$group){
        if(cb_dohled_ucet($group)!==$user||!$accept($group))continue;
        $delta=$at-strtotime($group['cas']);
        if($delta<-$before||$delta>$after)continue;
        if($row['prijemce']!==''&&$group['prijemce']!==''&&strcasecmp(trim($row['prijemce']),trim($group['prijemce']))!==0)continue;
        $matches[]=$key;
    }
    return count($matches)===1?$matches[0]:null;
}

/** Vložení ponechá původní událost i způsob přiřazení v detailu, neodvozuje původce z příjemce. */
function cb_dohled_pripojit(array &$groups,string $key,array $row,string $relation): void
{
    $row['vazba']=$relation;$groups[$key]['children'][]=$row;
    if($groups[$key]['prijemce']===''&&$row['prijemce']!=='')$groups[$key]['prijemce']=$row['prijemce'];
}

/** Vrátí hlavní akce, jejich úplné kroky a nerozřazenou technickou evidenci; opakované žádosti nikdy neslučuje navzájem. */
function cb_dohled_seskupit(array $rows): array
{
    usort($rows,static fn($a,$b)=>strcmp($a['cas'],$b['cas'])?:strnatcmp($a['id'],$b['id']));
    $groups=[];$technical=[];
    foreach($rows as $row){
        if(cb_dohled_je_akce($row)){
            if(($row['code']??'')==='reset_zadost')$row['udalost']='Žádost o změnu hesla';
            if(($row['code']??'')==='email_odkaz_vydan')$row['udalost']='Žádost o ověřovací e-mail';
            $row['children']=[];$groups[$row['id']]=$row;
        }else $technical[]=$row;
    }
    // Stavy jedné změny e-mailu a rozhodnutí jednoho 2FA mají neměnné ID společného záznamu.
    $remaining=[];
    foreach($technical as $row){
        $key=null;
        if(preg_match('/^email-(?:potvrzeni|zruseni):(\d+)$/',$row['id'],$m))$key='email-zadost:'.$m[1];
        if(preg_match('/^2fa-(?:rozhodnuti|expirace):(\d+)$/',$row['id'],$m))$key='2fa:'.$m[1];
        if(($row['code']??'')==='prihlaseni_dokonceno'&&preg_match('/; vazba ([0-9]+)$/',$row['detail'],$m))$key='login:'.$m[1];
        if($key!==null&&isset($groups[$key]))cb_dohled_pripojit($groups,$key,$row,'Stejné ID požadavku');
        else $remaining[]=$row;
    }
    // K dokončenému loginu může existovat samostatné zahájení 2FA; spojíme jen jediný odpovídající pokus.
    $twoFactor=cb_dohled_index_akci(array_filter($groups,static fn($g)=>str_starts_with($g['id'],'2fa:')));
    foreach(array_keys($groups) as $id){
        if(!str_starts_with($id,'login:')||!str_starts_with($groups[$id]['udalost'],'Přihlášení'))continue;
        $key=cb_dohled_blizka_akce($groups[$id],$twoFactor,static fn($g)=>true,0,180);
        if($key!==null){
            $login=$groups[$id];$steps=$login['children'];unset($login['children']);
            cb_dohled_pripojit($groups,$key,$login,'Časová souvislost stejného účtu');
            foreach($steps as $step)cb_dohled_pripojit($groups,$key,$step,$step['vazba']);
            unset($groups[$id]);
        }
    }
    // Požadavek transportu e-mailu je první krok navázaný na žádost; následné SMTP výsledky párujeme s tímto krokem.
    $mailRequests=[];$waiting=[];
    $emailGroups=cb_dohled_index_akci(array_filter($groups,static fn($g)=>cb_dohled_ucel($g)!==''));
    $issuedGroups=cb_dohled_index_akci(array_filter($groups,static fn($g)=>($g['code']??'')==='email_odkaz_vydan'));
    $resetGroups=cb_dohled_index_akci(array_filter($groups,static fn($g)=>($g['code']??'')==='reset_zadost'));
    $loginGroups=cb_dohled_index_akci(array_filter($groups,static fn($g)=>str_starts_with($g['id'],'2fa:')||str_starts_with($g['id'],'login:')));
    $allGroups=cb_dohled_index_akci($groups);
    foreach($remaining as $row){
        if(($row['code']??'')!=='email_zadost'){$waiting[]=$row;continue;}
        $purpose=cb_dohled_ucel($row);
        $key=cb_dohled_blizka_akce($row,$emailGroups,static fn($g)=>$purpose!==''&&cb_dohled_ucel($g)===$purpose,3,15);
        if($key===null && $purpose!=='reset')$key=cb_dohled_blizka_akce($row,$issuedGroups,
            static fn($g)=>($g['code']??'')==='email_odkaz_vydan',3,15);
        if($key!==null){
            cb_dohled_pripojit($groups,$key,$row,'Časová souvislost účtu, příjemce a žádosti');
            $mailRequests[]=['row'=>$row,'key'=>$key];
        }else $waiting[]=$row;
    }
    $technical=[];
    foreach($waiting as $row){
        $code=$row['code']??'';$key=null;$relation='Časová souvislost stejného účtu';
        if(in_array($code,['email_smtp_prijat','email_selhal'],true)){
            // Účel a příjemce musí odpovídat; více nerozlišitelných požadavků nepřiřazujeme odhadem.
            $matches=[];
            foreach($mailRequests as $request){
                $start=$request['row'];$delta=strtotime($row['cas'])-strtotime($start['cas']);
                if($delta>=0&&$delta<=120&&cb_dohled_ucet($row)===cb_dohled_ucet($start)
                    &&strcasecmp($row['prijemce'],$start['prijemce'])===0&&cb_dohled_ucel($row)===cb_dohled_ucel($start))$matches[]=$request['key'];
            }
            $matches=array_unique($matches);if(count($matches)===1)$key=array_values($matches)[0];
            $relation='Časová souvislost požadavku, příjemce a účelu e-mailu';
        }elseif(in_array($code,['email_odkaz_odeslan','email_odkaz_selhal'],true)){
            $key=cb_dohled_blizka_akce($row,$issuedGroups,static fn($g)=>true,0,120);
        }elseif(str_starts_with($row['id'],'odkaz:')){
            $key=cb_dohled_blizka_akce($row,$resetGroups,static fn($g)=>true,5,5);
        }elseif(str_starts_with($row['id'],'push:')||in_array($code,['push_prijat','push_selhal'],true)){
            $key=cb_dohled_blizka_akce($row,$twoFactor,static fn($g)=>true,0,120);
        }elseif(str_starts_with($row['id'],'chyba:')){
            $key=cb_dohled_blizka_akce($row,$allGroups,static fn($g)=>strcasecmp($g['modul'],$row['modul'])===0,0,10);
        }else{
            $key=cb_dohled_blizka_akce($row,$loginGroups,static fn($g)=>true,5,10);
        }
        if($key!==null)cb_dohled_pripojit($groups,$key,$row,$relation);else $technical[]=$row;
    }
    // Použití odkazu lze spojit přes ID s jeho dříve přiřazeným vydáním, nikoli přes poslední přihlášení osoby.
    $links=[];
    foreach($groups as $key=>$group)foreach($group['children'] as $child)if(str_starts_with($child['id'],'odkaz:'))$links[substr($child['id'],6)]=$key;
    $orphans=[];
    foreach($technical as $row){
        if(str_starts_with($row['id'],'odkaz-pouzit:')&&isset($links[substr($row['id'],13)]))cb_dohled_pripojit($groups,$links[substr($row['id'],13)],$row,'Stejné ID odkazu');
        else $orphans[]=$row;
    }
    foreach($groups as &$group){
        $group['categories']=[$group['typ']];$group['has_error']=$group['stav']==='chyba';
        $latest=$group['stav'];
        usort($group['children'],static fn($a,$b)=>strcmp($a['cas'],$b['cas'])?:strnatcmp($a['id'],$b['id']));
        foreach($group['children'] as $child){
            $group['categories'][]=$child['typ'];$group['has_error']=$group['has_error']||$child['stav']==='chyba';
            if(in_array($child['stav'],['ok','chyba','ceka'],true))$latest=$child['stav'];
        }
        $group['categories']=array_unique($group['categories']);$group['stav']=$latest;
    }
    unset($group);
    $groups=array_values($groups);usort($groups,static fn($a,$b)=>strcmp($b['cas'],$a['cas'])?:strnatcmp($b['id'],$a['id']));
    return ['groups'=>$groups,'technical'=>$orphans];
}
