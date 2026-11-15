<?php
/* Jediny vlastnik transakce pracovnich operaci; soubeh hlida radek zadani a jeho verze. */
declare(strict_types=1);
require_once __DIR__.'/uk_prava.php';
require_once __DIR__.'/uk_stavy.php';
require_once __DIR__.'/uk_notifikace.php';
require_once __DIR__.'/../uk_db/uk_historii_vlozit.php';
function uk_transakce(mysqli $db,int $user,array $d,callable $operation): int
{
    $db->begin_transaction();
    try{
        $task=uk_ukol_nacist($db,(int)($d['id']??0),true);
        if(!$task)throw new DomainException('Zadání neexistuje.');
        uk_vyzaduj_viditelnost($db,$user,$task);
        if((int)$task['verze']!==(int)($d['verze']??0))throw new DomainException('Zadání se mezitím změnilo. Obnovte detail.');
        $operation($task);
        uk_sql($db,'UPDATE uk_zadani SET verze=verze+1,zmeneno=NOW() WHERE id=?',[(int)$task['id']]);
        $db->commit();return (int)$task['id'];
    }catch(Throwable $e){$db->rollback();throw $e;}
}
