<?php
declare(strict_types=1);
/* Ověří sestavení 2FA i rozlišení úspěchu a chyby fiktivního transportu; žádná notifikace se neodesílá. */
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/prihlaseni_pamet.php';
require __DIR__.'/../notifikace/notifikace_typy.php';
define('CB_VAPID_SUBJECT','mailto:test@example.invalid');
// Fiktivní knihovna zaznamená pouze data vytvořená skutečným odesílačem.
eval('namespace Minishlink\\WebPush;
class Subscription { public static function create(array $data): array { return $data; } }
class WebPush {
 public static array $sent=[];
 public static bool $fail=false;
 public function __construct(array $options) {}
 public function sendOneNotification(array $subscription,string $payload): object {
  self::$sent[]=[$subscription,json_decode($payload,true)];
  return new class {
   public function isSuccess(): bool {return !WebPush::$fail;}
   public function getReason(): string {return "Fiktivní odmítnutí";}
   public function getResponse(): object {return new class {public function getStatusCode(): int {return 201;}};}
  };
 }
}');
function cb_push_has_vendor(): bool{return true;}
function cb_push_vendor_autoload(): string{return '';}
function cb_push_load_devices(int $user): array{return [
    ['id'=>70,'endpoint'=>'https://fcm.googleapis.com/test','klic_public'=>'fake','klic_auth'=>'fake'],
    ['id'=>71,'endpoint'=>'https://fcm.googleapis.com/other','klic_public'=>'fake','klic_auth'=>'fake']];}
function cb_push_url_abs(string $path): string{return 'https://example.invalid'.$path;}
function cb_push_audit_try_insert(...$args): void{}
function cb_push_odber_vyrad_zanikly(...$args): bool{return false;}
/** Ověří obsah předaný na společný vstup bez volání skutečného poskytovatele. */
function cb_notifikace_odeslat(mysqli $db,array $request,int $device,array $payload): array
{
    $target=array_column(cb_push_load_devices($request['prijemce']),null,'id')[$device];
    $report=(new Minishlink\WebPush\WebPush([]))->sendOneNotification($target,json_encode($payload,JSON_THROW_ON_ERROR));
    return ['stav'=>$report->isSuccess()?'prijato':'selhalo','http'=>$report->getResponse()->getStatusCode()];
}
$source=file_get_contents(__DIR__.'/../notifikace/notifikace_2fa.php');
$source=str_replace('function cb_push_send_2fa(', 'function auth_test_push_odeslat(', $source);
$tmp=tmpfile();fwrite($tmp,$source);auth_test_functions(stream_get_meta_data($tmp)['uri'],['auth_test_push_odeslat','cb_push_priprava_ok']);fclose($tmp);
$token=str_repeat('a',64);$n=0;
db()->challenges[$token]['zarizeni_token_hash']=null;
// Opravdový produkční helper vrací absolutní adresu; původní zjednodušený adaptér tuto chybu nezachytil.
$appSource=file_get_contents(__DIR__.'/../lib/app.php');
$appSource=str_replace('function cb_module_url(', 'function auth_test_produkcni_module_url(', $appSource);
$tmp=tmpfile();fwrite($tmp,$appSource);auth_test_functions(stream_get_meta_data($tmp)['uri'],['auth_test_produkcni_module_url']);fclose($tmp);
/** Kontroly nevypisují obsah doručovacího tajemství. */
function push_over(bool $value,string $name): void{global $n;if(!$value)throw new RuntimeException($name);$n++;}
push_over(auth_test_push_odeslat(7,$token),'Výzva byla předána fiktivnímu transportu');
$sent=Minishlink\WebPush\WebPush::$sent;
push_over(count($sent)===1&&$sent[0][0]['endpoint']==='https://fcm.googleapis.com/test','Push obdrží pouze zařízení přiřazené výzvě');
parse_str(parse_url($sent[0][1]['url'],PHP_URL_QUERY),$query);
push_over(auth_test_produkcni_module_url('provoz')==='https://comebacks.cz/provoz/','Skutečný helper používá absolutní produkční URL');
push_over(str_starts_with($sent[0][1]['url'],auth_test_produkcni_module_url('provoz').'mobil/mobil_overeni.php?'),'Notifikace vede na skutečnou produkční cestu bez zdvojené domény');
push_over(($query['t']??'')===$token,'Notifikace vede na správnou výzvu');
push_over(isset($query['d'])&&$query['d']!==$token&&strlen($query['d'])===64,'Doručovací tajemství je nezávislé na QR tokenu');
push_over(cb_2fa_doruceni_platne(db()->challenges[$token],$query['d']),'Server uchovává ověřitelný hash tajemství');
push_over(!auth_test_push_odeslat(8,$token),'Cizí účet nedostane výzvu jiného uživatele');
Minishlink\WebPush\WebPush::$fail=true;
db()->challenges[$token]['zarizeni_token_hash']=null;
push_over(!auth_test_push_odeslat(7,$token),'Odmítnutí poskytovatelem se nesmí vrátit jako úspěšné odeslání');
echo 'OK: '.$n.' kontrol odděleného push důkazu, pouze fiktivní transport.'.PHP_EOL;
