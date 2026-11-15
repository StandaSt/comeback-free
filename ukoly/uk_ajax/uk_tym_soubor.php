<?php
/* Co-Tym: autorizovane stahovani bez vedlejsiho zapisu pri GET a bez sdileni verejnych cest. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_tym_auth.php';
require_once __DIR__.'/../uk_lib/uk_tym_priloha.php';
try{
    [$db,$actor]=uk_tym_http(false);
    $p=uk_sql($db,'SELECT * FROM uk_priloha WHERE id=?',[(int)($_GET['id']??0)])->get_result()->fetch_assoc();
    if(!$p)throw new DomainException('Příloha není dostupná.');
    $c=uk_tym_kontext($db,(int)$p['zadani'],$actor);
    if(!uk_tym_obsah_viditelny($c['pristup'],$p['prideleni']===null?null:(int)$p['prideleni'])||!preg_match('/^[a-f0-9]{64}$/D',$p['soubor']))throw new DomainException('Příloha není dostupná.');
    $path=uk_tym_prilohy_cesta().'/'.$p['soubor'];if(!is_file($path))throw new DomainException('Příloha není dostupná.');
    header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');
    header("Content-Disposition: attachment; filename=\"priloha\"; filename*=UTF-8''".rawurlencode($p['nazev']));header('Content-Length: '.filesize($path));readfile($path);
}catch(Throwable $e){http_response_code(403);header('Content-Type: text/plain; charset=utf-8');echo 'Příloha není dostupná.';}
