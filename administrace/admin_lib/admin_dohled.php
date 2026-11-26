<?php
declare(strict_types=1);
/* Čisté filtry, bezpečné texty a odkazy čtecího přehledu událostí; neprovádí změny účtů ani odesílání zpráv. */

/** Výslovně evidované právo je nutné i při přímém otevření stránky či volání datové vrstvy. */
function cb_dohled_povolen(): bool
{
    return isset($_SESSION['prava_stav'][108]) && cb_pravo_ma(100) && cb_pravo_ma(108);
}

/** Kategorie nejsou odvozené ze zobrazovaných názvů číselníků. */
function cb_dohled_kategorie(): array
{
    return [''=>'Vše','akce'=>'Uživatelské akce','prihlaseni'=>'Přihlášení','email'=>'E-maily',
        'notifikace'=>'Notifikace','prvni'=>'První vstupy a odkazy hesla','profil'=>'Změny profilu','zarizeni'=>'Zařízení','chyby'=>'Chyby'];
}

/** Odmítne chybný rozsah a čte i druh oznámení bez polí nebo neomezených hodnot z URL. */
function cb_dohled_filtry(array $input): array
{
    $text=static fn($key,$default='') => is_scalar($input[$key]??null)?trim((string)$input[$key]):$default;
    $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')))->format('Y-m-d');
    $from=$text('dh_od',$today); $to=$text('dh_do',$today);
    foreach ([$from,$to] as $date) {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Prague'));
        if (!$parsed || $parsed->format('Y-m-d')!==$date) throw new InvalidArgumentException('Vyberte platné datum od a do.');
    }
    if ($from>$to) throw new InvalidArgumentException('Datum od nesmí být pozdější než datum do.');
    $category=$text('dh_typ'); $state=$text('dh_stav');
    $q=mb_substr($text('dh_q'),0,150,'UTF-8');
    // Nové hledání má přednost před dříve vybraným účtem z detailu osoby.
    return ['q'=>$q,'osoba'=>$q!==''?0:max(0,(int)$text('dh_osoba','0')),
        'od'=>$from,'do'=>$to,'typ'=>array_key_exists($category,cb_dohled_kategorie())?$category:'',
        'stav'=>in_array($state,['','ok','chyba','ceka','info'],true)?$state:'',
        'modul'=>mb_substr($text('dh_modul'),0,40,'UTF-8'),
        'druh'=>$category==='notifikace'?mb_substr($text('dh_druh'),0,64,'UTF-8'):'',
        'strana'=>max(1,min(10000,(int)$text('dh_strana','1'))),
        'pocet'=>in_array((int)$text('dh_pocet','50'),[25,50,100],true)?(int)$text('dh_pocet','50'):50];
}

/** Volný text logu zbaví odkazů a tajemství; syrové JSON, SQL, hashe a tokeny přehled vůbec nečte. */
function cb_dohled_text(string $text): string
{
    $text=preg_replace('~https?://\S+~iu','[odkaz skryt]',$text)??'';
    $text=preg_replace('~\b(heslo|password|passwd|pin|token|secret|cookie|authorization|klic_auth|klic_public|heslo_hash)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|\S+)~iu','$1=[skryto]',$text)??'';
    $text=preg_replace('~\b[A-Za-z0-9_/-]{40,}={0,2}\b~u','[skryto]',$text)??'';
    return mb_substr($text,0,1500,'UTF-8');
}

/** Stránkování i přechod na osobu zachová právě zvolené filtry. */
function cb_dohled_url(array $filters, array $changes=[]): string
{
    $filters=array_replace($filters,$changes);
    $query=['m'=>'administrace','page'=>'dohled_problemu'];
    foreach ($filters as $key=>$value) $query['dh_'.$key]=$value;
    return cb_root_url('index.php?'.http_build_query($query));
}

/** Převod UTC používá pravidla PHP pro Prahu i přes změnu letního času, bez závislosti na časových tabulkách MariaDB. */
function cb_dohled_utc_sql(string $from, string $to): string
{
    $tz=new DateTimeZone('Europe/Prague');
    $start=(new DateTimeImmutable($from,$tz))->modify('-2 days')->getTimestamp();
    $end=(new DateTimeImmutable($to,$tz))->modify('+2 days')->getTimestamp();
    $changes=$tz->getTransitions($start,$end);
    $offset=(int)$changes[0]['offset']; $cases=[];
    foreach(array_reverse(array_slice($changes,1)) as $change) {
        $cases[]="WHEN c.cas_udalosti>='".gmdate('Y-m-d H:i:s',$change['ts'])."' THEN ".(int)$change['offset'];
    }
    $seconds=$cases?'CASE '.implode(' ',$cases).' ELSE '.$offset.' END':(string)$offset;
    return 'TIMESTAMPADD(SECOND,'.$seconds.',c.cas_udalosti)';
}
