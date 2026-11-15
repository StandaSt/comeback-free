<?php
/* Co-Tým doručuje a audituje vlastní push; žádná chyba nemaže odběr, souhlas ani registraci telefonu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_pozvanka.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';

/** Transport nacte Composer az pri skutecnem serverovem odesilani. */
function uk_tym_dorucit(mysqli $db,array $a,array $job,array $devices): void
{
    if(($GLOBALS['PROSTREDI']??'')!=='SERVER')throw new RuntimeException('Transport je dostupný pouze na serveru.');
    $ok=false;$failed=false;
    if($devices){
        try{
        require_once dirname(__DIR__,3).'/vendor/autoload.php';
        $sender=new Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>CB_VAPID_SUBJECT,'publicKey'=>CB_VAPID_PUBLIC,'privateKey'=>CB_VAPID_PRIVATE]],['TTL'=>3600],5,['allow_redirects'=>false,'connect_timeout'=>3]);
        }catch(Throwable $error){
            cb_zarizeni_push_vysledek($db,'co_tym',(int)$a['id'],(int)$a['typ'],0,false,null,'Příprava transportu: '.get_class($error).': '.$error->getMessage());
            throw $error;
        }
        foreach($devices as $device){
            try{
                $sub=Minishlink\WebPush\Subscription::create(['endpoint'=>$device['endpoint'],'publicKey'=>$device['klic_public'],'authToken'=>$device['klic_auth'],'contentEncoding'=>'aes128gcm']);
                $report=$sender->sendOneNotification($sub,json_encode(['body'=>$job['obsah'],'tag'=>'uk-'.$job['id'],'url'=>uk_tym_url(['id'=>(int)$job['zadani']])],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
                cb_zarizeni_push_vysledek($db,'co_tym',(int)$a['id'],(int)$a['typ'],(int)$device['id'],$report->isSuccess(),$report->getResponse()?->getStatusCode(),$report->getReason(),(int)$device['odber_id']);
                if($report->isSuccess())$ok=true;else $failed=true;
            }catch(Throwable $e){$failed=true;cb_zarizeni_push_vysledek($db,'co_tym',(int)$a['id'],(int)$a['typ'],(int)$device['id'],false,null,get_class($e).': '.$e->getMessage(),(int)($device['odber_id']??0));}
        }
    }
    // Bez funkcniho push prijde obecne upozorneni emailem; zadny obsah komunikace se nerozesila.
    if(!$ok){uk_tym_mail($a['email'],'Co-Tým — upozornění',$job['obsah']."\n\n".uk_tym_url_abs(['id'=>(int)$job['zadani']]),['user'=>(int)$a['id'],'typ'=>(int)$a['typ']]);$ok=true;}
    if(!$ok)throw new RuntimeException('Upozornění čeká na opakování doručení.');
}
