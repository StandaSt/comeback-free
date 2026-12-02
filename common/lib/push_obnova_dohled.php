<?php
declare(strict_types=1);
/* Eviduje technicky prubeh obnovy a po trech neuspesich posle spravci strucne upozorneni se jmenem uzivatele. */
require_once __DIR__.'/zarizeni_historie.php';
require_once __DIR__.'/prohlizec_nazev.php';
require_once __DIR__.'/osoba_jmeno.php';

/** Interni a externi ID se mohou shodovat; jmeno proto cteme podle overeneho typu uctu. */
function cb_push_obnova_jmeno(mysqli $db, int $user, int $type): string
{
    $sql=$type===2?'SELECT jmeno FROM uk_externista WHERE id=?':
        'SELECT '.cb_osoba_jmeno_sql('p.id_person').' jmeno FROM hr_person p WHERE p.id_user=?';
    $stmt=cb_zarizeni_sql($db,$sql,[$user]);
    $name=trim((string)($stmt->get_result()->fetch_assoc()['jmeno']??''));
    $stmt->close();
    return $name!==''?$name:($type===2?'Externí uživatel':'Uživatel').' ID '.$user;
}

/** Notifikace vysvetli dopad pro cloveka; faze, mereni a dalsi diagnostika zustavaji v evidenci. */
function cb_push_obnova_upozorneni(string $appName, string $personName, string $reason): string
{
    $cause=match($reason){
        'network','offline'=>' Prohlížeč se nedokázal spojit se serverem.',
        'timeout'=>' Obnova se nedokončila včas.',
        'NotAllowedError'=>' Prohlížeč odmítl povolit oznámení.',
        'NotSupportedError'=>' Prohlížeč tuto obnovu nepodporuje.',
        default=>'',
    };
    return $personName.' · '.$appName."\n".'Nepodařilo se obnovit oznámení ani po třech pokusech.'.$cause;
}

/** Přijímáme pouze neprůhledné ID série, nikdy adresu odběru ani hodnoty cookie. */
function cb_push_obnova_cyklus(mixed $value): string
{
    return is_string($value) && preg_match('/\A[a-f0-9]{24}\z/D',$value) ? $value : '';
}

/** Bezpečný kontext doplní technický stav jednotlivých API a typ prostředí. */
function cb_push_obnova_kontext(mixed $diagnostic): string
{
    $d=is_array($diagnostic)?$diagnostic:[];
    $parts=['Prohlížeč='. (cb_prohlizec_aktualni()?:'nezjištěn')];
    $parts[]='zdroj='.(($d['source']??'')==='worker'?'worker':'stránka');
    foreach (['permission','notification','permission_api','push_permission'] as $name) {
        $state=$d[$name]??null;
        $parts[]=$name.'='.(in_array($state,['granted','denied','default','prompt','unsupported','unknown'],true)?$state:'unknown');
    }
    foreach (['subscription','frame','standalone'] as $name) {
        if (isset($d[$name]) && is_bool($d[$name])) $parts[]=$name.'='.(int)$d[$name];
    }
    return implode('; ',$parts);
}

/** Nedůvěryhodná data klienta omezíme na tři navazující výsledky bez libovolného textu. */
function cb_push_obnova_pokusy(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value) || count($value)<1 || count($value)>3) {
        throw new DomainException('Neplatné hlášení obnovy.');
    }
    $out=[];
    $last=count($value)-1;
    foreach ($value as $i=>$row) {
        if (!is_array($row) || ($row['attempt']??null)!==$i+1) throw new DomainException('Neplatné pořadí obnovy.');
        $phase=$row['phase']??null;
        $reason=$row['reason']??null;
        if (!in_array($phase,['lock','worker','local','bootstrap','check','unsubscribe','subscribe','save'],true)
            || !in_array($reason,['ok','scope','timeout','offline','network','invalid_response','unconfirmed','http','browser','NotAllowedError','NotSupportedError','InvalidStateError'],true)
            || ($reason==='ok' && ($i!==$last || $phase!=='save'))) {
            throw new DomainException('Neplatný výsledek obnovy.');
        }
        $ms=$row['ms']??null;
        $http=$row['status']??0;
        if (!is_int($ms) || $ms<0 || !is_int($http) || ($http!==0 && ($http<100 || $http>599))) {
            throw new DomainException('Neplatné měření obnovy.');
        }
        $at=$row['at']??null;
        $out[]=['phase'=>$phase,'reason'=>$reason,'ms'=>min($ms,3600000),'http'=>$http,
            'at'=>is_int($at)&&abs(time()-intdiv($at,1000))<=86400?intdiv($at,1000):null];
    }
    return $out;
}

/** Přijme klientský pohled i po návratu z offline. Účet a zařízení určil autorizovaný HTTP vstup. */
function cb_push_obnova_hlaseni(mysqli $db, string $app, int $user, int $type, int $device, array $data): array
{
    $cycle=cb_push_obnova_cyklus($data['cycle']??null);
    if ($cycle==='') throw new DomainException('Neplatné ID série obnovy.');
    $attempts=cb_push_obnova_pokusy($data['attempts']??null);
    $last=$attempts[array_key_last($attempts)];
    $failed=count($attempts)===3 && $last['reason']!=='ok' && ($data['outcome']??null)==='failed';
    $context=cb_push_obnova_kontext($data['diagnostic']??null);
    $prefix='Série '.$cycle.';';
    $rows=[];
    foreach ($attempts as $i=>$attempt) {
        $rows[]=sprintf('Pokus %d: %s / %s, %d ms, HTTP %s.',
            $i+1,$attempt['phase'],$attempt['reason'],$attempt['ms'],$attempt['http']?:'bez odpovědi');
        if ($attempt['at']!==null) $rows[$i].=' Čas prohlížeče: '.date('d.m.Y H:i:s',$attempt['at']).'.';
    }

    // Současné pokusy z více oken nesmějí vložit duplicitní historii ani zahlcovat správce.
    $lock='cb_push_hlaseni_'.substr(hash('sha256',"$app:$user:$type:$device"),0,40);
    $stmt=cb_zarizeni_sql($db,'SELECT GET_LOCK(?,0) AS zamceno',[$lock]);
    $locked=(int)($stmt->get_result()->fetch_assoc()['zamceno']??0)===1;
    $stmt->close();
    if (!$locked) throw new DomainException('Hlášení se právě ukládá.',409);
    try {
        $stmt=cb_zarizeni_sql($db,"SELECT COUNT(*) AS zaznamu,MIN(FLOOR(UNIX_TIMESTAMP(kdy)/1800)) AS okno FROM zarizeni_historie WHERE aplikace=? AND id_user=? AND user_typ=?
            AND id_zarizeni=? AND udalost='push_obnova_prubeh' AND duvod LIKE ?",
            [$app,$user,$type,$device,$prefix.'%']);
        $already=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        $window=(int)($already['okno']??intdiv(time(),1800));
        $logged=(int)($already['zaznamu']??0);
        if ($logged<count($attempts)) {
            $db->begin_transaction();
            try {
                foreach ($attempts as $i=>$attempt) {
                    if ($i<$logged) continue;
                    cb_zarizeni_udalost($db,$app,$user,$type,$device,'push_obnova_prubeh',
                        $prefix.' '.$rows[$i].' '.$context,null,null,(string)($i+1),$attempt['reason']==='ok'?'obnoven':'selhalo');
                }
                $db->commit();
            } catch (Throwable $error) {$db->rollback();throw $error;}
        }
        if ($failed && ($GLOBALS['PROSTREDI']??'')==='SERVER') {
            $stmt=cb_zarizeni_sql($db,"SELECT duvod FROM zarizeni_historie WHERE aplikace=? AND id_user=? AND user_typ=?
                AND id_zarizeni=? AND udalost='push_obnova_server' AND duvod LIKE ? ORDER BY id DESC LIMIT 6",
                [$app,$user,$type,$device,$prefix.'%']);
            $server=array_reverse(array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'duvod'));
            $stmt->close();
            $name=['is'=>'Comeback IS','co_link'=>'Co-Link','co_tym'=>'Co-Tým'][$app];
            $detail=$name.' | účet '.$user.' (typ '.$type.'), zařízení '.$device."\n".$prefix."\n"
                .$context."\n\n".implode("\n",$rows)."\n\n"
                .($server?implode("\n",$server):'Server nemá ke stejné sérii záznam z kontroly ani uložení.');
            require_once __DIR__.'/../notifikace/notifikace_info.php';
            $message=cb_push_obnova_upozorneni($name,cb_push_obnova_jmeno($db,$user,$type),$last['reason']);
            // Jeden alert na zařízení za půl hodiny i při opakování v různých kartách; všechny série zůstávají v historii.
            $key="push-obnova:$app:$user:$type:$device:$window";
            // Cely puvodni detail zustane dohledatelny v metadatech; obsah i push nahled jsou strucne.
            $result=cb_info_odeslat([1],'push_obnova_selhani','Obnova oznámení selhala',$message,
                ['aplikace'=>$app,'uzivatel'=>$user,'zarizeni'=>$device,'serie'=>$cycle,'diagnostika'=>$detail],null,'',
                str_replace("\n",' — ',$message),$key,false);
            if (empty($result['id_admin_info'])) throw new RuntimeException('Detail pro správce se nepodařilo uložit.');
        }
        return ['reported'=>true];
    } finally {
        cb_zarizeni_sql($db,'SELECT RELEASE_LOCK(?)',[$lock])->close();
    }
}

/** Zvlášť měří uzamčení a ověření DB řádku zařízení, před vlastním vyhodnocením odběru. */
function cb_push_obnova_zamknout(callable $work): mixed
{
    $start=hrtime(true);
    try {return $work();}
    finally {$GLOBALS['cb_push_device_lock_ms']=intdiv(hrtime(true)-$start,1000000);}
}

/** Měří bootstrap, čekání na session a dobu zpracování. Běžné rychlé kontroly historii nezaplavují. */
function cb_push_obnova_merit(mysqli $db, string $app, int $user, int $type, int $device, array $data, callable $work): array
{
    if (($data['action']??'')==='report') return cb_push_obnova_hlaseni($db,$app,$user,$type,$device,$data);
    $entered=microtime(true);
    $requestStart=(float)($_SERVER['REQUEST_TIME_FLOAT']??$entered);
    $error=null;
    try {
        return $work();
    } catch (Throwable $exception) {
        $error=$exception;
        throw $exception;
    } finally {
        $cycle=cb_push_obnova_cyklus($data['cycle']??null);
        $attempt=$data['attempt']??0;
        $total=(int)round((microtime(true)-$requestStart)*1000);
        if ($cycle!=='' && is_int($attempt) && $attempt>=1 && $attempt<=3 && ($error || $total>=1000 || $attempt>1)) {
            $phase=($data['action']??'')==='save'?'save':'check';
            $code=$error?get_class($error).' #'.(int)$error->getCode():'ok';
            $session=isset($GLOBALS['cb_push_session_ms'])?((int)$GLOBALS['cb_push_session_ms']).' ms':'neměřeno';
            $lock=isset($GLOBALS['cb_push_device_lock_ms'])?((int)$GLOBALS['cb_push_device_lock_ms']).' ms':'neměřeno';
            $text=sprintf('Série %s; pokus %d; %s; celkem %d ms; před obsluhou %d ms; otevření session %s; DB ověření zařízení %s; výsledek %s.',
                $cycle,$attempt,$phase,$total,(int)round(($entered-$requestStart)*1000),$session,$lock,$code);
            try { cb_zarizeni_udalost($db,$app,$user,$type,$device,'push_obnova_server',$text,null,null,(string)$attempt,$error?'selhalo':'kontrola'); }
            catch (Throwable $auditError) {error_log('Obnova push '.$app.' účet '.$user.' zařízení '.$device.': '.$text);}
        }
    }
}
