<?php
/* Nová evidence sedmi agend: důvěryhodné adaptéry skutečných operací a společný kontext ovládání; žádný převod starých událostí. */
declare(strict_types=1);
require_once __DIR__.'/cinnost.php';
require_once __DIR__.'/../db/db_cinnost_napojeni.php';

/** Stabilní vazby existujících ID modulů; názvy pro uživatele se čtou výhradně z cis_moduly. */
function cb_cinnost_agendy(): array
{
    return ['administrace'=>1,'provoz'=>2,'hr'=>3,'smeny'=>4,'ukoly'=>5,'helpdesk'=>6,'co_link'=>7,'email'=>8];
}

/** Zapnutí až po ručním doplnění katalogu je viditelné v přehledu; samotný include neprovádí SQL. */
function cb_cinnost_napojeni_pripraveno(): bool
{
    static $ready=null;
    return $ready??=cb_cinnost_db_jeden(db(),"SELECT id_akce FROM cis_cinnost_akce WHERE id_akce=60001 AND kod='ovladani_upraveno' AND aktivni=1",[])!==null;
}

/** Adaptér přijímá jen serverem sestavené parametry. Po aktivaci chyby zápisu propaguje do volající transakce. */
function cb_cinnost_napojeni_zapsat(string $module,int $action,array $params=[]): ?array
{
    if (!isset(cb_cinnost_agendy()[$module])) throw new InvalidArgumentException('Neznámá agenda.');
    if (!cb_cinnost_napojeni_pripraveno()) return null;
    return cb_cinnost_zapsat_overene($module,$action,$params);
}

/** Ověřená stránka se dohledává stabilním kódem; neznámá stránka se nevydává za přehled. */
function cb_cinnost_napojeni_stranky(string $module): array
{
    static $pages=[];
    return $pages[$module]??=cb_cinnost_db_stranky_modulu(db(),$module);
}

/** Spojení živé serverové operace se společnou evidencí nepřebírá staré hodnoty, popisy, POST ani obsah zpráv. */
function cb_cinnost_napojeni_operace(string $module,int $action,int $targetType=14,int $target=0,array $links=[]): void
{
    if (empty($_SESSION['login_ok']) || (int)($_SESSION['cb_user']['id_user']??0)<1) return;
    $params=[];
    if ($target>0) $params=['id_cil_typ'=>$targetType,'cil_id'=>$target];
    foreach (['id_person','id_pob'] as $key) if ((int)($links[$key]??0)>0) $params[$key]=(int)$links[$key];
    if (isset($links['uspech'])&&!$links['uspech']) $params['id_stav']=CbCinnostStav::NEUSPECH;
    cb_cinnost_napojeni_zapsat($module,$action,$params);
}

/** Jen výslovně označené PHP volání potvrzené operace; pole z původního HTTP loggeru sem nesmí projít. */
function cb_cinnost_napojeni_server_payload(array $payload): void
{
    if (($payload['cinnost_server']??false)!==true) return;
    $module=(string)($payload['modul']??'');$object=(string)($payload['objekt']??'');
    if (!in_array($module,['administrace','provoz','smeny'],true)) return;
    $id=(int)($payload['id_objektu']??0);$links=['uspech'=>(int)($payload['vysledek']??1)===1];
    $context=is_array($payload['detail']??null)?$payload['detail']:[];
    foreach (['id_person','id_pob'] as $key) if ((int)($context[$key]??0)>0) $links[$key]=(int)$context[$key];
    if ($module==='administrace') $action=match($object){'cis_prava'=>10002,'prava_global'=>10003,'prava_vyjimky'=>10004,'firma'=>10005,default=>10001};
    elseif ($module==='provoz') $action=in_array((int)($payload['id_user_akce_typ']??0),[15,16],true)?20004:20001;
    else $action=match($context['udalost']??''){
        'zverejneno'=>40002,'nastaveni_planovani'=>40003,'zamek_ziskan'=>40004,'zamek_uvolnen','zamek_odchod'=>40005,
        'zalozen'=>40006,'obnovena_sablona'=>40007,'otevreny_upravy'=>40008,'zmenena_smena'=>40009,'pridana_smena'=>40010,
        'odebrana_smena'=>40011,'pridany_slot'=>40012,'odebrany_slot'=>40013,'pozadavky_ulozeny'=>40014,
        'ulozen_tyden'=>40015,'vytvorena'=>40016,'prejmenovana'=>40017,'definitivni'=>40018,
        'uzaverka_ulozena'=>40019,'vzhled_ulozen'=>40020,default=>40001};
    $type=$object==='pobocka'?16:14;
    if($object==='pobocka'&&$id>0)$links['id_pob']=$id;
    cb_cinnost_napojeni_operace($module,$action,$type,$id,$links);
}

/** Konfigurace klienta pochází z existující relace a katalogu; Helpdesk a Co-Link mají vlastní adaptéry. */
function cb_cinnost_napojeni_konfigurace(): array
{
    if (empty($_SESSION['login_ok'])||!cb_cinnost_napojeni_pripraveno()) return [];
    $modules=[];
    foreach (array_keys(cb_cinnost_agendy()) as $module) {
        if (in_array($module,['helpdesk','co_link'],true)||!cb_modul_ma_pristup($module)) continue;
        $pages=cb_cinnost_napojeni_stranky($module);
        if (!$pages) continue;
        $modules[$module]=['stranky'=>$pages,'url'=>cb_root_url('index.php?cinnost_modul='.rawurlencode($module))];
    }
    return ['owner'=>(int)($_SESSION['cb_id_login']??0).':'.(int)$_SESSION['cb_user']['id_user'],'moduly'=>$modules];
}

/** Ovládání nikdy nepotvrzuje uložení; nepřebírá hodnoty polí, cíle, identitu, firmu ani stav. */
function cb_cinnost_napojeni_klient(string $module,array $event): array
{
    if (array_diff(array_keys($event),['id_akce','parametry'])!==[]||!is_int($event['id_akce']??null)||!is_array($event['parametry']??null)) throw new InvalidArgumentException('Neplatná událost.');
    $action=$event['id_akce'];$p=$event['parametry'];
    if (!in_array($action,[1,2,6,11,18,19,60001,60002],true)||array_diff(array_keys($p),['id_stranka','udalost_uuid'])!==[]) throw new InvalidArgumentException('Nepovolená činnost ovládání.');
    if (!is_int($p['id_stranka']??null)||!in_array($p['id_stranka'],cb_cinnost_napojeni_stranky($module),true)) throw new InvalidArgumentException('Stránka nepatří do agendy.');
    if (!is_string($p['udalost_uuid']??null)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di',$p['udalost_uuid'])) throw new InvalidArgumentException('Neplatné ID události.');
    return ['id_akce'=>$action,'parametry'=>$p+['id_puvod'=>CbCinnostPuvod::PROHLIZEC]];
}

/** Samostatný vstup ověřuje modul, vlastníka fronty, CSRF a celou dávku před prvním zápisem. */
function cb_cinnost_napojeni_prijem(string $module): void
{
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if (empty($_SESSION['login_ok'])) {http_response_code(401);echo '{"ok":false}';return;}
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {http_response_code(405);echo '{"ok":false}';return;}
    cb_crf_vyzaduj();
    try {
        if (!isset(cb_cinnost_agendy()[$module])||in_array($module,['helpdesk','co_link'],true)||!cb_modul_ma_pristup($module)) {http_response_code(403);echo '{"ok":false}';return;}
        if (!cb_cinnost_napojeni_pripraveno()) {http_response_code(503);echo '{"ok":false}';return;}
        $raw=file_get_contents('php://input',false,null,0,48001);
        if (!is_string($raw)||strlen($raw)>48000) throw new InvalidArgumentException('Příliš velká dávka.');
        $body=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if (!is_array($body)||array_diff(array_keys($body),['owner','events'])!==[]) throw new InvalidArgumentException('Neplatná obálka.');
        $owner=(int)($_SESSION['cb_id_login']??0).':'.(int)$_SESSION['cb_user']['id_user'];
        if (($body['owner']??null)!==$owner) {http_response_code(403);echo '{"ok":false}';return;}
        $events=$body['events']??null;
        if (!is_array($events)||!array_is_list($events)||count($events)<1||count($events)>20) throw new InvalidArgumentException('Neplatná dávka.');
        $items=array_map(static fn($e)=>is_array($e)?cb_cinnost_napojeni_klient($module,$e):throw new InvalidArgumentException('Neplatná událost.'),$events);
        $minute=intdiv(time(),60);$limit=&$_SESSION['cb_cinnost_limit'];
        if (!is_array($limit)||($limit['minuta']??null)!==$minute||($limit['owner']??null)!==$owner) $limit=['minuta'=>$minute,'owner'=>$owner,'pocet'=>0];
        if ($limit['pocet']+count($items)>300) {http_response_code(429);echo '{"ok":false}';return;}
        $db=db();$db->begin_transaction();$accepted=[];
        try {foreach ($items as $item){cb_cinnost_napojeni_zapsat($module,$item['id_akce'],$item['parametry']);$accepted[]=$item['parametry']['udalost_uuid'];}$db->commit();}
        catch(Throwable $e){$db->rollback();throw $e;}
        $limit['pocet']+=count($items);echo json_encode(['ok'=>true,'accepted'=>$accepted],JSON_THROW_ON_ERROR);
    }catch(InvalidArgumentException|JsonException $e){http_response_code(400);echo '{"ok":false}';}
    catch(Throwable $e){error_log('Nová činnost: příjem selhal, kód '.(int)$e->getCode());http_response_code(503);echo '{"ok":false}';}
}
