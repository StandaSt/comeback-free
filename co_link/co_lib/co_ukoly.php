<?php
/* Vytvoreni ukolu z dostupne zpravy; po migraci pouziva adapter Co-Tymu, puvodni prilohy zustavaji v konverzaci. */
declare(strict_types=1);
require_once __DIR__.'/../../ukoly/uk_lib/uk_pripraveno.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_adresar.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_zadani_vytvorit.php';
require_once __DIR__.'/co_konverzace.php';
require_once __DIR__.'/co_ukol_prilohy.php';
// Zdroj musi byt dostupnou zpravou v konverzaci zadavatele; ID od klienta nestaci.
function co_ukol_zprava(int $user,int $id): array
{
    $message=uk_sql(db(),'SELECT * FROM co_zprava WHERE id=? AND smazano IS NULL',[$id])->get_result()->fetch_assoc();
    if(!$message)throw new DomainException('Zpráva není dostupná.');
    co_konverzace($user,(int)$message['konverzace']);
    return $message;
}
// Bez rucni migrace nebo prav se nove ovladani v existujicim komunikatoru nezobrazi.
function co_ukoly_dostupne(int $user): bool
{
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
    if(uk_tym_schema(db())){require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_integrace.php';$a=uk_tym_osoba(db(),1,$user);return $a&&!empty($a['prava']['zaklada_ukoly']);}
    return uk_pripraveno(db())&&uk_ma_pravo(db(),$user,500)&&(uk_ma_pravo(db(),$user,501)||uk_ma_pravo(db(),$user,505));
}
/** Po migraci nabizi interni resitele podle prav Co-Tymu, pred ni zachova levely a pusobnost. */
function co_ukoly_prijemci(int $user): array
{
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
    if(uk_tym_schema(db())){require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_integrace.php';return array_map(static fn($p)=>['id_user'=>$p['id'],'jmeno'=>$p['jmeno'],'typy'=>['ukol']],uk_tym_integrace_prijemci(db(),$user));}
    if(!uk_pripraveno(db())||!uk_ma_pravo(db(),$user,500))return [];
    // Typ musi respektovat prava zadavatele i vztah k prijemci; nepredvybirame zakazany ukol.
    $people=[];
    foreach(uk_adresar(db(),$user,true) as $person){
        if(!uk_ma_pravo(db(),(int)$person['id_user'],504))continue;
        $person['typy']=[];
        foreach(['ukol'=>[501,'zadat'],'pozadavek'=>[505,'pozadat']] as $type=>[$right,$action])if(uk_ma_pravo(db(),$user,$right)&&uk_vztah(db(),$user,(int)$person['id_user'],$action))$person['typy'][]=$type;
        if($person['typy'])$people[]=$person;
    }
    return $people;
}
// Nove prilohy predame existujicimu transakcnimu zapisu; selhani nezanecha castecne vytvoreny ukol.
function co_ukol_vytvorit(int $user,array $d,array $uploads=[]): int
{
    if(!uk_pripraveno(db()))throw new DomainException('Úkoly čekají na instalaci SQL.');
    $id=(int)($d['zprava']??0);$message=co_ukol_zprava($user,$id);
    $added=co_ukol_prilohy($uploads);
    $plain=explode("\n\x1eCO1:",$message['text'])[0];
    $source=['typ'=>'colink','klic'=>null,'data'=>['zprava'=>$id,'konverzace'=>(int)$message['konverzace'],'text'=>$plain,'autor'=>(int)$message['autor']],
        // Kopiruji se pouze nove HTTP prilohy, nikdy soubory drive odeslane v Co-Linku.
        'prilohy'=>static function()use($added): Generator{
            foreach($added as $file){$content=file_get_contents($file['cesta']);if($content===false)throw new RuntimeException('Novou přílohu nelze načíst.');yield ['nazev'=>$file['nazev'],'obsah'=>$content];}
        }];
    $task=['typ'=>(string)($d['typ']??'ukol'),'nazev'=>(string)($d['nazev']??''),'popis'=>(string)($d['popis']??'')."\n\n".mb_substr($plain,0,15000),'termin'=>(string)($d['termin']??''),'klient_id'=>(string)($d['klient_id']??''),'prijemci'=>[(int)($d['prijemce']??0)]];
    return uk_zadani_vytvorit(db(),$user,$task,$source);
}
