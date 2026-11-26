<?php
declare(strict_types=1);
/* Ověřuje přístup k pobočkové poště podle práv, slotu a MAIN; trénink jej nemění. Bez DB a sítě. */
if (PHP_SAPI !== 'cli') exit;

/** Načte jen vybrané funkce produkce, aby test nespouštěl bootstrap ani připojení. */
function email_test_funkce(string $file, array $names): void
{
    $tokens=token_get_all(file_get_contents($file));
    for($i=0,$n=count($tokens);$i<$n;$i++){
        if(!is_array($tokens[$i]) || $tokens[$i][0]!==T_FUNCTION)continue;
        $start=$i;$j=$i+1;
        while(is_array($tokens[$j]) && $tokens[$j][0]===T_WHITESPACE)$j++;
        if(!is_array($tokens[$j]) || !in_array($tokens[$j][1],$names,true))continue;
        $code='';$depth=0;$opened=false;
        for($i=$start;$i<$n;$i++){
            $token=$tokens[$i];$code.=is_array($token)?$token[1]:$token;
            if($token==='{'){$depth++;$opened=true;}
            if($token==='}' && --$depth===0 && $opened)break;
        }
        eval($code);
    }
}
email_test_funkce(__DIR__.'/../../email/core.php',['em_pristup_cesty','em_vidi_ucet','em_pravo']);
email_test_funkce(__DIR__.'/../../email/sprava.php',['em_sprava_pravo_duvody','em_sprava_pristup_duvody']);
$checks=0;
/** Selhání označí konkrétní pravidlo přístupu. */
function email_over(bool $ok,string $message): void
{
    global $checks;
    if(!$ok)throw new RuntimeException($message);
    $checks++;
}
$person=['id_user'=>7,'id_firma'=>1,'manager'=>false,'branch_user'=>true,'branch_mail_pizzar'=>true,'branch_mail_role'=>false,'training'=>false];
$account=['typ'=>'pobocka','id_pob'=>10,'id_firma'=>1,'id_user'=>0];
email_over(em_vidi_ucet($person,$account,[10],false),'Pizzař bez vedoucí role vidí svou MAIN.');
email_over(!em_vidi_ucet($person,$account,[11],false),'Cizí MAIN přístup neuděluje.');
email_over(!em_vidi_ucet($person,$account,[],false),'Bez MAIN není přístup.');
email_over(em_vidi_ucet($person,$account,[10,11],false),'Více MAIN zachovává přístup ke konkrétní pobočce.');
$courier=array_replace($person,['branch_mail_pizzar'=>false,'branch_mail_role'=>true]);
email_over(!em_vidi_ucet($courier,$account,[10],false),'Vedoucí role bez slotu pizzaře neotevře poštu přes MAIN.');
email_over(!em_vidi_ucet($person,array_replace($account,['id_firma'=>2]),[10],true),'Jiná firma zůstává nepřístupná.');
email_over(!em_vidi_ucet($person,array_replace($account,['typ'=>'info']),[10],false),'MAIN neotevírá informační schránku.');
email_over(!em_vidi_ucet($person,array_replace($account,['typ'=>'osobni','id_user'=>7]),[10],false),'Slot neotevírá osobní schránku.');
$training=array_replace($person,['training'=>true]);
email_over(em_vidi_ucet($training,$account,[10],false),'Trénink neomezuje výchozí přístup podle MAIN.');
$custom=['main'=>true,'training'=>false,'granted'=>false];
email_over(em_vidi_ucet($person,$account,[10],false,$custom),'Vlastní pravidlo MAIN zahrnuje pizzaře.');
email_over(em_vidi_ucet($training,$account,[10],false,$custom),'Uložené vyloučení tréninku již přístup neomezuje.');
email_over(em_vidi_ucet($training,$account,[10],false,array_replace($custom,['training'=>true])),'Výslovné zahrnutí tréninku funguje.');
email_over(!em_vidi_ucet($training,$account,[11],false),'Trénink neotevře cizí MAIN.');
email_over(!em_vidi_ucet($training,array_replace($account,['id_firma'=>2]),[10],true),'Trénink neobejde firmu.');
email_over(!em_vidi_ucet($person,$account,[10],true,array_replace($custom,['main'=>false])),'Právo 801 neobchází vlastní seznam bez MAIN.');
email_over(em_vidi_ucet($courier,$account,[],false,['granted'=>true]),'Přímé přiřazení zachovává samostatnou cestu.');
$_SESSION=['login_ok'=>1,'prava_stav'=>[800=>1],'prava'=>[800=>1]];
email_over(em_pravo(800),'Aktivní právo 800 umožní vstup.');
unset($_SESSION['prava'][800]);
email_over(!em_pravo(800),'Slot ani MAIN nenahrazují právo 800.');
$reasons=em_sprava_pristup_duvody(['main'],[],$person,null,[],'Testovací pobočka');
email_over(in_array('Slot pizzař + MAIN Testovací pobočka',$reasons,true),'Správa popisuje skutečný důvod přístupu.');
/** Izolovaný výstup skutečné šablony používá stejné escapování a lokální cesty bez bootstrapu. */
function h(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function cb_root_url(string $path): string { return '/'.$path; }
$template=file_get_contents(__DIR__.'/../../email/modul.php');
$markup=substr($template,strpos($template,'?>')+2);
ob_start();eval('?>'.$markup);$html=ob_get_clean();
email_over(str_contains($html,'name="access_main"> Pizzaři podle MAIN této pobočky'),'Skutečná šablona přepínače uvádí pizzaře.');
email_over(str_contains($html,'všem s platným slotem pizzaře a MAIN této pobočky'),'Šablona vysvětluje nové pravidlo.');
echo "OK: $checks kontrol pobočkové pošty, bez DB a sítě.\n";
