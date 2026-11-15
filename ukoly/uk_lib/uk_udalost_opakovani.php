<?php
/* Cisty vypocet opakovani v prazskem mistnim case; vyjimky pouzivaji puvodni cas vyskytu. */
declare(strict_types=1);

// Overeni data neprovadi tichou normalizaci neexistujiciho dne.
function uk_udalost_den(string $value): string
{
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Europe/Prague'));
    if(!$d||$d->format('Y-m-d')!==$value)throw new DomainException('Zadejte platné datum.');
    return $value;
}
// Pravidlo uklada pouze rozpoznane hodnoty, aby vypocet nemohl spoustet libovolne modifikatory dat.
function uk_udalost_pravidlo(array $data,string $start): ?array
{
    $type=(string)($data['opakovani']??'zadne');
    if($type==='zadne')return null;
    if(!in_array($type,['denne','tydne','mesicne','rocne'],true))throw new DomainException('Neplatný typ opakování.');
    $step=filter_var($data['interval']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
    if($step===false)throw new DomainException('Interval opakování musí být 1 až 100.');
    $until=trim((string)($data['opakovani_do']??''));
    if($until!==''&&(uk_udalost_den($until)<substr($start,0,10)))throw new DomainException('Konec opakování předchází první události.');
    $days=array_values(array_unique(array_map('intval',(array)($data['dny']??[]))));sort($days);
    if($type==='tydne'&&(!$days||array_diff($days,range(1,7))))throw new DomainException('Vyberte dny týdenního opakování.');
    return ['typ'=>$type,'interval'=>$step,'dny'=>$type==='tydne'?$days:[],'do'=>$until?:null];
}
// Jeden neexistujici cas pri prechodu na letni cas se preskoci; ostatni vyskyty zachovaji hodinu.
function uk_udalost_vyskyty(array $event,DateTimeImmutable $from,DateTimeImmutable $to,array $exceptions=[]): array
{
    if(!empty($event['zruseno']))return [];
    $tz=new DateTimeZone('Europe/Prague');$from=$from->setTimezone($tz);$to=$to->setTimezone($tz);
    if($to<=$from||$from->diff($to)->days>370)throw new DomainException('Kalendář načítejte nejvýše po jednom roce.');
    $anchor=new DateTimeImmutable($event['zacatek'],$tz);$finish=new DateTimeImmutable($event['konec'],$tz);
    $rule=is_array($event['opakovani']??null)?$event['opakovani']:json_decode((string)($event['opakovani']??''),true);
    $duration=$anchor->diff($finish);$out=[];
    $append=static function(string $key)use(&$out,$event,$duration,$from,$to,$exceptions,$tz): void {
        $row=$event;$row['vyskyt']=$key;$row['zacatek']=$key;
        $row['konec']=(new DateTimeImmutable($key,$tz))->add($duration)->format('Y-m-d H:i:s');
        if(isset($exceptions[$key])){
            if(!empty($exceptions[$key]['zruseno']))return;
            $row=array_replace($row,$exceptions[$key]['data']);
        }
        if($row['zacatek']<$to->format('Y-m-d H:i:s')&&$row['konec']>$from->format('Y-m-d H:i:s'))$out[$key]=$row;
    };
    if(!$rule){$append($anchor->format('Y-m-d H:i:s'));return array_values($out);}
    // Hledame jen dny zasahujici zobrazovane obdobi, ne celou historii nekonecne serie.
    $lookback=min(366,(int)$duration->days+1);
    $day=$from->setTime(0,0)->modify('-'.$lookback.' days');
    if($day<$anchor->setTime(0,0))$day=$anchor->setTime(0,0);
    $stop=$to->setTime(0,0)->modify('+1 day');
    $week=$anchor->modify('monday this week')->setTime(0,0);
    for(;$day<$stop;$day=$day->modify('+1 day')){
        $date=$day->format('Y-m-d');if(!empty($rule['do'])&&$date>$rule['do'])break;
        $candidate=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date.' '.$anchor->format('H:i:s'),$tz);
        if(!$candidate||$candidate->format('Y-m-d H:i:s')!==$date.' '.$anchor->format('H:i:s')||$candidate<$anchor)continue;
        $step=(int)$rule['interval'];$match=false;
        switch($rule['typ']){
            case 'denne':$match=((int)$anchor->setTime(0,0)->diff($day)->days%$step)===0;break;
            case 'tydne':$match=((int)floor($week->diff($day)->days/7)%$step)===0&&in_array((int)$day->format('N'),$rule['dny'],true);break;
            case 'mesicne':$months=((int)$day->format('Y')-(int)$anchor->format('Y'))*12+(int)$day->format('n')-(int)$anchor->format('n');$match=$months%$step===0&&$day->format('d')===$anchor->format('d');break;
            case 'rocne':$match=((int)$day->format('Y')-(int)$anchor->format('Y'))%$step===0&&$day->format('m-d')===$anchor->format('m-d');break;
        }
        if($match)$append($candidate->format('Y-m-d H:i:s'));
    }
    // Presunuty vyskyt muze do obdobi prijit i z jineho mesice; overeni puvodniho klice dela zapisova sluzba.
    foreach($exceptions as $key=>$exception){
        if($key>=$event['zacatek']&&(empty($rule['do'])||substr($key,0,10)<=$rule['do']))$append($key);
    }
    return array_values($out);
}
// Otisk meni potvrzeni a pripominky pouze pri zmene konkretniho obsahu ci ucastniku.
function uk_udalost_otisk(array $event): string
{
    $targets=array_map('intval',$event['prijemci']??[]);sort($targets);
    return hash('sha256',json_encode([$event['nazev'],$event['popis'],$event['zacatek'],$event['konec'],(int)$event['soukrome'],(int)($event['celodenni']??0),$targets],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
