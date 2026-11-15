<?php
/* Vlastni predstih pripominky serie; jiny ucastnik ani organizator jej neprepisuje. */
declare(strict_types=1);
require_once __DIR__.'/../uk_lib/uk_kalendar_http.php';
require_once __DIR__.'/../uk_lib/uk_udalost.php';
uk_kalendar_http(static function(mysqli $db,int $user){
    if(!uk_muze_kalendar($db,$user)||!uk_kalendar_schema($db))throw new DomainException('Připomínky vyžadují přístup ke kalendáři a import SQL kalendáře.');
    $id=(int)($_POST['udalost']??0);$inherit=(string)($_POST['predstih_minut']??'')==='-3';
    $lead=$inherit?null:uk_udalost_predstih($_POST['predstih_minut']??-2);
    $db->begin_transaction();
    try{
        $base=uk_sql($db,'SELECT * FROM uk_udalost WHERE id=? FOR UPDATE',[$id])->get_result()->fetch_assoc();
        $e=$base?uk_udalost_vyskyt($db,$base,(string)($_POST['vyskyt']??'')):null;
        if(!$e||!uk_udalost_viditelna($db,$user,$e)||((int)$e['autor']!==$user&&!in_array($user,$e['prijemci'],true)))throw new DomainException('Nejste účastníkem této události.');
        if($inherit)uk_sql($db,'DELETE FROM uk_udalost_preference WHERE udalost=? AND uzivatel=?',[$id,$user]);
        else uk_sql($db,'INSERT INTO uk_udalost_preference(udalost,uzivatel,predstih_minut) VALUES(?,?,?) ON DUPLICATE KEY UPDATE predstih_minut=VALUES(predstih_minut)',[$id,$user,$lead]);$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
});
