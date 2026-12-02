<?php
declare(strict_types=1);
/* Overi obnovu, navaznost Co-Linku, technicky log i strucne upozorneni se spravnou identitou; DB je pouze pametova. */
require __DIR__.'/prihlaseni_pamet.php';
require __DIR__.'/../lib/push_obnova.php';
// Sdileny adapter jiz ma nahrady osobniho zdroje; funkce dohledu nacteme bez jeho provoznich zavislosti.
auth_test_functions(__DIR__.'/../lib/push_obnova_dohled.php');

/** Adaptér přidává jen čtení výsledků daného odběru a kontrolu kolize; neznámé SQL dále test zastaví. */
class PushObnovaDb extends mysqli
{
    public array $internalNames=[];
    public array $externalNames=[];
    public array $results=[];
    public array $linkConnections=[];
    public ?string $failEvent=null;
    public function execute(string $raw,array $p): array
    {
        $sql=preg_replace('/\s+/',' ',trim($raw));
        // Jmena vracime oddelene pro oba typy identity, i kdyz maji stejne ciselne ID.
        if($sql==='SELECT jmeno jmeno FROM hr_person p WHERE p.id_user=?')return isset($this->internalNames[$p[0]])?[['jmeno'=>$this->internalNames[$p[0]]]]:[];
        if($sql==='SELECT jmeno FROM uk_externista WHERE id=?')return isset($this->externalNames[$p[0]])?[['jmeno'=>$this->externalNames[$p[0]]]]:[];
        if(str_starts_with($sql,'SELECT COUNT(*) AS zaznamu,MIN(FLOOR(UNIX_TIMESTAMP(kdy)')){
            $rows=array_filter($this->history,static fn($r)=>$r['aplikace']===$p[0]&&$r['user']===$p[1]&&$r['typ']===$p[2]
                && $r['zarizeni']===$p[3]&&$r['udalost']==='push_obnova_prubeh'&&str_starts_with($r['duvod'],substr($p[4],0,-1)));
            return [['zaznamu'=>count($rows),'okno'=>$rows?123:null]];
        }
        if(str_starts_with($sql,'SELECT h.udalost,h.duvod FROM zarizeni_historie h')){
            $rows=array_values(array_filter($this->results,static fn($r)=>$r['app']===$p[0]&&$r['user']===$p[1]&&($r['type']??1)===$p[2]&&$r['device']===$p[3]&&$r['sub']===$p[4]
                && ($r['udalost']==='push_prijat'||preg_match('/^HTTP (404|410);/',$r['duvod']))));
            return $rows?[end($rows)]:[];
        }
        if(str_starts_with($sql,'SELECT o.id,o.id_zarizeni,o.klic_public,o.klic_auth,')){
            $link=str_contains($sql,'LEFT JOIN co_zarizeni current_pc');
            [$app,$device,$endpoint]=array_pad($link?array_slice($p,2):$p,3,'');
            $current=$link?($this->linkConnections[$p[0]]??null):null;
            $rows=[];
            foreach($this->subscriptions as $r){
                if($r['aplikace']!==$app || $r['id_zarizeni']===$device || $r['stav']!=='aktivni')continue;
                $previous=$this->linkConnections[$r['id_zarizeni']]??null;
                $canResume=$current && $previous && $current['user']===$p[1] && $previous['user']===$p[1]
                    && $r['id_user']===$p[1] && $r['user_typ']===1 && !$current['revoked'] && !$previous['revoked']
                    && !$current['expired'] && $previous['expired'] && $current['profile']!=='' && $current['profile']!==null
                    && $current['profile']===$previous['profile'];
                if($endpoint==='' ? !$canResume : $endpoint!==$r['endpoint'])continue;
                $rows[]=$r+['lze_navazat'=>(int)$canResume];
            }
            return $rows;
        }
        if($sql==="UPDATE zarizeni_push_odber SET stav='nahrazeny',ukoncen=NOW(6) WHERE id=? AND stav='aktivni'"){
            $this->subscriptions[$p[0]]['stav']='nahrazeny';return [['changed'=>1]];
        }
        if(str_starts_with($sql,'INSERT INTO zarizeni_historie') && $p[4]===$this->failEvent)throw new RuntimeException('Fiktivní výpadek při převodu.');
        if(str_starts_with($sql,'SELECT duvod FROM zarizeni_historie')) {
            foreach(array_reverse($this->history) as $r)if($r['aplikace']===$p[0]&&$r['user']===$p[1]&&$r['typ']===$p[2]&&$r['zarizeni']===$p[3]&&$r['udalost']==='opravneni_prostredi')return [['duvod'=>$r['duvod']]];
            return [];
        }
        return parent::execute($raw,$p);
    }
}
$checks=0;
/** Jediná neúspěšná podmínka ukončí test bez provozní sítě a DB. */
function push_over(bool $ok,string $why): void {global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
// Upozorneni obsahuje overene jmeno a srozumitelnou pricinu bez diagnostickych poli.
$nameDb=new PushObnovaDb();$nameDb->internalNames[635]='Elizabeth Ash';$nameDb->externalNames[635]='Externí kontakt';
push_over(cb_push_obnova_jmeno($nameDb,635,1)==='Elizabeth Ash','Interni jmeno pochazi z HR.');
push_over(cb_push_obnova_jmeno($nameDb,635,2)==='Externí kontakt','Externi ID nesmi prevzit jmeno interni osoby.');
push_over(cb_push_obnova_jmeno($nameDb,999,1)==='Uživatel ID 999','Chybejici jmeno zachova dohledatelnou identitu.');
$notice=cb_push_obnova_upozorneni('Comeback IS','Elizabeth Ash','network');
push_over($notice==="Elizabeth Ash · Comeback IS\nNepodařilo se obnovit oznámení ani po třech pokusech. Prohlížeč se nedokázal spojit se serverem.",'Reprodukce serverove notifikace 972 ma strucny lidsky obsah.');
push_over(!preg_match('/permission=|HTTP|Série |635|zařízení| ms/',$notice),'Technicka diagnostika nepatri do obsahu notifikace.');
push_over(str_contains(cb_push_obnova_upozorneni('Co-Link','Test','timeout'),'nedokončila včas'),'Timeout ma lidsky popis.');
push_over(!str_contains(cb_push_obnova_upozorneni('Co-Tým','Test','browser'),'spojit se serverem'),'Neznama pricina nesmi tvrdit sitovy vypadek.');
foreach(['is','co_link'] as $app){
    $authDb=new PushObnovaDb();
    $authDb->devices[70]=['id'=>70,'id_user'=>7,'aktivni'=>1,'overeni_stav'=>'potvrzena','overeni_klic'=>str_repeat('k',32),'endpoint_hash'=>str_repeat('A',64)];
    $before=$authDb->devices;
    $old=['id'=>42,'aplikace'=>$app,'id_zarizeni'=>70,'id_user'=>7,'user_typ'=>1,'endpoint'=>'https://fcm.googleapis.com/old','klic_public'=>'old','klic_auth'=>'old','stav'=>'aktivni'];
    $authDb->subscriptions[42]=$old;
    $authDb->results[]=['app'=>$app,'user'=>7,'device'=>70,'sub'=>42,'udalost'=>'push_selhal','duvod'=>'HTTP 410; Gone'];
    $state=cb_push_obnova_vyrid($authDb,$app,7,70,['action'=>'check','endpoint'=>$old['endpoint'],'permission'=>'granted']);
    push_over($state['renew']&&$state['base']===42,'Odmítnutý současný odběr musí vyžadovat obnovu.');
    $new=['action'=>'save','base'=>42,'permission'=>'granted','endpoint'=>'https://jmt17.google.com/fcm/send/test-obnoveneho-odberu','keys'=>['p256dh'=>rtrim(strtr(base64_encode(str_repeat('p',65)),'+/','-_'),'='),'auth'=>rtrim(strtr(base64_encode(str_repeat('a',16)),'+/','-_'),'=')]];
    cb_push_obnova_validace($new);
    push_over(true,'Odběr Google služby vracený Chromiem musí projít kontrolou.');
    // Povolení konkrétního poskytovatele nesmí otevřít jiné adresy Googlu, podvržený host ani interní síť.
    foreach(['https://jmt17.google.com.evil.invalid/fcm/send/test','https://evil.jmt17.google.com/fcm/send/test','https://google.com/fcm/send/test',
        'https://jmt17.google.com/log','http://jmt17.google.com/fcm/send/test','https://jmt17.google.com:8443/fcm/send/test','https://jmt17.google.com@127.0.0.1/fcm/send/test'] as $url){
        $bad=$new;$bad['endpoint']=$url;
        try{cb_push_obnova_validace($bad);push_over(false,'Nepovolená URL nesmí projít.');}catch(DomainException $e){push_over(true,'Nepovolená URL byla odmítnuta.');}
    }
    $same=$new;$same['endpoint']=$old['endpoint'];
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$same);push_over(false,'Odmítnutý endpoint nelze potvrdit jako obnovený.');}catch(DomainException $e){push_over($e->getCode()===409,'Odmítnutý endpoint musí nejprve obnovit prohlížeč.');}
    $denied=$new;$denied['permission']='denied';
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$denied);push_over(false,'Zakázaná oznámení nesmí vytvořit odběr.');}catch(DomainException $e){push_over(count($authDb->subscriptions)===1,'Zakázání zachová původní odběr.');}
    $done=cb_push_obnova_vyrid($authDb,$app,7,70,$new);
    push_over($done['saved']&&$done['base']!==42,'Obnova musí uložit novou verzi.');
    push_over($authDb->devices===$before,'Obnova nesmí změnit jediný údaj registrace telefonu.');
    push_over($authDb->subscriptions[42]['stav']==='nahrazeny','Původní odběr musí zůstat v historii.');
    $new['base']=$done['base'];
    $again=cb_push_obnova_vyrid($authDb,$app,7,70,$new);
    push_over($again['base']===$done['base']&&count($authDb->subscriptions)===2,'Opakování stejného uložení nesmí duplikovat odběr.');
    // Pozdní 410 původní verze nesmí zneplatnit nový odběr.
    push_over(!cb_push_obnova_vyrid($authDb,$app,7,70,['endpoint'=>$new['endpoint'],'permission'=>'granted'])['renew'],'Chyba starého odběru nesmí vyvolat obnovu nového.');
    $stale=$new;$stale['base']=42;
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$stale);push_over(false,'Staré okno nesmí přepsat nový odběr.');}catch(DomainException $e){push_over($e->getCode()===409,'Souběh vyžaduje nové načtení.');}
    $authDb->subscriptions[999]=array_replace($old,['id'=>999,'id_zarizeni'=>71,'id_user'=>8,'endpoint'=>$new['endpoint']]);
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$new);push_over(false,'Cizí odběr nelze převzít.');}catch(DomainException $e){push_over(true,'Kolize byla odmítnuta.');}
    unset($authDb->subscriptions[999]);
    $bad=$new;$bad['endpoint']='https://127.0.0.1/internal';
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$bad);push_over(false,'Interní URL nelze uložit.');}catch(DomainException $e){push_over(true,'Interní URL byla odmítnuta.');}
    // Podpis v3 zůstane platný po výměně odběru, včetně neměnného původního endpoint hash.
    $expiry=time()+3600;$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]='v3.70.'.$expiry.'.'.hash_hmac('sha256','7|70|'.$expiry,str_repeat('k',32));
    push_over(cb_duveryhodne_zarizeni_cookie_id($authDb,7)===70,'Telefon musí být stále rozpoznaný stejnou cookie.');
    push_over(cb_duveryhodne_zarizeni_cookie_id($authDb,8)===0,'Cizí účet nesmí použít stejnou registraci.');
    $_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]=auth_test_cookie(7,70);
    push_over(cb_duveryhodne_zarizeni_cookie_id($authDb,7)===70,'Také původní podepsaná cookie v2 musí po obnově zůstat platná.');
    // Výpadek povinné historie vrátí výměnu odběru v transakci zpět, registraci se vůbec nesahá.
    $snapshot=$authDb->subscriptions;$authDb->auditFail=true;$later=$new;$later['endpoint']='https://fcm.googleapis.com/later';
    $authDb->begin_transaction();
    try{cb_push_obnova_vyrid($authDb,$app,7,70,$later);push_over(false,'Výpadek historie nesmí vydat úspěch.');}catch(RuntimeException $e){$authDb->rollback();}
    $authDb->auditFail=false;
    push_over($authDb->subscriptions===$snapshot&&$authDb->devices===$before,'Rollback zachová starý odběr i identitu telefonu.');
    $diagnostic=['permission'=>'default','diagnostic'=>['source'=>'page','notification'=>'default','permission_api'=>'granted',
        'push_permission'=>'granted','scope'=>'/?t=secret-token','subscription'=>true,'frame'=>false]];
    cb_push_obnova_prostredi($authDb,$app,7,70,$diagnostic);
    $event=end($authDb->history);$count=count($authDb->history);
    push_over($event['udalost']==='opravneni_prostredi'&&str_contains($event['duvod'],'permission_api=granted'),'Diagnostika rozliší hodnoty jednotlivých API.');
    push_over(!str_contains($event['duvod'],'secret-token'),'Diagnostika neukládá soukromé URL.');
    cb_push_obnova_prostredi($authDb,$app,7,70,$diagnostic);
    push_over(count($authDb->history)===$count,'Stejné prostředí nezaplavuje historii.');
}
// Číselně shodný interní a externí účet nesmějí sdílet výsledek ani historii.
$teamDb=new PushObnovaDb();
$teamDb->subscriptions[42]=array_replace($old,['aplikace'=>'co_tym','user_typ'=>2]);
$teamDb->results[]=['app'=>'co_tym','user'=>7,'type'=>1,'device'=>70,'sub'=>42,'udalost'=>'push_selhal','duvod'=>'HTTP 410; Gone'];
$check=['action'=>'check','endpoint'=>$old['endpoint'],'permission'=>'granted'];
push_over(!cb_push_obnova_vyrid($teamDb,'co_tym',7,70,$check,2)['renew'],'Chyba interního účtu se nepřenáší na externí.');
$teamDb->results[]=['app'=>'co_tym','user'=>7,'type'=>2,'device'=>70,'sub'=>42,'udalost'=>'push_selhal','duvod'=>'HTTP 410; Gone'];
push_over(cb_push_obnova_vyrid($teamDb,'co_tym',7,70,$check,2)['renew'],'Vlastní odmítnutý externí odběr se automaticky obnoví.');
$new['base']=42;
$updated=cb_push_obnova_vyrid($teamDb,'co_tym',7,70,$new,2);
push_over($updated['saved']&&$teamDb->subscriptions[$updated['base']]['user_typ']===2,'Nová verze zachová typ externího účtu.');

// Stejný existující odběr přejde z vypršelého PC na jeho nové připojení a historie obou zůstane čitelná.
$linkDb=new PushObnovaDb();
$linkDb->linkConnections=[70=>['user'=>7,'profile'=>'Edge-1','revoked'=>false,'expired'=>false],
    71=>['user'=>7,'profile'=>'Edge-1','revoked'=>false,'expired'=>true]];
$save=array_replace($new,['base'=>0,'endpoint'=>'https://wns2-ln2p.notify.windows.com/test-obnovy']);
$linkDb->subscriptions[42]=array_replace($old,['id_zarizeni'=>71,'aplikace'=>'co_link','endpoint'=>$save['endpoint'],
    'klic_public'=>base64_encode(str_repeat('p',65)),'klic_auth'=>base64_encode(str_repeat('a',16))]);
$linkDb->devices[70]=['id'=>70,'id_user'=>7,'aktivni'=>1,'overeni_stav'=>'potvrzena'];
$links=$linkDb->linkConnections;$subscriptions=$linkDb->subscriptions;$registrations=$linkDb->devices;
$check=array_replace($check,['endpoint'=>$save['endpoint']]);
$state=cb_push_obnova_vyrid($linkDb,'co_link',7,70,$check);
push_over($state['base']===0 && $state['enabled'] && !$state['renew'],'Platný odběr téhož profilu stačí automaticky připojit.');
push_over(cb_push_obnova_vyrid($linkDb,'co_link',7,70,array_replace($check,['endpoint'=>'']))['enabled'],'Dřívější vlastní odběr umožní obnovu i po jeho ztrátě v prohlížeči.');
$linkDb->results[]=['app'=>'co_link','user'=>7,'device'=>71,'sub'=>42,'udalost'=>'push_selhal','duvod'=>'HTTP 410; Gone'];
push_over(cb_push_obnova_vyrid($linkDb,'co_link',7,70,$check)['renew'],'Známý 410 vyžaduje nový odběr i po vypršení připojení.');
try{cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save);push_over(false,'Endpoint s 410 nelze převzít.');}
catch(DomainException $e){push_over($e->getCode()===409 && $linkDb->subscriptions===$subscriptions,'Známý 410 se omylem neuloží jako platný.');}
$linkDb->results=[];

// Profil a vlastnictví dokládají serverové záznamy, samotná klientská data nestačí.
foreach ([['profile'=>'jiný'],['profile'=>null],['user'=>8],['revoked'=>true],['expired'=>false]] as $other) {
    $linkDb->linkConnections[71]=array_replace($links[71],$other);
    push_over(!cb_push_obnova_vyrid($linkDb,'co_link',7,70,$check)['enabled'],'Cizí, odvolané nebo dosud platné připojení nedokládá návaznost.');
    try{cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save);push_over(false,'Neověřený původ nesmí převzít odběr.');}
    catch(DomainException $e){push_over($linkDb->subscriptions===$subscriptions,'Kolize nesmí změnit žádný odběr.');}
}
$linkDb->linkConnections=$links;
$linkDb->subscriptions[43]=array_replace($subscriptions[42],['id'=>43,'id_zarizeni'=>72,'id_user'=>8]);
try{cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save);push_over(false,'Vedle vlastního odběru nesmí převzít cizí kolizi.');}
catch(DomainException $e){push_over($linkDb->subscriptions[42]===$subscriptions[42] && count($linkDb->subscriptions)===2,'Kontrolují se všechny kolize před zápisem.');}
$linkDb->subscriptions=$subscriptions;
$wrongKeys=$save;$wrongKeys['keys']['auth']=base64_encode(str_repeat('x',16));
try{cb_push_obnova_vyrid($linkDb,'co_link',7,70,$wrongKeys);push_over(false,'Stejný profil nesmí převzít endpoint s cizími klíči.');}
catch(DomainException $e){push_over($linkDb->subscriptions===$subscriptions,'Neshoda klíčů zachová původní odběr.');}

$linkDb->failEvent='push_odber_preveden';$linkDb->begin_transaction();
try{cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save);push_over(false,'Výpadek historie nesmí dokončit převod.');}
catch(RuntimeException $e){if($e->getMessage()!=='Fiktivní výpadek při převodu.')throw $e;$linkDb->rollback();}
push_over($linkDb->subscriptions===$subscriptions,'Rollback vrátí uzavření staré verze i vznik nové.');
$linkDb->failEvent=null;$linkDb->begin_transaction();
$transferred=cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save);
$linkDb->commit();
$fresh=$linkDb->subscriptions[$transferred['base']];$event=end($linkDb->history);
push_over($fresh['endpoint']===$save['endpoint'] && $fresh['id_zarizeni']===70 && $fresh['id_user']===7,'Nové připojení přijme původní platný odběr.');
push_over($linkDb->subscriptions[42]['stav']==='nahrazeny' && $event['udalost']==='push_odber_preveden' && $event['vazba']===42,'Historie původní verze obsahuje převod.');
push_over($linkDb->devices===$registrations && $linkDb->linkConnections===$links,'Převod zachová PC připojení i registrace.');
$save['base']=$transferred['base'];
push_over(cb_push_obnova_vyrid($linkDb,'co_link',7,70,$save)['base']===$transferred['base'] && count($linkDb->subscriptions)===2,'Opakování převodu nevytvoří další verzi.');

// Hlášení se doplňuje po pokusech, odolává opakování a nikdy nepřebírá účet ani adresu z dat klienta.
$diagnosticDb=new PushObnovaDb();
$PROSTREDI='LOCAL';
$report=['action'=>'report','cycle'=>str_repeat('a',24),'id_user'=>999,'outcome'=>'stopped','diagnostic'=>['permission'=>'granted',
    'source'=>'page','subscription'=>true,'scope'=>'https://example.invalid/internal-secret'],'attempts'=>[
        ['attempt'=>1,'phase'=>'check','reason'=>'timeout','ms'=>15001,'status'=>0,'at'=>time()*1000],
    ]];
$work=static fn()=>throw new RuntimeException('Hlášení nesmí zamknout ani zapsat odběr.');
push_over(cb_push_obnova_merit($diagnosticDb,'is',7,1,70,$report,$work)['reported'],'Průběžný pokus se uloží pod ověřenou identitou.');
$report['attempts'][]=['attempt'=>2,'phase'=>'save','reason'=>'http','ms'=>1400,'status'=>503];
$report['attempts'][]=['attempt'=>3,'phase'=>'save','reason'=>'ok','ms'=>240,'status'=>200];
$report['outcome']='recovered';
cb_push_obnova_merit($diagnosticDb,'is',7,1,70,$report,$work);
cb_push_obnova_merit($diagnosticDb,'is',7,1,70,$report,$work);
push_over(count($diagnosticDb->history)===3 && array_column($diagnosticDb->history,'novy')===['selhalo','selhalo','obnoven'],'Pozdější výsledek doplní jen dosud chybějící pokusy.');
$first=$diagnosticDb->history[0];
push_over($first['user']===7&&$first['zarizeni']===70&&str_contains($first['duvod'],'15001 ms')&&!str_contains($first['duvod'],'internal-secret'),'Historie zachová časy a fáze, účet a soukromá adresa se nepřebírají z klienta.');
$invalid=$report;$invalid['attempts'][0]['reason']='https://example.invalid/private';
try {cb_push_obnova_merit($diagnosticDb,'is',7,1,70,$invalid,$work);push_over(false,'Libovolný důvod nesmí do provozní evidence.');}
catch(DomainException $e){push_over(count($diagnosticDb->history)===3,'Nedůvěryhodné údaje se odmítnou bez zápisu.');}
$GLOBALS['cb_push_session_ms']=77;
$result=cb_push_obnova_merit($diagnosticDb,'is',7,1,70,['action'=>'check','attempt'=>2,'cycle'=>str_repeat('b',24)],
    static fn()=>cb_push_obnova_zamknout(static fn()=>['registered'=>true]));
$event=end($diagnosticDb->history);
push_over($result['registered']&&$event['udalost']==='push_obnova_server'&&str_contains($event['duvod'],'otevření session 77 ms')
    &&str_contains($event['duvod'],'DB ověření zařízení'),'Server měří session a ověření zařízení zvlášť.');
// Běžný PC vůbec nedostane konfiguraci klienta. Oprávnění dokladu dál ověřuje skutečný endpoint.
$template=__DIR__.'/../includes/push_obnova_skript.php';
$_COOKIE=[];
$desktop=auth_test_view($template);
push_over($desktop==='','Prohlížeč bez dokladu nedostane požadavek obnovy.');
$_COOKIE[cb_duveryhodne_zarizeni_cookie_nazev()]='v3.70.'.(time()+3600).'.'.str_repeat('a',64);
$mobile=auth_test_view($template);
push_over(str_contains($mobile,'cb_push_obnova=1')&&!str_contains($mobile,str_repeat('a',64)),'Konfigurace je dostupná držiteli dokladu a jeho hodnotu nevypíše.');
echo 'OK: '.$checks." kontrol obnovy, typů účtů, verzí, souběhu a zachování registrace; bez sítě a DB.\n";
