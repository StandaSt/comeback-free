<?php
/* Ověří skutečný SMTP wrapper s atrapou PHPMaileru a paměťovou historií; žádná síť ani skutečná DB. */
declare(strict_types=1);
namespace PHPMailer\PHPMailer {
    class Exception extends \RuntimeException {}
    #[\AllowDynamicProperties]
    class PHPMailer {
        public const ENCRYPTION_STARTTLS='tls',ENCRYPTION_SMTPS='ssl';
        public static bool $fail=false;public static int $sent=0;public static array $embedded=[];
        public string $ErrorInfo='SMTP odmítlo příjemce.';
        public function __construct(bool $exceptions=true){}
        public function isSMTP():void{} public function setFrom(...$args):void{}
        public function addAddress(...$args):void{} public function addReplyTo(...$args):void{}
        public function isHTML(...$args):void{} public function addStringAttachment(...$args):void{}
        public function addStringEmbeddedImage(...$args):void{self::$embedded[]=$args;}
        public function send():void{if(self::$fail)throw new Exception('Selhání SMTP');self::$sent++;}
    }
}
namespace {
    if(PHP_SAPI!=='cli')exit;
    if(extension_loaded('mysqli'))throw new \RuntimeException('Pouze CLI bez mysqli.');
    define('MYSQLI_ASSOC',1);
    class mysqli {
        public array $events=[];public bool $failAudit=false;
        public function prepare(string $sql):mysqli_stmt{return new mysqli_stmt($this,$sql);}
    }
    class mysqli_stmt {
        private array $params=[];
        public function __construct(private mysqli $db,private string $sql){}
        public function bind_param(string $types,&...$params):void{$this->params=$params;}
        public function execute():bool{if($this->db->failAudit)throw new \RuntimeException('Výpadek evidence');if(str_starts_with($this->sql,'INSERT'))$this->db->events[]=$this->params;return true;}
        public function get_result():object{return new class {public function fetch_all(int $mode):array{return [];}};}
        public function close():void{}
    }
    $db=new mysqli();function db():mysqli{global $db;return $db;}
    require __DIR__.'/../lib/mailer.php';
    $GLOBALS['SECRETS']=['mail'=>['hr'=>['host'=>'smtp.example.invalid','port'=>465,'user'=>'fake@example.invalid','pass'=>'pouze-fiktivni-heslo','from'=>'fake@example.invalid']]];
    $checks=0;
    function mail_over(bool $ok,string $message):void{global $checks;if(!$ok)throw new \RuntimeException($message);$checks++;}
    cb_mail_send('hr','pozvany@example.invalid','Registrace zařízení','tajny-obsah-a-token','',[],[],['user'=>7,'puvodce'=>8,'puvodce_typ'=>1]);
    mail_over(array_column($db->events,4)===['email_zadost','email_smtp_prijat'],'SMTP musí mít oddělenou žádost a přijetí poskytovatelem.');
    mail_over(str_contains($db->events[1][5],'pozvany@example.invalid')&&$db->events[1][1]===7&&$db->events[1][6]===8,'Známe příjemce i skutečného původce.');
    mail_over(!str_contains(json_encode($db->events),'tajny-obsah-a-token')&&!str_contains(json_encode($db->events),'pouze-fiktivni-heslo'),'Do historie nepatří tělo, token ani SMTP heslo.');
    $db=new mysqli();\PHPMailer\PHPMailer\PHPMailer::$fail=true;$failed=false;
    try{cb_mail_send('hr','pozvany@example.invalid','Registrace','obsah');}catch(\RuntimeException $error){$failed=true;}
    mail_over($failed&&array_column($db->events,4)===['email_zadost','email_selhal'],'Chyba SMTP se nesmí vykázat jako doručená zpráva.');
    mail_over(str_contains($db->events[1][5],'SMTP odmítlo příjemce.'),'Známý důvod nedoručení musí být dohledatelný.');
    $db=new mysqli();$db->failAudit=true;\PHPMailer\PHPMailer\PHPMailer::$fail=false;$count=\PHPMailer\PHPMailer\PHPMailer::$sent;$failed=false;
    try{cb_mail_send('hr','pozvany@example.invalid','Registrace','obsah');}catch(\RuntimeException $error){$failed=true;}
    mail_over($failed&&\PHPMailer\PHPMailer\PHPMailer::$sent===$count,'Bez povinné evidence žádosti se registrační e-mail nesmí odeslat bez stopy.');
    $db=new mysqli();
    cb_mail_send('hr','pozvany@example.invalid','QR registrace','<img src="cid:registrace-telefonu">','Text odkazu',
        [['content'=>'fiktivni-PNG','name'=>'registrace.png','type'=>'image/png','cid'=>'registrace-telefonu']]);
    mail_over(\PHPMailer\PHPMailer\PHPMailer::$embedded[0]===['fiktivni-PNG','registrace-telefonu','registrace.png','base64','image/png'],'Skutečný wrapper vloží QR jako MIME CID obrázek.');
    mail_over(!str_contains(json_encode($db->events),'fiktivni-PNG'),'Obsah QR ani emailu se neloguje.');
    echo 'OK: '.$checks." kontrol auditu skutečného maileru, fiktivní SMTP/DB.\n";
}
