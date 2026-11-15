<?php
/* Ceske popisy pracovnich udalosti a zmen bez technickeho JSON vystupu. */
declare(strict_types=1);
function uk_historie_akce(string $action): string
{
    return ['vytvoreno'=>'Vytvoření zadání','prijato'=>'Přijetí','odmita'=>'Nepřijetí s vysvětlením','podklady'=>'Žádost o podklady','predano'=>'Předání','odebrano'=>'Odebrání','hotovo'=>'Odevzdání výsledku','vraceno'=>'Vrácení k dopracování','uzavreno'=>'Potvrzené uzavření','komentar'=>'Komentář','upraveno'=>'Úprava zadání','priloha'=>'Přidaná příloha','stazeni_prilohy'=>'Stažení přílohy'][$action]??$action;
}
function uk_historie_zmeny(mysqli $db,array $data): array
{
    $out=[];
    foreach($data as $key=>$value){
        if(in_array($key,['prijemce','predchozi_odpovedny','novy_odpovedny','odpovedny'],true))$out[]=['prijemce'=>'Nový příjemce','predchozi_odpovedny'=>'Předchozí odpovědný','novy_odpovedny'=>'Nový odpovědný','odpovedny'=>'Odpovídá'][$key].': '.uk_jmeno($db,(int)$value);
        elseif($key==='prijemci')$out[]='Příjemci: '.implode(', ',array_map(static fn($id)=>uk_jmeno($db,(int)$id),(array)$value));
        elseif(in_array($key,['predchozi_termin','termin'],true))$out[]=($key==='predchozi_termin'?'Předchozí termín: ':'Termín: ').uk_cas($value);
        elseif(in_array($key,['predchozi_popis','puvodni_popis','popis','puvodni_nazev','nazev'],true))$out[]=['predchozi_popis'=>'Předchozí zadání','puvodni_popis'=>'Předchozí zadání','popis'=>'Zadání','puvodni_nazev'=>'Předchozí název','nazev'=>'Název'][$key].': '.$value;
    }
    return $out;
}
