<?php
/* Chranene stazeni prilohy kontroluje aktualni pristup k celemu zadani. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_http.php';
require_once __DIR__.'/../uk_lib/uk_priloha_nahrat.php';
try{
    [$db,$user]=uk_http(false);
    $p=uk_sql($db,'SELECT * FROM uk_priloha WHERE id=?',[(int)($_GET['id']??0)])->get_result()->fetch_assoc();
    if(!$p)throw new DomainException('Příloha není dostupná.');
    $t=uk_ukol_nacist($db,(int)$p['zadani']);uk_vyzaduj_viditelnost($db,$user,$t);
    if(!preg_match('/^[a-f0-9]{64}$/D',$p['soubor']))throw new DomainException('Příloha není dostupná.');
    $path=uk_prilohy_adresar().'/'.$p['soubor'];if(!is_file($path))throw new DomainException('Příloha není dostupná.');
    header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');
    header("Content-Disposition: attachment; filename=\"priloha\"; filename*=UTF-8''".rawurlencode($p['nazev']));header('Content-Length: '.filesize($path));
    uk_historii_vlozit($db,(int)$t['id'],$user,'stazeni_prilohy',$p['nazev']);
    readfile($path);
}catch(Throwable $e){http_response_code(403);header('Content-Type: text/plain; charset=utf-8');echo $e instanceof DomainException?$e->getMessage():'Přílohu nelze stáhnout.';}
