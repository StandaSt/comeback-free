<?php
/* E-mail: účty, seznam zpráv, pracovní stavy a povolené akce včetně vazeb na Co-Tým. */
declare(strict_types=1);
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../common/lib/osoba_jmeno.php';
require_once __DIR__.'/posta.php';
require_once __DIR__.'/struktura.php';
require_once __DIR__.'/nastaveni.php';
require_once __DIR__.'/sprava.php';
require_once __DIR__.'/em_lib/em_ukoly.php';
require_once __DIR__.'/em_lib/em_ukoly_tym.php';

/** Klient dostane bezpecne vlastnosti a posledni zname pocty INBOX; jejich cteni neotevira dalsi IMAP spojeni. */
function em_stav(mysqli $db): array
{
    $person=em_osoba($db); $accounts=[];$available=em_ucty($db,$person);$counts=[];
    // Zobrazovany nazev cteme z ciselniku stejne firmy; identita a opravneni nadale pouzivaji ID uctu.
    $branchNames=[];
    if(array_filter($available,static fn($a)=>$a['typ']==='pobocka')){
        $s=$db->prepare('SELECT id_pob,nazev FROM pobocka WHERE id_firma=?');$s->bind_param('i',$person['id_firma']);$s->execute();
        foreach($s->get_result()->fetch_all(MYSQLI_ASSOC) as $branch)$branchNames[(int)$branch['id_pob']]=$branch['nazev'];
    }
    $counts=em_precteni_pocty($db,$available);
    foreach ($available as $a) {
        $unlocked=true; try { em_heslo($a); } catch (EmailChyba) { $unlocked=false; }
        $accounts[]=['id'=>(int)$a['id'],'email'=>$a['email'],'name'=>$a['typ']==='pobocka'?($branchNames[(int)$a['id_pob']]??''):'','type'=>$a['typ'],'mode'=>$a['rezim'],'unlocked'=>$unlocked,'unread'=>$unlocked?($counts[(int)$a['id']]??null):null];
    }
    return ['accounts'=>$accounts,'manager'=>$person['manager'],'attachment_limit'=>em_limit_priloh($person['manager']),
        'manage_shared'=>em_pravo(802),'shared_management'=>em_sprava_cti($db,$person),
        'owner'=>em_identita(),'preferences'=>em_nastaveni_cti($db)];
}

/** Sdilena a osobni pripojeni maji vlastni autorizovanou obsluhu bez duplicitni zapisove logiky. */
function em_pripojit(mysqli $db, array $d): void
{
    if (($d['type']??'osobni')==='shared') { em_sdilena_uloz($db,$d); return; }
    if (($d['type']??'osobni')!=='osobni') throw new EmailChyba('Neplatny typ schranky.');
    em_osobni_pripojit($db,$d);
}

/** Jednotný klíč pracovního stavu odolá přesunu, opětovnému použití UID a změně kódování názvu složky. */
function em_ref(array $a, array $d): array
{
    return [(int)$a['id'],hash('sha256',(string)$d['folder']),(int)$d['validity'],(int)$d['uid']];
}

/** Pracovní stavy se vytvářejí až výslovnou akcí, běžné čtení pošty do nich nezapisuje. */
function em_pracovni_stav(mysqli $db, array $a, array $d): array
{
    [$id,$hash,$v,$uid]=em_ref($a,$d);
    $s=$db->prepare('SELECT e.*,' . cb_osoba_jmeno_sql('o.id_person') . ' jmeno,(zamek_do>NOW()) zamceno FROM email_stav e
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' o ON o.id_person=e.resitel
        WHERE ucet=? AND slozka_hash=? AND uidvalidity=? AND uid=?');
    $s->bind_param('isii',$id,$hash,$v,$uid); $s->execute();
    $state=$s->get_result()->fetch_assoc()?:['stav'=>'nove','verze'=>0,'resitel'=>null,'jmeno'=>'','zamceno'=>0];
    $state['ukol']=em_ukoly_stav($db,$a,$d);
    $state['ukoly_dostupne']=em_ukoly_dostupne($db,$a,(int)($_SESSION['cb_user']['id_user']??0));
    $state['akce']=em_pracovni_akce($state,$a['typ']==='osobni',(int)($_SESSION['cb_user']['id_user']??0));
    return $state;
}

/** Nabidka ovladani neprovadi zadny zapis; cizi platny zamek a hotovy stav respektuje i v osobni poste. */
function em_pracovni_akce(array $state,bool $personal,int $user): array
{
    $locked=$state['stav']==='resi'&&!empty($state['zamceno'])&&(int)$state['resitel']!==$user;
    $task=$state['ukol']??null;
    if($task){
        $allowed=$task['akce']??[];$names=trim((string)($allowed['cekajici']??''));
        $text='Zpráva patří k úkolu č. '.(int)$task['id'];
        if($task['stav']==='uzavreno')$text.='. Úkol je uzavřený.';
        elseif($names!=='')$text.=' a čeká se na akci uživatele: '.$names.'.';
        else $text.='. Kdo má pokračovat, zjistíte v Co-Týmu u tohoto úkolu.';
        return ['claim'=>!$locked&&!in_array($state['stav'],['odpovezeno','vyrizeno'],true)&&!empty($allowed['claim']),'done'=>!empty($allowed['done']),'release'=>false,'release_popis'=>$text,'task_assign'=>false,'task_open'=>!empty($allowed['task_open'])];
    }
    return ['claim'=>!$personal&&!$locked&&!in_array($state['stav'],['odpovezeno','vyrizeno'],true)&&!($state['stav']==='resi'&&!empty($state['zamceno'])&&(int)$state['resitel']===$user),
        'done'=>!$locked&&$state['stav']!=='vyrizeno','release'=>!$locked&&$state['stav']!=='nove','release_popis'=>'Vrátí zprávu mezi nevyřízené, abyste se k ní mohli znovu vrátit.',
        'task_assign'=>!$personal&&!$locked&&!empty($state['ukoly_dostupne']),'task_open'=>false];
}

/** Zámek se obnovuje pouze vlastníkem; cizí rozpracovanou odpověď nelze převzít tichým zápisem. */
function em_prevzit(mysqli $db, array $a, array $d, string $action, bool $answered=false): array
{
    [$id,$hash,$v,$uid]=em_ref($a,$d); $user=(int)$_SESSION['cb_user']['id_user'];
    // Propojene zadani ma vlastni prijeti a kontrolu vysledku; kratky zamek odpovedi zustava e-mailu.
    $linked=em_ukoly_stav($db,$a,$d);
    if($linked&&in_array($action,['done','claim','release'],true)){
        if($action==='release')throw new EmailValidace('Zpráva patří k úkolu č. '.(int)$linked['id'].'. Vrácení práce se řeší v Co-Týmu u tohoto úkolu.','task_workflow');
        if(uk_tym_schema($db)){
            em_ukoly_tym_akce($db,$user,(int)$linked['id'],$action);
            if($action==='done')return em_pracovni_stav($db,$a,$d);
        }else{
        $task=uk_ukol_nacist($db,(int)$linked['id']);
        if($action==='done'){
            require_once __DIR__.'/../ukoly/uk_lib/uk_hotovo.php';
            uk_hotovo($db,$user,['id'=>(int)$task['id'],'verze'=>(int)$task['verze'],'duvod'=>'Vyřešeno přímo v E-mailu.']);
            return em_pracovni_stav($db,$a,$d);
        }
        if((int)$task['resitel']!==$user){
            require_once __DIR__.'/../ukoly/uk_lib/uk_prijeti.php';
            uk_prijeti($db,$user,['id'=>(int)$task['id'],'verze'=>(int)$task['verze']]);
        }
        }
    }
    $db->begin_transaction();
    try {
        $path=(string)$d['folder'];
        $s=$db->prepare('INSERT IGNORE INTO email_stav(ucet,slozka_hash,slozka,uidvalidity,uid) VALUES(?,?,?,?,?)'); $s->bind_param('issii',$id,$hash,$path,$v,$uid); $s->execute();
        $s=$db->prepare('SELECT *,zamek_do>NOW() zamceno FROM email_stav WHERE ucet=? AND slozka_hash=? AND uidvalidity=? AND uid=? FOR UPDATE');
        $s->bind_param('isii',$id,$hash,$v,$uid); $s->execute(); $state=$s->get_result()->fetch_assoc();
        if ($state['stav']==='resi' && (int)$state['resitel']!==$user && (int)$state['zamceno']===1) throw new EmailValidace('Zprávu právě vyřizuje jiný uživatel.','message_locked');
        if ($action==='renew') {
            if ($state['stav']!=='resi' || (int)$state['resitel']!==$user) throw new EmailValidace('Zprávu již nemáte převzatou.','message_not_owned');
            $sql='UPDATE email_stav SET zamek_do=DATE_ADD(NOW(),INTERVAL 5 MINUTE) WHERE ucet=? AND slozka_hash=? AND uidvalidity=? AND uid=?';
            $s=$db->prepare($sql); $s->bind_param('isii',$id,$hash,$v,$uid);
        } else {
            if ($action==='claim' && in_array($state['stav'],['odpovezeno','vyrizeno'],true)) throw new EmailValidace('Zpráva je již vyřízená. Nejdříve ji výslovně vraťte k řešení.','message_already_done');
            $next=match($action) {'claim'=>'resi','done'=>'vyrizeno','release'=>'nove',default=>throw new EmailChyba('Neplatný pracovní stav.')};
            $s=$db->prepare('UPDATE email_stav SET stav=?,resitel=?,zamek_do=IF(?="resi",DATE_ADD(NOW(),INTERVAL 5 MINUTE),NULL),verze=verze+1,zmeneno=NOW() WHERE ucet=? AND slozka_hash=? AND uidvalidity=? AND uid=?');
            $s->bind_param('sisisii',$next,$user,$next,$id,$hash,$v,$uid);
        }
        $s->execute();
        if ($action==='claim') {
            $baseline=$answered?1:0;
            $s=$db->prepare('UPDATE email_stav SET odpovezeno_predem=? WHERE ucet=? AND slozka_hash=? AND uidvalidity=? AND uid=?');
            $s->bind_param('iisii',$baseline,$id,$hash,$v,$uid); $s->execute();
        }
        if ($action!=='renew') em_audit($db,$id,$action,(string)$d['folder'].':'.$uid);
        $db->commit(); return em_pracovni_stav($db,$a,$d);
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}

/** Hledani spojuje viditelne hlavicky pres OR, volitelne telo; hodnoty se escapují jako IMAP retezec, nikoli prikaz. */
function em_hledani_dotaz(Webklex\PHPIMAP\Query\WhereQuery $q, array $d): void
{
    $search=mb_substr(trim((string)($d['search']??'')),0,200);
    if($search==='') return;
    if(preg_match('/[\x00-\x1f\x7f]/',$search)) throw new EmailChyba('Hledaný text nesmí obsahovat řídicí znaky.');
    // Knihovna hodnoty obali uvozovkami, ale sama neescapuje jejich obsah.
    $search=str_replace(['\\','"'],['\\\\','\\"'],$search);
    $fields=['SUBJECT','FROM','TO','CC'];if(!empty($d['body']))$fields[]='BODY';
    foreach($fields as $i=>$field) {if($i<count($fields)-1)$q->orWhere();$q->where($field,$search);}
}

/** SORT vraci jen identifikatory podle data; hlavicky a prilohy dostane az konkretni stranka. */
function em_serazene_uid(Webklex\PHPIMAP\Client $client, Webklex\PHPIMAP\Query\WhereQuery $q): Illuminate\Support\Collection
{
    $response=$client->getConnection()->requestAndResponse('UID SORT',['(REVERSE DATE)','UTF-8',$q->generate_query()])->validate();
    foreach($response->data() as $line) {
        if(is_array($line) && ($line[0]??'')==='SORT') return new Illuminate\Support\Collection(array_map('intval',array_slice($line,1)));
    }
    throw new EmailChyba('Poštovní server neposkytl seřazený seznam zpráv.');
}

/** Vyber radku nesmi zmenit prikaz IMAP a nikdy nepovoli vice nez 50 UID v jednom pozadavku. */
function em_vybrane_uid(string $value): array
{
    if(strlen($value)>600 || !preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$value))throw new EmailChyba('Neplatný výběr zpráv.');
    $uids=array_values(array_unique(array_map('intval',explode(',',$value))));
    if(count($uids)>50 || max($uids)>4294967295)throw new EmailChyba('Neplatný počet zpráv.');return $uids;
}

/** Obnovi jen priznaky a vyrizovani; zmizele UID vrati oddelene bez chyby a bez stahovani hlavicek nebo priloh. */
function em_stavy_viditelnych(mysqli $db, Webklex\PHPIMAP\Client $client, array $a, array $d, ?string &$phase=null): array
{
    $phase='row_status_folder';
    $uids=em_vybrane_uid((string)($d['uids']??''));$path=(string)($d['folder']??'INBOX');$folder=em_slozka($client,$path);$status=$folder->examine();
    $validity=(int)($status['uidvalidity']??0);if($validity<1 || $validity!==(int)($d['validity']??0))throw new EmailChyba('Složka se změnila. Obnovte přehled.');
    $phase='row_status_flags';$flags=em_priznaky_uid($client,$uids);$rows=[];$missing=[];
    $phase='row_status_work';$readMap=$flags && $a['typ']!=='osobni'?em_precteni_mapa($db,$a,$folder,$validity):null;
    foreach($uids as $uid) {
        if(!array_key_exists($uid,$flags)){$missing[]=$uid;continue;}$values=array_map(static fn($flag)=>strtolower(ltrim((string)$flag,'\\')),(array)$flags[$uid]);
        $ref=['account'=>(int)$a['id'],'folder'=>$path,'validity'=>$validity,'uid'=>$uid];
        $rows[]=$ref+['seen'=>$readMap!==null?!empty($readMap[$uid]):in_array('seen',$values,true),'answered'=>in_array('answered',$values,true),'forwarded'=>in_array('$forwarded',$values,true),'flagged'=>in_array('flagged',$values,true),'work'=>em_pracovni_stav($db,$a,$ref)];
    }
    return ['rows'=>$rows,'missing'=>$missing,'uidnext'=>(int)($status['uidnext']??0)];
}

/** Načte stránku vybrané složky jednoho ověřeného účtu včetně stavů a počtu příloh. */
function em_seznam(mysqli $db, array $a, array $d): array
{
    $paged=!empty($d['paged']);
    $limit=(int)($d['limit']??50);if(!in_array($limit,[25,50,100],true))$limit=50;
    $page=max(1,min($paged?100000:100,(int)($d['page']??1))); $rows=[]; $total=0; $errors=[];$errorDetails=[];$snapshot=[];
    $client=null; $phase='pripojeni';
    try {
        $client=em_imap($a); $phase='slozka'; $path=(string)($d['folder']??'INBOX'); $folder=em_slozka($client,$path);
        $phase='identita_slozky';
        $diagStart=cb_diag_clock();
        try {$status=$folder->examine();$validity=(int)($status['uidvalidity']??0);}
        finally {cb_diag_span('imap_examine',$diagStart);}
        if ($validity<1) throw new EmailChyba('Server neposkytl identitu složky.');
        if($paged && !empty($d['snapshot_validity']) && (int)$d['snapshot_validity']!==$validity) throw new EmailChyba('Složka se změnila. Obnovte přehled.');
        $phase='dotaz'; $q=$folder->query()->leaveUnread()->fetchBody(false)->setFetchOrderDesc()->all()->whereUndeleted();
        $readMap=$a['typ']!=='osobni'?em_precteni_mapa($db,$a,$folder,$validity):null;
        if (!empty($d['unseen']) && $readMap===null) $q->whereUnseen();
        if($paged && (int)($d['max_uid']??0)>0)$q->where('CUSTOM UID 1:'.(int)$d['max_uid']);
        em_hledani_dotaz($q,$d);
        // Stejna mnozina UID poskytne pocet i hlavicky stranky; get() by provedlo druhy SEARCH.
        $phase='hledani';$diagStart=cb_diag_clock();
        try {$found=$paged?em_serazene_uid($client,$q):$q->search();} finally {cb_diag_span('imap_search',$diagStart);}
        // Osobní filtr musí předcházet stránkování.
        if (!empty($d['unseen']) && $readMap!==null) $found=$found->filter(static fn($uid)=>empty($readMap[(int)$uid]))->values();
        if($paged) {
            $q->setFetchOrderAsc();
            $snapshot=['validity'=>$validity,'max_uid'=>array_key_exists('max_uid',$d)?(int)$d['max_uid']:(int)($status['uidnext']??0)-1];
            if($snapshot['max_uid']<1)$snapshot['max_uid']=$found->count()?max($found->all()):0;
        }
        $total=$found->count();$phase='hlavicky';
        // Knihovne nesmime poslat prazdny vyrez UID na strane za poslednim vysledkem (sestavila by neplatny FETCH).
        $offset=($page-1)*$limit;
        $diagStart=cb_diag_clock();
        try {$list=$total>$offset?$q->limit($limit,$page)->curate_messages($found):[];}
        finally {cb_diag_span('imap_headers',$diagStart);}
        $counts=[];$uids=[];
        foreach($list as $message)$uids[]=(int)$message->uid;
        // Jeden FETCH pro celou stranku necte tela ani data priloh a nemeni IMAP Seen.
        if($uids){
            $diagStart=cb_diag_clock();
            try {
                $response=$client->getConnection()->fetch(['BODYSTRUCTURE'],$uids,null,Webklex\PHPIMAP\IMAP::ST_UID)->validate();
                $counts=em_struktura_pocty(implode('',$response->getResponse()));
            } catch(Throwable $e) {error_log('EMAIL_ATTACHMENT_COUNT account='.(int)$a['id'].' class='.get_class($e).' at='.basename($e->getFile()).':'.$e->getLine());}
            finally {cb_diag_span('imap_bodystructure',$diagStart);}
        }
        foreach ($list as $message) {
            $phase='radek_a_stav';
            $diagStart=cb_diag_clock();
            try {$row=em_radek($message,$a,$path,$validity); if($readMap!==null)$row['seen']=!empty($readMap[$row['uid']]); $row['attachment_count']=$counts[$row['uid']]??null; $row['work']=em_pracovni_stav($db,$a,$row); $rows[]=$row;}
            finally {cb_diag_span('rows_and_work_sql',$diagStart);}
        }
    } catch (Throwable $e) {
        // Chyba IMAP se předá s fází načítání i tehdy, když už jsou některé řádky dostupné.
        $failure=em_chyba_vysledek($e,['action'=>'list','phase'=>$phase,'account'=>$a['id']]);
        $errors[]=$a['email'].': '.$failure['error'];$errorDetails[]=$failure['error_detail'];
    }
    finally { if ($client) $client->disconnect(); }
    // IMAP vybira stranku od nejnovejsich UID, ale hlavicky muze vratit vzestupne; vystup proto vzdy radime podle skutecneho casu vcetne pasma.
    usort($rows,static fn($a,$b)=>((strtotime($b['date'])?:0)<=>(strtotime($a['date'])?:0))?:($paged?($a['uid']<=>$b['uid']):($b['uid']<=>$a['uid'])));
    return ['messages'=>$rows,'total'=>$total,'page'=>$page,'limit'=>$limit,'snapshot'=>$snapshot,'errors'=>$errors,'error_details'=>$errorDetails];
}
