<?php
declare(strict_types=1);
/* Ověřuje skutečný výběr profilů a oddělené odkazy na vstupu jednotného doručování. */
namespace Minishlink\WebPush {
    /** Fiktivní transport pouze zachytí příjemce a vrátí úspěšný stav poskytovatele. */
    class WebPush {
        public static array $sent=[];
        public function __construct(array $auth){}
        public function sendOneNotification(array $sub,string $payload): object {
            self::$sent[]=[$sub,json_decode($payload,true)];
            return new class {
                public function isSuccess(): bool{return true;}
                public function getResponse(): object{return new class {public function getStatusCode(): int{return 201;}};}
            };
        }
    }
    /** Platnost klíčů testují jiné kontroly; zde se zkoumá doručení a identita cílového profilu. */
    class Subscription {public static function create(array $sub): array{return $sub;}}
}
namespace {
    if(PHP_SAPI!=='cli')exit;
    require __DIR__.'/prihlaseni_pamet.php';
    require __DIR__.'/../notifikace/notifikace_typy.php';
    auth_test_functions(__DIR__.'/../lib/push_odber.php',['cb_push_odber_vyrad_zanikly']);
    define('CB_VAPID_SUBJECT','mailto:test@example.invalid');
    /** Odesílač výzvy testujeme před hranicí fronty; síťové a obnovovací stavy ověřuje test společné služby. */
    function cb_notifikace_odeslat(mysqli $db,array $n,int $device,array $payload): array {
        \Minishlink\WebPush\WebPush::$sent[]=[$device,$payload];
        cb_zarizeni_push_vysledek($db,'is',(int)$n['prijemce'],1,$device,true,201,null);
        return ['stav'=>'prijato','http'=>201];
    }
    $source=str_replace('function cb_push_send_2fa(','function profil_test_send_2fa(',file_get_contents(__DIR__.'/../notifikace/notifikace_2fa.php'));
    $temp=tmpfile();fwrite($temp,$source);
    auth_test_functions(stream_get_meta_data($temp)['uri'],['profil_test_send_2fa','cb_push_load_devices','cb_push_priprava_ok','cb_push_has_vendor','cb_push_vendor_autoload','cb_push_audit_try_insert']);fclose($temp);
    $checks=0;
    /** Příjemce i ID v odkazu musí patřit stejné aktivní rodině telefonu. */
    function push_profil_over(bool $ok,string $why): void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
    db()->devices[71]=array_replace(db()->devices[70],['id'=>71,'telefon_id'=>70]);
    db()->devices[72]=array_replace(db()->devices[70],['id'=>72,'telefon_id'=>70,'overeni_stav'=>'pripravena']);
    db()->devices[73]=array_replace(db()->devices[70],['id'=>73,'telefon_id'=>70,'aktivni'=>0]);
    // Starší samostatný kořen zachová migrace, tato výzva jej ale nesmí zahrnout do jiného telefonu.
    db()->devices[69]=array_replace(db()->devices[70],['id'=>69]);
    $token=str_repeat('a',64);
    db()->challenges[$token]['zarizeni_token_hash']=null;
    push_profil_over(profil_test_send_2fa(7,$token),'Výzva se musí doručit aktivním profilům.');
    $sent=\Minishlink\WebPush\WebPush::$sent;
    push_profil_over(count($sent)===2,'Doručení zahrne právě oba potvrzené profily, ne cizí, starší ani připravené či zrušené.');
    $ids=[];$secret=null;
    foreach($sent as [$sub,$payload]){
        parse_str(parse_url($payload['url'],PHP_URL_QUERY),$query);$ids[]=(int)$query['p'];
        push_profil_over($query['t']===$token && preg_match('/^[a-f0-9]{64}$/D',$query['d'])===1,'Každý profil dostane pravou výzvu s doručovacím důkazem.');
        if($secret!==null)push_profil_over($secret===$query['d'],'Profily potvrzují stejnou výzvu, nikoli dva souběžné loginy.');
        $secret=$query['d'];
    }
    sort($ids);push_profil_over($ids===[70,71],'Každý doručovací odkaz označuje vlastní profil.');
    push_profil_over(count(db()->history)===2,'Obě doručení mají samostatnou historii.');
    echo 'OK: '.$checks." kontrol push profilů; bez sítě a DB.\n";
}
