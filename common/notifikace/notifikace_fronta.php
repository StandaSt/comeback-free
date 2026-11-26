<?php
declare(strict_types=1);
/* Jednotná fronta okamžitého i dávkového doručení, s evidencí každého pokusu a čekáním na obnovený odběr. */
require_once __DIR__.'/notifikace_db.php';
require_once __DIR__.'/notifikace_prijemci.php';
require_once __DIR__.'/notifikace_typy.php';
require_once __DIR__.'/notifikace_transport.php';

/** Zámek cíle trvá přes síťový pokus; po přerušení se již zahájený pokus neopakuje naslepo. */
function cb_notifikace_zpracovat(mysqli $db, int $id, ?array $withoutSend = null): array
{
    if (($GLOBALS['PROSTREDI'] ?? '') !== 'SERVER') throw new RuntimeException('Web Push lze zpracovat pouze na serveru.');
    // Chybový hook může vzniknout uvnitř transakce volajícího. Ani síť, ani vnořená transakce ji nesmí potvrdit.
    $transaction = cb_notifikace_radky($db,'SELECT @@in_transaction AS aktivni')[0] ?? [];
    if ((int)($transaction['aktivni'] ?? 0)===1) return ['stav'=>'ceka','http'=>null];
    $lock = 'cb-notifikace-'.$id;
    $locked = cb_notifikace_radky($db, 'SELECT GET_LOCK(?,0) zamek', [$lock])[0] ?? [];
    if ((int)($locked['zamek'] ?? 0) !== 1) return ['stav'=>'ceka','http'=>null];
    try {
        $row = cb_notifikace_cil($db, $id);
        if (!$row) throw new RuntimeException('Cíl notifikace není dostupný.');
        $last = cb_notifikace_radky($db, 'SELECT id,poradi,stav,http,odber FROM cb_notifikace_pokus
            WHERE doruceni=? ORDER BY poradi DESC LIMIT 1', [$id])[0] ?? null;
        if ($last && $last['stav'] === 'zahajeno') {
            $result = ['stav'=>'nezjisteno','http'=>null,'duvod'=>'Doručení bylo přerušeno bez potvrzeného výsledku.'];
            cb_notifikace_vysledek($db, $row, (int)$last['id'], $last['odber'] === null ? null : (int)$last['odber'], $result, 'nezjisteno', null);
            return $result;
        }
        if (!in_array($row['stav'], ['ceka','ceka_na_odber'], true)
            || ((int)$row['splatnost'] > time() && (int)$row['vyprsi'] > time())) {
            return ['stav'=>$row['stav'],'http'=>$last['http'] ?? null];
        }
        $sub = null;
        $data = null;
        $result = $withoutSend;
        if ((int)$row['vyprsi'] <= time()) {
            $result = ['stav'=>'vyprselo','http'=>null,'duvod'=>'Uplynula platnost oznámení.'];
        }
        if ($result === null) {
            try {
                $data = $row['obalka'] === null ? [] : cb_notifikace_sifra($row['obalka']);
                $result = $data['bez_pokusu'] ?? null;
                if ($result === null && !isset($data['payload'])) throw new RuntimeException('Chybí obálka.');
            } catch (Throwable $error) {
                $result = ['stav'=>'neodeslano','http'=>null,'duvod'=>'Uloženou obálku nelze přečíst.'];
            }
        }
        if ($result === null) {
            $sub = cb_notifikace_odber($db, $row);
            if ($row['stav'] === 'ceka_na_odber' && (!$sub || (int)$row['posledni_odber'] === (int)$sub['id'])) {
                return ['stav'=>'ceka_na_odber','http'=>$last['http'] ?? null];
            }
            if (!$sub) {
                $result = ['stav'=>'neodeslano','http'=>null,'duvod'=>'Není uložen použitelný odběr.'];
            } elseif (!cb_notifikace_platna($db, $row, $data)) {
                $result = ['stav'=>'preskoceno','http'=>null,'duvod'=>'Zdrojová událost nebo přístup příjemce již neplatí.'];
            }
        }
        $order = (int)($last['poradi'] ?? 0)+1;
        $version = $sub ? (int)$sub['id'] : null;
        // Nejdřív evidujeme zahájení. Případná chyba zápisu proto nikdy nepustí neevidovaný síťový pokus.
        cb_zarizeni_sql($db, "INSERT INTO cb_notifikace_pokus (doruceni,poradi,odber,stav) VALUES (?,?,?,'zahajeno')",
            [$id,$order,$version])->close();
        $attempt = (int)$db->insert_id;
        if ($result === null) {
            $ttl = (int)$row['vyprsi'] - time();
            $result = $ttl > 0 ? cb_notifikace_push($sub, $data['payload'], $ttl)
                : ['stav'=>'vyprselo','http'=>null,'duvod'=>'Uplynula platnost oznámení.'];
        }
        [$state,$delay] = cb_notifikace_dalsi_pokus($result, $data, $order, (int)$row['vyprsi']);
        cb_notifikace_vysledek($db, $row, $attempt, $version, $result, $state, $delay, !empty($data['info']));
        return array_replace($result, ['stav'=>$state]);
    } finally {
        cb_notifikace_radky($db, 'SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Opakujeme jen prokazatelné odmítnutí a jen dokud je zpráva použitelná. */
function cb_notifikace_dalsi_pokus(array $result, ?array $data, int $order, int $expires): array
{
    if (empty($data['opakovat']) || $result['stav'] !== 'selhalo' || $order >= 6 || $expires <= time()) {
        return [$result['stav'],null];
    }
    $http = (int)$result['http'];
    if (in_array($http,[404,410],true)) return ['ceka_na_odber',null];
    $delay = min(1800, 30 * (2 ** ($order-1)));
    if (($http === 429 || $http >= 500) && time()+$delay < $expires) return ['ceka',$delay];
    return [$result['stav'],null];
}

/** Jedna dávka přebírá splatné pokusy, vypršelá oznámení a cíle s novou verzí odběru. */
function cb_notifikace_davka(mysqli $db): void
{
    $rows = cb_notifikace_radky($db, "SELECT d.id FROM cb_notifikace_doruceni d JOIN cb_notifikace n ON n.id=d.notifikace
        WHERE (d.stav='ceka' AND (d.dalsi_pokus<=NOW() OR n.vyprsi<=NOW()))
           OR (d.stav='ceka_na_odber' AND (n.vyprsi<=NOW() OR EXISTS (
               SELECT 1 FROM zarizeni_push_odber o WHERE o.aplikace=d.aplikace AND o.id_zarizeni=d.zarizeni
               AND o.id_user=d.prijemce AND o.user_typ=d.typ_prijemce AND o.stav='aktivni' AND o.id>d.posledni_odber)))
        ORDER BY d.id LIMIT 100");
    foreach ($rows as $row) {
        try {
            cb_notifikace_zpracovat($db, (int)$row['id']);
        } catch (Throwable $error) {
            error_log('Fronta Web Push cíl '.(int)$row['id'].': '.get_class($error));
        }
    }
}
