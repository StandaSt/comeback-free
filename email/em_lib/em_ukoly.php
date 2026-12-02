<?php
/* Predani spolecne posty do Ukolu a Co-Tymu; stav a dostupne akce respektuji opravneni aktualniho uzivatele. */
declare(strict_types=1);
require_once __DIR__.'/../../ukoly/uk_lib/uk_pripraveno.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_zdroj_email.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_zadani_vytvorit.php';
require_once __DIR__.'/../../ukoly/uk_lib/uk_adresar.php';
// Stare nebo castecně nasazene schema nesmi rozbit cteni posty.
function em_ukoly_stav(mysqli $db,array $a,array $d): ?array
{
    if($a['typ']==='osobni'||!uk_pripraveno($db))return null;
    $t=uk_sql($db,"SELECT id,stav,odpovedny,resitel FROM uk_zadani WHERE zdroj_typ='email' AND zdroj_klic=?",[uk_email_klic($a,$d)])->get_result()->fetch_assoc();
    if(!$t)return null;
    $t['odpovedny_jmeno']=uk_sql($db,'SELECT '.cb_osoba_jmeno_sql('p.id_person').' jmeno FROM hr_person p WHERE p.id_user=?',[(int)$t['odpovedny']])->get_result()->fetch_assoc()['jmeno']??'';
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
    if(uk_tym_schema($db)){
        $names=uk_sql($db,'SELECT CASE u.uzivatel_typ WHEN 1 THEN '.cb_osoba_jmeno_sql('hp.id_person').' ELSE e.jmeno END jmeno FROM uk_ucastnik u JOIN uk_prideleni p ON p.id=u.prideleni LEFT JOIN hr_person hp ON u.uzivatel_typ=1 AND hp.id_user=u.uzivatel LEFT JOIN uk_externista e ON u.uzivatel_typ=2 AND e.id=u.uzivatel WHERE p.zadani=? AND p.nadrazene_id IS NULL AND u.odebran IS NULL',[(int)$t['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
        $t['prijemci']=implode(', ',array_column($names,'jmeno'));
        require_once __DIR__.'/em_ukoly_tym.php';
        $t['akce']=em_ukoly_tym_prehled($db,(int)($_SESSION['cb_user']['id_user']??0),(int)$t['id']);
        // Primarni prijemci uz jsou soucasti stavu sdilene posty; bez pristupu nezverejnujeme dalsi delegace.
        if(!$t['akce']['task_open']&&$t['stav']==='nabidnuto')$t['akce']['cekajici']=$t['prijemci'];
        return $t;
    }
    $names=uk_sql($db,"SELECT ".cb_osoba_jmeno_sql('p.id_person')." jmeno FROM uk_nabidka n JOIN hr_person p ON p.id_user=n.prijemce WHERE n.zadani=? AND n.reakce='ceka'",[(int)$t['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
    $t['prijemci']=implode(', ',array_column($names,'jmeno'));
    // Pred migraci se nabidka ridi stejnou viditelnosti, pravem a schopnosti jako puvodni operace.
    $user=(int)($_SESSION['cb_user']['id_user']??0);$task=uk_ukol_nacist($db,(int)$t['id']);
    $visible=uk_muze_videt($db,$user,$task);$active=in_array($t['stav'],['nabidnuto','namitka','resi'],true);
    $offer=$visible&&$active&&uk_ma_pravo($db,$user,504)?uk_sql($db,"SELECT 1 FROM uk_nabidka WHERE zadani=? AND prijemce=? AND reakce='ceka'",[(int)$t['id'],$user])->get_result()->num_rows>0:false;
    $reviewer=in_array($t['stav'],['hotovo','namitka'],true)?(uk_sql($db,'SELECT '.cb_osoba_jmeno_sql('p.id_person').' jmeno FROM hr_person p WHERE p.id_user=?',[(int)$task['zadavatel']])->get_result()->fetch_assoc()['jmeno']??''):'';
    $t['akce']=['claim'=>$offer,'done'=>$visible&&$active&&(int)$t['resitel']===$user&&uk_schopnost($db,$user,'hotovo'),'task_open'=>$visible,'cekajici'=>in_array($t['stav'],['hotovo','namitka'],true)?$reviewer:($t['prijemci']?:$t['odpovedny_jmeno'])];
    return $t;
}
/** Nabidka respektuje novou identitu Co-Tymu i nezavisly pristup ke spolecne schrance. */
function em_ukoly_prijemci(mysqli $db,array $a): array
{
    if($a['typ']==='osobni'||!uk_pripraveno($db))throw new EmailChyba('Předání je dostupné pouze v připravené společné poště.');
    require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_schema.php';
    if(uk_tym_schema($db)){
        require_once __DIR__.'/../../ukoly/uk_lib/uk_tym_integrace.php';$people=[];
        foreach(uk_tym_integrace_prijemci($db,(int)$_SESSION['cb_user']['id_user']) as $p)if(uk_email_pristup($db,$p['id'],(int)$a['id']))$people[]=['id'=>$p['id'],'jmeno'=>$p['jmeno']];return $people;
    }
    $user=(int)$_SESSION['cb_user']['id_user'];$people=[];
    if(!uk_ma_pravo($db,$user,505))throw new EmailChyba('Nemáte právo zadat požadavek.');
    foreach(uk_adresar($db,$user) as $p){$target=(int)$p['id_user'];if(uk_vztah($db,$user,$target,'pozadat')&&uk_ma_pravo($db,$target,504)&&uk_email_pristup($db,$target,(int)$a['id']))$people[]=['id'=>$target,'jmeno'=>$p['jmeno']];}
    return $people;
}
function em_ukoly_predat(mysqli $db,array $a,array $d,Webklex\PHPIMAP\Client $client): int
{
    if($a['typ']==='osobni'||!uk_pripraveno($db))throw new EmailChyba('Předat lze pouze zprávu ze společné schránky.');
    $target=(int)($d['prijemce']??0);
    $linked=em_ukoly_stav($db,$a,$d);
    if($linked)throw new EmailValidace('Tato zpráva už má úkol #'.$linked['id'].'. Pro další předání otevřete jeho detail.','task_exists');
    $work=em_pracovni_stav($db,$a,$d);
    if($work['stav']==='resi'&&$work['zamceno']&&(int)$work['resitel']!==(int)$_SESSION['cb_user']['id_user'])throw new EmailValidace('Zprávu právě vyřizuje jiný uživatel.','message_locked');
    if(!in_array($target,array_column(em_ukoly_prijemci($db,$a),'id'),true))throw new EmailChyba('Příjemce nemá potřebná oprávnění nebo přístup ke schránce.');
    $message=em_zprava($client,$d,false);$detail=em_mime_detail($client,$d,'auto');
    $plain=(string)$detail['text'];if($plain==='')$plain=html_entity_decode(strip_tags((string)$detail['html']),ENT_QUOTES|ENT_HTML5,'UTF-8');
    if(strlen($plain)>1024*1024)throw new EmailChyba('Obsah e-mailu je pro podklad úkolu příliš velký.');
    $subject=mb_substr(trim((string)$message->subject),0,180)?:'E-mail k řešení';
    $parts=em_mime_struktura($client,(int)$d['uid']);
    $source=['typ'=>'email','klic'=>uk_email_klic($a,$d),'data'=>['account'=>(int)$a['id'],'folder'=>(string)$d['folder'],'validity'=>(int)$d['validity'],'uid'=>(int)$d['uid'],'predmet'=>$subject,'text'=>$plain],
        'prilohy'=>static function()use($client,$d,$parts): Generator{
            foreach($parts as $part)if(!$part['body'])yield ['nazev'=>em_nazev_prilohy($part['name']),'obsah'=>em_mime_obsah($client,(int)$d['uid'],$part,28*1024*1024)];
        }];
    $task=['typ'=>'pozadavek','nazev'=>'E-mail: '.$subject,'popis'=>uk_text($d,'popis',4000,false)."\n\n".mb_substr($plain,0,15000),'termin'=>(string)($d['termin']??''),'klient_id'=>(string)($d['klient_id']??''),'prijemci'=>[$target]];
    return uk_zadani_vytvorit($db,(int)$_SESSION['cb_user']['id_user'],$task,$source);
}
// Pri IMAP presunu se meni pouze poloha zdroje, historie a identita ukolu zustavaji.
function em_ukoly_presun(mysqli $db,array $a,array $old,array $new): void
{
    if(!uk_pripraveno($db))return;
    $row=uk_sql($db,"SELECT id,zdroj_data FROM uk_zadani WHERE zdroj_typ='email' AND zdroj_klic=?",[uk_email_klic($a,$old)])->get_result()->fetch_assoc();
    if(!$row)return;$data=json_decode($row['zdroj_data'],true,32,JSON_THROW_ON_ERROR);
    $data=array_replace($data,['folder'=>$new['folder'],'validity'=>(int)$new['validity'],'uid'=>(int)$new['uid']]);
    uk_sql($db,'UPDATE uk_zadani SET zdroj_klic=?,zdroj_data=? WHERE id=?',[uk_email_klic($a,$new),json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),(int)$row['id']]);
}
// Prejmenovani slozky zachova i zdroj bez kratkeho pracovniho zamku v email_stav.
function em_ukoly_prejmenovat(mysqli $db,array $a,string $old,string $new,string $delimiter): void
{
    if(!uk_pripraveno($db))return;
    $rows=uk_sql($db,"SELECT zdroj_data FROM uk_zadani WHERE zdroj_typ='email' AND JSON_EXTRACT(zdroj_data,'$.account')=?",[(int)$a['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($rows as $r){$ref=json_decode($r['zdroj_data'],true,32,JSON_THROW_ON_ERROR);$path=$ref['folder'];if($path!==$old&&!str_starts_with($path,$old.$delimiter))continue;$next=$ref;$next['folder']=$new.substr($path,strlen($old));em_ukoly_presun($db,$a,$ref,$next);}
}
