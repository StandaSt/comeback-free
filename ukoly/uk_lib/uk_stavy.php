<?php
/* Ciste validace pracovnich stavu a uzivatelske popisy bez DB. */
declare(strict_types=1);
function uk_stavy(): array
{
    return ['nabidnuto'=>'Čeká na přijetí','namitka'=>'Čeká na rozhodnutí zadavatele','resi'=>'Řeší se','hotovo'=>'Čeká na kontrolu','uzavreno'=>'Uzavřeno'];
}
function uk_text(array $data,string $key,int $max,bool $required=true): string
{
    if(!is_scalar($data[$key]??''))throw new DomainException('Neplatný text.');
    $text=trim((string)($data[$key]??''));
    if(($required&&$text==='')||mb_strlen($text)>$max)throw new DomainException('Vyplňte '.$key.' v povolené délce do '.$max.' znaků.');
    return $text;
}
// Termin nema povoleny neplatny den ani nejednoznacny volny anglicky zapis.
function uk_datum(string $value,bool $required=false): ?string
{
    if($value===''&&!$required)return null;
    $v=str_replace('T',' ',$value);
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$v,new DateTimeZone('Europe/Prague'));
    if(!$d||$d->format('Y-m-d H:i')!==$v)throw new DomainException('Zadejte platné datum a čas.');
    return $d->format('Y-m-d H:i:s');
}
