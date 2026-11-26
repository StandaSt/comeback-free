<?php
/* Co-Link: vytvoří ověřenou kopii zprávy a jejích zvolených příloh v soukromém chatu příjemce. */
declare(strict_types=1);

require_once __DIR__.'/co_odeslat.php';
require_once __DIR__.'/co_soukroma.php';
require_once __DIR__.'/co_priloha_pripravit.php';
require_once __DIR__.'/co_uloziste.php';
require_once __DIR__.'/../co_db/co_prilohu_vlozit.php';
require_once __DIR__.'/../co_db/co_zpravu_pro_zmenu_nacist.php';
require_once __DIR__.'/../../common/lib/osoba_jmeno.php';
require_once __DIR__.'/../../common/lib/osoba_udaje.php';

/** Oddělené soubory zajistí, že zdroj i přeposlaná kopie mají vlastní přístup a životnost. */
function co_preposlani_prilohy(int $user,int $source,array &$createdPaths): array
{
    $mapping=[];
    foreach(co_zpravy_prilohy_nacist([$source]) as $row){
        $id=(int)$row['id'];
        $file=co_priloha_pripravit($user,$id);
        $stored=bin2hex(random_bytes(32));
        $path=co_uloziste().'/'.$stored;
        $createdPaths[]=$path;
        if(!@copy($file['cesta'],$path))throw new RuntimeException('Kopii přílohy nelze uložit.');
        $metadata=$file['priloha'];
        $mapping[$id]=co_prilohu_vlozit($user,$metadata['nazev'],$stored,$metadata['mime'],(int)$metadata['velikost']);
    }
    return $mapping;
}

/** Přepočítá styly v jednotkách UTF-16, pokud se při kopírování změní délka značky obrázku. */
function co_preposlani_posun(int $position,array $changes): int
{
    $delta=0;
    foreach($changes as [$start,$end,$length]){
        if($position<=$start)break;
        if($position<$end)return $start+$delta+min($length,$position-$start);
        $delta+=$length-($end-$start);
    }
    return $position+$delta;
}

/** Vložené obrázky přesměruje na nové přílohy nebo ponechá čitelný popis vynechaného obrázku. */
function co_preposlani_obsah(array $format,array $files,string $author): string
{
    $original=$format['text'];
    $styles=$format['styly'];
    $text='';$previous=0;$changes=[];
    $units=static fn(string $value): int=>intdiv(strlen(mb_convert_encoding($value,'UTF-16LE','UTF-8')),2);
    preg_match_all('/!\[obrázek\]\(co:([1-9][0-9]{0,9})\)/u',$original,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    foreach($matches as [[$token,$offset],[$oldId]]){
        $newId=$files[(int)$oldId]??null;
        $replacement=$newId===null?'[Vložený obrázek]':'![obrázek](co:'.$newId.')';
        $start=$units(substr($original,0,$offset));
        $changes[]=[$start,$start+$units($token),$units($replacement)];
        $text.=substr($original,$previous,$offset-$previous).$replacement;
        $previous=$offset+strlen($token);
    }
    $text.=substr($original,$previous);
    foreach($styles as &$mark){
        $mark['s']=co_preposlani_posun($mark['s'],$changes);
        $mark['e']=co_preposlani_posun($mark['e'],$changes);
    }
    unset($mark);
    $styles=array_values(array_filter($styles,static fn(array $mark): bool=>$mark['s']<$mark['e']));
    return co_zprava_format_sbalit($text,$styles,$author);
}

/** Jeden potvrzený pokus atomicky uloží chat, kopii i běžnou push frontu Co-Linku. */
function co_preposlat(int $user,array $data): array
{
    $source=filter_var($data['zprava']??null,FILTER_VALIDATE_INT);
    $recipient=filter_var($data['prijemce']??null,FILTER_VALIDATE_INT);
    $revision=filter_var($data['revize']??null,FILTER_VALIDATE_INT);
    $include=$data['s_prilohami']??null;
    if(!$source || $source<1 || !$recipient || $recipient<1 || $recipient===$user || $revision===false || $revision<0 || !is_bool($include)){
        co_chyba('Vyberte zprávu a jednoho příjemce přeposlání.');
    }
    $members=co_soukrome_cleny_overit($user,[$recipient]);
    // Stejný pokus náleží právě této dvojici a zdrojové zprávě i při výpadku po commitu.
    $client='f_'.substr(hash('sha256',co_zprava_klient_id($data).':'.$source.':'.$recipient),0,34);
    $createdPaths=[];
    try {
        return co_transakce(static function()use($user,$source,$recipient,$revision,$include,$members,$client,&$createdPaths): array{
            $destination=co_soukromou_ulozit($user,$members);
            $channel=co_konverzace($user,$destination,true);
            if((int)$channel['archiv']===1)co_chyba('Cílová konverzace je archivovaná.',409);
            $existing=co_zpravu_podle_klienta_nacist($user,$client,true)[0]??null;
            if($existing){
                if((int)$existing['konverzace']!==$destination)co_chyba('Identifikátor zprávy už byl použit.',409);
                return ['id'=>(int)$existing['id']];
            }
            $message=co_zpravu_pro_zmenu_nacist($source)[0]??null;
            if(!$message || $message['smazano']!==null)co_chyba('Zpráva už není dostupná.',404);
            $sourceConversation=(int)$message['konverzace'];
            co_konverzace($user,$sourceConversation);
            if((int)$message['revize']!==$revision)co_chyba('Zpráva se mezitím změnila. Otevřete přeposlání znovu.',409);
            // Odesílatele vyloučíme podle uložené zprávy, i pokud požadavek neprošel výběrem v klientu.
            $authorId=(int)$message['autor'];
            if($recipient===$authorId)co_chyba('Zprávu nelze přeposlat jejímu odesílateli.');
            if($destination===$sourceConversation)co_chyba('Zpráva už v této konverzaci je.');

            $format=co_zprava_format_rozbalit($message['text']);
            $files=$include?co_preposlani_prilohy($user,$source,$createdPaths):[];
            $plain=preg_replace('/!\[obrázek\]\(co:[1-9][0-9]{0,9}\)/u','',$format['text']);
            if(trim($plain??'')==='' && !$files)co_chyba('Vyberte přílohy zprávy, nebo přeposlání zrušte.');
            $author=$format['preposlano_od']??(cb_osoba_jmeno(cb_osoby_nacist(db(),[$authorId])[$authorId]??[])?:'Uživatel');
            $text=co_preposlani_obsah($format,$files,$author);
            return ['id'=>co_zpravu_ulozit($user,$channel,$client,null,$text,array_values($files))];
        });
    } catch(Throwable $error) {
        // Soubory vzniklé před rollbackem odstraňujeme, zdrojové soubory sem nikdy nevstoupí.
        foreach($createdPaths as $path)if(is_file($path))@unlink($path);
        throw $error;
    }
}
