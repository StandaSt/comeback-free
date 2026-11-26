<?php
declare(strict_types=1);
/* Jediné síťové odeslání Web Push pro všechny moduly. Výsledek rozlišuje odmítnutí od neznámého doručení. */

/** Sestaví jednotný transport a obálku. Odkazy se nikdy neukládají do diagnostiky. */
function cb_notifikace_push(array $device, array $payload, int $ttl): array
{
    $http = null;
    try {
        $autoload = dirname(__DIR__, 3).'/vendor/autoload.php';
        foreach (['CB_VAPID_PUBLIC','CB_VAPID_PRIVATE','CB_VAPID_SUBJECT'] as $name) {
            if (!defined($name) || trim((string)constant($name))==='') {
                return ['stav'=>'neodeslano','http'=>null,'duvod'=>'Chybí konfigurace Web Push.'];
            }
        }
        if (!is_file($autoload)) {
            return ['stav'=>'neodeslano','http'=>null,'duvod'=>'Chybí knihovna Web Push.'];
        }
        require_once $autoload;
        $sender = new Minishlink\WebPush\WebPush(['VAPID'=>[
            'subject'=>CB_VAPID_SUBJECT, 'publicKey'=>CB_VAPID_PUBLIC, 'privateKey'=>CB_VAPID_PRIVATE,
        ]], [], 5, ['allow_redirects'=>false, 'connect_timeout'=>3]);
        $subscription = Minishlink\WebPush\Subscription::create([
            'endpoint'=>$device['endpoint'], 'publicKey'=>$device['klic_public'], 'authToken'=>$device['klic_auth'],
            'contentEncoding'=>$device['encoding'],
        ]);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        return ['stav'=>'neodeslano','http'=>null,'duvod'=>'Příprava Web Push selhala ('.get_class($error).').'];
    }
    try {
        $report = $sender->sendOneNotification($subscription, $body, ['TTL'=>$ttl]);
        $http = $report->getResponse()?->getStatusCode();
        if ($report->isSuccess()) return ['stav'=>'prijato','http'=>$http,'duvod'=>'Přijato poskytovatelem.'];
        $state = $http === null ? 'nezjisteno' : 'selhalo';
        return ['stav'=>$state,'http'=>$http,'duvod'=>cb_zarizeni_bezpecny_duvod($report->getReason())];
    } catch (Throwable $error) {
        return ['stav'=>'nezjisteno','http'=>$http,'duvod'=>'Výsledek poskytovatele není znám ('.get_class($error).').'];
    }
}
