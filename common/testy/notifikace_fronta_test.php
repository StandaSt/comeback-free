<?php
declare(strict_types=1);
/* Ověří jednotnou frontu a upozornění správce po selhání obnovy s atrapou poskytovatele bez sítě. */
namespace Minishlink\WebPush {
    class Subscription
    {
        public static function create(array $data): array { return $data; }
    }
    class WebPush
    {
        public static array $calls = [];
        public static ?int $status = 410;
        public function __construct(array $auth) {}
        public function sendOneNotification(array $sub, string $payload, array $options): object
        {
            self::$calls[] = [$sub,$payload,$options];
            return new class {
                public function isSuccess(): bool { return WebPush::$status === 201; }
                public function getReason(): string { return 'Odmítnuto https://example.invalid/soukromy-odber'; }
                public function getResponse(): ?object {
                    return WebPush::$status === null ? null : new class {
                        public function getStatusCode(): int { return WebPush::$status; }
                    };
                }
            };
        }
    }
}
namespace {
    use Minishlink\WebPush\WebPush;
    if (PHP_SAPI!=='cli') exit;
    require __DIR__.'/prihlaseni_pamet.php';
    require __DIR__.'/../notifikace/notifikace.php';
    // Testovací bootstrap už definuje jiné přihlašovací funkce. Načteme skutečné obsluhy upozornění izolovaně.
    auth_test_functions(__DIR__.'/../lib/push_obnova_dohled.php');
    auth_test_functions(__DIR__.'/../notifikace/info_odesilac.php');
    auth_test_functions(__DIR__.'/../notifikace/notifikace_2fa.php',['cb_push_load_devices']);
    define('CB_VAPID_SUBJECT','mailto:test@example.invalid');

    /** Databázový adaptér uchová stav mezi síťovými pokusy a odmítne neznámé dotazy. */
    class NotificationMemory extends mysqli
    {
        public array $notifications = [], $targets = [], $attempts = [], $adminInfo = [], $adminRecipients = [];
        public int $currentSub = 157;
        private int $serial = 100;
        public bool $busy = false, $inTransaction = false, $validInfo = true;

        public function execute(string $raw,array $p): array
        {
            $sql = preg_replace('/\s+/',' ',trim($raw));
            if (str_starts_with($sql,'SELECT @@in_transaction')) return [['aktivni'=>(int)$this->inTransaction]];
            if (str_starts_with($sql,'SELECT GET_LOCK')) return [['zamek'=>(int)!$this->busy,'zamceno'=>(int)!$this->busy]];
            if (str_starts_with($sql,'SELECT RELEASE_LOCK')) return [];
            if (str_starts_with($sql,'SELECT COUNT(*) AS zaznamu,MIN(FLOOR(UNIX_TIMESTAMP(kdy)')) {
                $rows=array_filter($this->history,static fn($row)=>$row['aplikace']===$p[0]&&$row['user']===$p[1]&&$row['typ']===$p[2]
                    &&$row['zarizeni']===$p[3]&&$row['udalost']==='push_obnova_prubeh'&&str_starts_with($row['duvod'],substr($p[4],0,-1)));
                return [['zaznamu'=>count($rows),'okno'=>$rows?intdiv(time(),1800):null]];
            }
            if (str_starts_with($sql,'SELECT duvod FROM zarizeni_historie WHERE')) return [];
            if (str_starts_with($sql,'SELECT id_admin_info FROM admin_info')) {
                foreach ($this->adminInfo as $id=>$row) if ($row['typ']===$p[0] && $row['klic']===$p[1]) return [['id_admin_info'=>$id]];
                return [];
            }
            if (str_starts_with($sql,'INSERT INTO admin_info (')) {
                $id=$this->insert_id=++$this->serial;
                $this->adminInfo[$id]=['typ'=>$p[0],'nadpis'=>$p[1],'obsah'=>$p[2],'klic'=>json_decode($p[3],true)['klic']];
                return [];
            }
            if (str_starts_with($sql,'INSERT INTO admin_info_user ')) {
                $this->adminRecipients[]=$p[1];return [];
            }
            if (str_starts_with($sql,'SELECT z.id, o.endpoint, o.klic_public')) {
                return [['id'=>114,'endpoint'=>'https://example.invalid/admin','public'=>'test','auth'=>'test','nazev'=>'Test','odber_id'=>$this->currentSub]];
            }
            if (str_starts_with($sql,'INSERT INTO cb_notifikace ')) {
                foreach ($this->notifications as $id=>$row) {
                    if ([$row['zdroj'],$row['druh'],$row['klic']]===array_slice($p,0,3)) {
                        $this->insert_id=$id;
                        return [];
                    }
                }
                $this->insert_id=++$this->serial;
                $this->notifications[$this->insert_id]=array_combine(['zdroj','druh','klic','id_zdroje','vyprsi'],$p);
                return [];
            }
            if (str_starts_with($sql,'INSERT INTO cb_notifikace_doruceni')) {
                foreach ($this->targets as $id=>$row) {
                    if (array_slice(array_values($row),0,5)===array_slice($p,0,5)) {
                        $this->insert_id=$id;
                        return [];
                    }
                }
                $id=$this->insert_id=++$this->serial;
                $this->targets[$id]=array_combine(['notifikace','aplikace','prijemce','typ_prijemce','zarizeni','obalka'],$p)
                    + ['id'=>$id,'stav'=>'ceka','splatnost'=>0,'posledni_odber'=>null];
                return [];
            }
            if (str_starts_with($sql,'SELECT d.*,n.zdroj')) {
                $row=$this->targets[$p[0]]??null;
                return $row ? [$row+$this->notifications[$row['notifikace']]] : [];
            }
            if (str_starts_with($sql,'SELECT id,poradi,stav,http,odber')) {
                foreach (array_reverse($this->attempts) as $row) if ($row['doruceni']===$p[0]) return [$row];
                return [];
            }
            if (str_starts_with($sql,'SELECT o.id,o.endpoint')) {
                return [['id'=>$this->currentSub,'endpoint'=>'https://example.invalid/'.$this->currentSub,'klic_public'=>'test','klic_auth'=>'test']];
            }
            if (str_starts_with($sql,'SELECT 1 FROM admin_info_user')) return $this->validInfo?[['ok'=>1]]:[];
            if (str_starts_with($sql,'UPDATE admin_info_user SET odeslano=')) return [];
            if (str_starts_with($sql,'INSERT INTO cb_notifikace_pokus')) {
                $id=$this->insert_id=++$this->serial;
                $this->attempts[$id]=['id'=>$id,'doruceni'=>$p[0],'poradi'=>$p[1],'odber'=>$p[2],'stav'=>'zahajeno','http'=>null];
                return [];
            }
            if (str_starts_with($sql,'UPDATE cb_notifikace_pokus')) {
                $id=$p[4];
                $this->attempts[$id]=array_replace($this->attempts[$id],array_combine(['stav','http','duvod','historie'],array_slice($p,0,4)));
                return [];
            }
            if (str_starts_with($sql,'UPDATE cb_notifikace_doruceni')) {
                [$state,$next,$sub,$keep,$id]=$p;
                $this->targets[$id]=array_replace($this->targets[$id],['stav'=>$state,'splatnost'=>$next??0,'posledni_odber'=>$sub,
                    'obalka'=>$keep ? $this->targets[$id]['obalka'] : null]);
                return [];
            }
            if (str_starts_with($sql,'INSERT INTO zarizeni_historie')) $this->insert_id=++$this->serial;
            return parent::execute($raw,$p);
        }
    }

    /** Žádná větev nesmí volat síť dvakrát jen kvůli předání téhož zdrojového záznamu. */
    function nf_check(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
    $db = new NotificationMemory();
    $request = ['zdroj'=>'is','druh'=>'info','aplikace'=>'is','prijemce'=>7,'klic'=>'message:5','vazba'=>5,'vyprsi'=>time()+300,'info'=>true];
    $payload = ['title'=>'Test','url'=>'https://comebacks.cz/provoz/mobil/admin_info.php?t=testovaci-tajemstvi'];
    $first = cb_notifikace_odeslat($db,$request,114,$payload);
    $id = array_key_first($db->targets);
    nf_check($first['stav']==='ceka_na_odber' && count(WebPush::$calls)===1,'HTTP 410 čeká na nový odběr.');
    nf_check(!str_contains($db->targets[$id]['obalka'],'testovaci-tajemstvi'),'Detail ve frontě je šifrovaný.');
    nf_check(cb_notifikace_odeslat($db,$request,114,$payload)['stav']==='ceka_na_odber' && count(WebPush::$calls)===1,
        'Stejný požadavek nesmí znovu zkoušet neplatný odběr.');
    $db->currentSub=163;
    WebPush::$status=201;
    nf_check(cb_notifikace_zpracovat($db,$id)['stav']==='prijato','Nový odběr musí převzít stejnou čekající zprávu.');
    nf_check(array_values(array_column($db->attempts,'odber'))===[157,163],
        'Audit musí zachovat obě verze: '.json_encode($db->attempts));
    nf_check(array_values(array_column($db->attempts,'stav'))===['selhalo','prijato'],'Úspěch nesmí přepsat neúspěch.');
    nf_check($db->targets[$id]['obalka']===null,'Dokončený cíl už neuchovává soukromý obsah.');
    cb_notifikace_odeslat($db,$request,114,$payload);
    nf_check(count(WebPush::$calls)===2,'Dokončená zpráva se neodešle podruhé.');
    $db->inTransaction=true;
    $queued=cb_notifikace_odeslat($db,array_replace($request,['klic'=>'message:6']),114,$payload);
    nf_check($queued['stav']==='ceka'&&count(WebPush::$calls)===2,'Síť nesmí běžet uvnitř transakce volajícího.');
    $db->inTransaction=false;
    $id2=array_key_last($db->targets);
    $db->validInfo=false;
    nf_check(cb_notifikace_zpracovat($db,$id2)['stav']==='preskoceno'&&count(WebPush::$calls)===2,'Před odesláním se znovu ověřuje příjemce.');
    $expired=cb_notifikace_odeslat($db,array_replace($request,['klic'=>'message:7','vyprsi'=>time()-1]),114,$payload);
    nf_check($expired['stav']==='vyprselo'&&count(WebPush::$calls)===2,'Prošlé oznámení se neodešle.');
    $db->validInfo=true;
    WebPush::$status=null;
    $unknown=cb_notifikace_odeslat($db,array_replace($request,['klic'=>'message:8']),114,$payload);
    nf_check($unknown['stav']==='nezjisteno'&&count(WebPush::$calls)===3,'Neznámý výsledek není automaticky další pokus.');
    nf_check(!array_filter($db->history,static fn($row)=>str_contains($row['duvod'],'soukromy-odber')),'Historie neobsahuje doručovací adresy.');
    // Skutečný odesílač propustí pouze třetí neúspěch, vždy adminovi; opakované doručení hlášení nezduplikuje push.
    $authDb=$db;
    WebPush::$status=201;
    $report=['cycle'=>str_repeat('a',24),'outcome'=>'stopped','attempts'=>[
        ['attempt'=>1,'phase'=>'check','reason'=>'timeout','ms'=>15002,'status'=>0],
        ['attempt'=>2,'phase'=>'save','reason'=>'http','ms'=>422,'status'=>503],
    ]];
    cb_push_obnova_hlaseni($db,'is',57,1,108,$report);
    nf_check(!$db->adminInfo&&count(WebPush::$calls)===3,'Dva neúspěchy správce ještě neupozorní.');
    $report['attempts'][]=['attempt'=>3,'phase'=>'save','reason'=>'timeout','ms'=>15101,'status'=>0];
    $report['outcome']='failed';
    cb_push_obnova_hlaseni($db,'is',57,1,108,$report);
    cb_push_obnova_hlaseni($db,'is',57,1,108,$report);
    $info=reset($db->adminInfo);
    nf_check(count(WebPush::$calls)===4&&$db->adminRecipients===[1],'Správci přijde jediný skutečný push ze společné služby.');
    nf_check(str_contains($info['obsah'],'účet 57')&&str_contains($info['obsah'],'HTTP 503')&&str_contains($info['obsah'],'15101 ms'),
        'Detail pro správce obsahuje ověřenou identitu, fáze a dobu čekání.');
    echo "OK: fronta zachovala každý pokus a po třech neúspěších upozornila správce; bez sítě a DB.\n";
}
