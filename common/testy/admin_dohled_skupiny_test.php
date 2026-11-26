<?php
declare(strict_types=1);
/* Ověřuje úplnost seskupení žádostí, oddělení opakovaných pokusů a nejednoznačné vazby bez přístupu k databázi. */
require __DIR__.'/../../administrace/admin_lib/admin_dohled_skupiny.php';
$count=0;
/** Očekávání popisuje skutečný výsledek skupiny, nikoli konkrétní podobu implementace. */
function ds_check(bool $ok,string $message): void {global $count;if(!$ok)throw new RuntimeException($message);$count++;}
/** Minimální anonymní událost má stejný formát jako čtecí adaptéry. */
function ds_row(string $id,string $time,string $code='',array $changes=[]): array {
    return array_replace(['id'=>$id,'cas'=>'2026-11-17 '.$time,'code'=>$code,'autor'=>7,'osoba'=>7,'typ'=>'email','modul'=>'is',
        'udalost'=>$code,'stav'=>'info','prijemce'=>'','detail'=>''],$changes);
}
$rows=[];
foreach(['12:32:28','12:38:23','12:42:33'] as $i=>$time){
    $email=$i===0?'puvodni@example.cz':'nova@example.cz';
    $rows[]=ds_row('akce:'.($i+1),$time,'reset_zadost');
    $rows[]=ds_row('zarizeni:'.($i*2+1),$time,'email_zadost',['autor'=>null,'prijemce'=>$email,'detail'=>'Příjemce: '.$email.'; účel: Nastavení nového hesla do IS Comeback']);
    $rows[]=ds_row('zarizeni:'.($i*2+2),date('H:i:s',strtotime($time)+1),'email_smtp_prijat',['autor'=>null,'prijemce'=>$email,'stav'=>'ok','detail'=>'Příjemce: '.$email.'; účel: Nastavení nového hesla do IS Comeback']);
}
$result=cb_dohled_seskupit(array_reverse($rows));
ds_check(count($result['groups'])===3,'Tři žádosti zůstanou třemi hlavními akcemi.');
ds_check(count($result['technical'])===0,'Transportní kroky jsou v detailech žádostí.');
foreach($result['groups'] as $group){ds_check(count($group['children'])===2,'Každá žádost má své dva technické kroky.');ds_check($group['stav']==='ok','Souhrnný výsledek převzal potvrzení SMTP.');ds_check($group['udalost']==='Žádost o změnu hesla','Hlavní řádek pojmenovává akci člověka.');}
ds_check($result['groups'][2]['prijemce']==='puvodni@example.cz','Historický příjemce není přepsán současnou adresou.');
$rows=[ds_row('email-zadost:15','10:00:00'),ds_row('email-potvrzeni:15','13:00:00','',['stav'=>'ok','typ'=>'profil'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'])===1&&count($result['groups'][0]['children'])===1,'Potvrzení e-mailu patří ke stejnému ID i po třech hodinách.');
ds_check($result['groups'][0]['children'][0]['vazba']==='Stejné ID požadavku','Přesná vazba není vydávána za časovou souvislost.');
$rows=[ds_row('2fa:5','11:00:00','',['typ'=>'prihlaseni']),ds_row('2fa-rozhodnuti:5','11:00:09','',['typ'=>'prihlaseni','stav'=>'ok']),
    ds_row('login:19','11:00:10','',['typ'=>'prihlaseni','udalost'=>'Přihlášení']),ds_row('push:8','11:00:01','',['typ'=>'notifikace','stav'=>'ok'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'])===1&&count($result['groups'][0]['children'])===3,'Login, 2FA rozhodnutí a push tvoří jeden pokus.');
ds_check(in_array('notifikace',$result['groups'][0]['categories'],true),'Notifikační filtr může hledat uvnitř přihlašovací akce.');
$rows=[ds_row('akce:1','12:00:00','reset_zadost'),ds_row('akce:2','12:00:01','reset_zadost'),
    ds_row('zarizeni:1','12:00:02','email_zadost',['prijemce'=>'test@example.cz','detail'=>'účel: Nastavení nového hesla do IS Comeback'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'])===2&&count($result['technical'])===1,'Nejednoznačný krok nesmí být připsán jednomu ze dvou pokusů.');
$rows=[ds_row('akce:1','12:00:00','reset_zadost'),ds_row('zarizeni:1','12:00:00','email_zadost',[
    'osoba'=>8,'autor'=>8,'prijemce'=>'jiny@example.cz','detail'=>'účel: Nastavení nového hesla do IS Comeback'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'][0]['children'])===0&&count($result['technical'])===1,'Současné události různých osob se nespojí.');
$rows=[ds_row('zarizeni:2','12:00:00','email_smtp_prijat',['stav'=>'ok','prijemce'=>'test@example.cz'])];
$result=cb_dohled_seskupit($rows);
ds_check($result['groups']===[]&&count($result['technical'])===1,'Samotný systémový transport netvoří uživatelskou akci.');
$rows=[ds_row('akce:1','12:00:00','reset_zadost'),ds_row('odkaz:4','11:59:59','',['typ'=>'prvni']),ds_row('odkaz-pouzit:4','12:15:00','',['typ'=>'prvni','stav'=>'ok'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'][0]['children'])===2,'Použití odkazu je v detailu přes shodné ID jeho vydání.');
$rows=[ds_row('2fa:5','11:00:00','',['typ'=>'prihlaseni']),ds_row('login:19','11:00:10','',['typ'=>'prihlaseni','udalost'=>'Přihlášení']),
    ds_row('zarizeni:500','11:00:10','prihlaseni_dokonceno',['typ'=>'prihlaseni','detail'=>'heslo; vazba 19','stav'=>'ok'])];
$result=cb_dohled_seskupit($rows);
ds_check(count($result['groups'])===1&&count($result['groups'][0]['children'])===2,'Sloučení loginu do 2FA zachová i kroky přesně navázané na login.');
ds_check($result['groups'][0]['children'][1]['vazba']==='Stejné ID požadavku','Doložené ID loginu má přednost před časovou vazbou.');
echo 'OK: '.$count.' kontrol seskupování bez DB.'.PHP_EOL;
