<?php
/* E-mail: izolovane overeni pracovnich tlacitek, cekajicich osob a vetvi Co-Tymu bez pripojeni k DB. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;

/** Vybere skutecne produkcni funkce bez bootstrapu a bez moznosti otevrit spojeni. */
function em_test_nacti(string $file,array $names): void
{
    $tokens=token_get_all(file_get_contents($file));
    for($i=0;$i<count($tokens);$i++){
        if(!is_array($tokens[$i])||$tokens[$i][0]!==T_FUNCTION)continue;
        $start=$i;$j=$i+1;while(is_array($tokens[$j])&&$tokens[$j][0]===T_WHITESPACE)$j++;
        if(!is_array($tokens[$j])||!in_array($tokens[$j][1],$names,true))continue;
        $code='';$depth=0;$opened=false;
        for($i=$start;$i<count($tokens);$i++){
            $t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;
            if($t==='{'){$depth++;$opened=true;}
            if($t==='}'&&--$depth===0&&$opened)break;
        }
        eval($code);
    }
}
em_test_nacti(__DIR__.'/../../email/data.php',['em_pracovni_akce']);
em_test_nacti(__DIR__.'/../../email/em_lib/em_ukoly_tym.php',['em_ukoly_tym_moznosti','em_ukoly_tym_ceka']);
em_test_nacti(__DIR__.'/../../ukoly/uk_lib/uk_tym_pristup.php',['uk_tym_je']);
require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_vetve_stav.php';
$checks=0;
/** Kazda kontrola pojmenuje porusenou situaci. */
function em_test_over(bool $ok,string $text): void {global $checks;if(!$ok)throw new RuntimeException($text);$checks++;}
$actor=['typ'=>1,'id'=>20,'prava'=>['resi_ukoly'=>true,'resi_projekty'=>true]];
$context=['zadani'=>['id'=>7,'typ'=>'pozadavek','stav'=>'nabidnuto','zadavatel_typ'=>1,'zadavatel'=>10],
    'ukoly'=>[], 'pristup'=>['vidi'=>true,'plny'=>true,'vetve'=>[1=>true]],
    'prideleni'=>[['id'=>1,'zadani'=>7,'nadrazene_id'=>null,'stav'=>'nabidnuto','zadal_typ'=>1,'zadal'=>10]],
    'ucastnici'=>[['id'=>1,'prideleni'=>1,'uzivatel_typ'=>1,'uzivatel'=>20,'prijato'=>null,'odebran'=>null]]];
$options=em_ukoly_tym_moznosti($actor,$context);
em_test_over(count($options['claim'])===1&&!$options['done'],'Prijemce muze prijmout, ale jeste neodevzdat.');
em_test_over(em_ukoly_tym_ceka($context)===[['typ'=>1,'id'=>20]],'Ceka se na prijemce.');
$other=array_replace($actor,['id'=>10]);
em_test_over(!em_ukoly_tym_moznosti($other,$context)['claim'],'Autor nema pravo prijmout cizi praci.');
$invisible=$context;$invisible['pristup']['vidi']=false;
em_test_over(!em_ukoly_tym_moznosti($actor,$invisible)['claim'],'Bez pristupu k ukolu nelze prijimat ani s pravem resitele.');
$noRight=$actor;$noRight['prava']['resi_ukoly']=false;
em_test_over(!em_ukoly_tym_moznosti($noRight,$context)['claim'],'Samotne prirazeni nenahrazuje pravo resit.');
$external=array_replace($actor,['typ'=>2]);
em_test_over(!em_ukoly_tym_moznosti($external,$context)['claim'],'Cislo externisty nezameni interniho uzivatele.');
$working=$context;$working['zadani']['stav']='resi';$working['prideleni'][0]['stav']='resi';$working['ucastnici'][0]['prijato']='2026-11-29 12:00:00';
$options=em_ukoly_tym_moznosti($actor,$working);
em_test_over(!$options['claim']&&count($options['done'])===1&&count($options['resume'])===1,'Prijata prace se odevzdava, odpoved muze obnovit svuj postovni zamek.');
$team=$working;$team['ucastnici'][]=['id'=>2,'prideleni'=>1,'uzivatel_typ'=>1,'uzivatel'=>21,'prijato'=>null,'odebran'=>null];
em_test_over(!em_ukoly_tym_moznosti($actor,$team)['done'],'Bez prijeti spoluresitele nelze odevzdat.');
em_test_over(em_ukoly_tym_ceka($team)===[['typ'=>1,'id'=>21]],'Na tahu je dosud neprijaty spoluresitel.');
$team['ucastnici'][1]['odebran']='2026-11-29 13:00:00';
em_test_over(count(em_ukoly_tym_moznosti($actor,$team)['done'])===1,'Odebrany spoluresitel neblokuje praci.');
$delegated=$working;
$delegated['prideleni'][]=['id'=>2,'zadani'=>7,'nadrazene_id'=>1,'stav'=>'resi','zadal_typ'=>1,'zadal'=>20];
$delegated['ucastnici'][]=['id'=>2,'prideleni'=>2,'uzivatel_typ'=>1,'uzivatel'=>21,'prijato'=>'2026-11-29 12:00:00','odebran'=>null];
em_test_over(!em_ukoly_tym_moznosti($actor,$delegated)['done'],'Rozpracovana delegace blokuje odevzdani.');
em_test_over(em_ukoly_tym_ceka($delegated)===[['typ'=>1,'id'=>21]],'Ceka se na resitele delegace.');
$delegated['prideleni'][1]['stav']='hotovo';
em_test_over(em_ukoly_tym_ceka($delegated)===[['typ'=>1,'id'=>20]],'Odevzdana delegace ceka na sveho zadavatele.');
$delegated['prideleni'][1]['stav']='uzavreno';
em_test_over(count(em_ukoly_tym_moznosti($actor,$delegated)['done'])===1,'Potvrzena delegace uz neblokuje.');
$hidden=$delegated;$hidden['prideleni'][1]['stav']='resi';$hidden['pristup']=['vidi'=>true,'plny'=>false,'vetve'=>[1=>true]];
em_test_over(em_ukoly_tym_ceka($hidden)===[],'Skryta delegace nezverejni sveho clena.');
$review=$working;$review['zadani']['stav']='hotovo';$review['prideleni'][0]['stav']='hotovo';
em_test_over(em_ukoly_tym_ceka($review)===[['typ'=>1,'id'=>10]],'Kontrola ceka na autora, ne na puvodniho prijemce.');
em_test_over(!em_ukoly_tym_moznosti($actor,$review)['done'],'Odevzdana prace se znovu neodevzdava.');
$closed=$working;$closed['zadani']['stav']='uzavreno';
em_test_over(!em_ukoly_tym_moznosti($actor,$closed)['done']&&em_ukoly_tym_ceka($closed)===[],'Uzavrene zadani nema pracovni akci ani cekajici lidi.');
$project=$working;$project['zadani']['typ']='projekt';$project['ukoly']=[['projekt_id'=>7,'stav'=>'resi']];
em_test_over(!em_ukoly_tym_moznosti($actor,$project)['done'],'Projekt ceka na uzavreni svych ukolu.');
$ambiguous=$working;$ambiguous['prideleni'][]=array_replace($working['prideleni'][0],['id'=>3]);$ambiguous['ucastnici'][]=array_replace($working['ucastnici'][0],['id'=>3,'prideleni'=>3]);
em_test_over(count(em_ukoly_tym_moznosti($actor,$ambiguous)['done'])===2,'Vice vlastnich vetvi vyzaduje vyber v detailu.');
$state=['stav'=>'nove','zamceno'=>0,'resitel'=>null,'ukol'=>null,'ukoly_dostupne'=>true];
$a=em_pracovni_akce($state,false,20);
em_test_over($a['claim']&&$a['done']&&!$a['release']&&$a['task_assign'],'Nova sdilena posta nabizi jen smysluplne akce.');
$a=em_pracovni_akce($state,true,20);
em_test_over(!$a['claim']&&$a['done']&&!$a['task_assign'],'Soukroma posta ma vyrizeni bez sdileneho prevzeti.');
$done=array_replace($state,['stav'=>'vyrizeno']);$a=em_pracovni_akce($done,true,20);
em_test_over(!$a['done']&&$a['release'],'Vyrizenou soukromou postu lze vratit.');
$locked=array_replace($state,['stav'=>'resi','zamceno'=>1,'resitel'=>21]);$a=em_pracovni_akce($locked,false,20);
em_test_over(!$a['claim']&&!$a['done']&&!$a['release']&&!$a['task_assign'],'Cizi platny postovni zamek nepusti pracovni akce.');
$locked['zamceno']=0;em_test_over(em_pracovni_akce($locked,false,20)['claim'],'Prosly zamek neblokuje prevzeti.');
$state['ukol']=['id'=>7,'stav'=>'nabidnuto','akce'=>['claim'=>false,'done'=>false,'task_open'=>true,'cekajici'=>'Alena Hušnerová']];
$a=em_pracovni_akce($state,false,20);
em_test_over(!$a['release']&&!$a['task_assign']&&$a['task_open'],'Vazba na ukol zakaze vraceni i duplicitni zadani.');
em_test_over($a['release_popis']==='Zpráva patří k úkolu č. 7 a čeká se na akci uživatele: Alena Hušnerová.','Tooltip pouziva cislo ukolu a cele jmeno.');
$finished=$state;$finished['stav']='vyrizeno';$finished['ukol']['akce']['claim']=true;
em_test_over(!em_pracovni_akce($finished,false,20)['claim'],'Prevzeti ukolu v poste nesmi narazit na jiz vyrizeny postovni stav.');
$state['ukol']['stav']='uzavreno';$a=em_pracovni_akce($state,false,20);
em_test_over(str_contains($a['release_popis'],'Úkol je uzavřený.')&&!str_contains($a['release_popis'],'čeká'),'Uzavreny ukol nepredstira cekani.');
echo "OK: $checks kontrol bez DB a site.\n";
