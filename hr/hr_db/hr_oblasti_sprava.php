<?php
// Pobočkový rozsah práva 223 má přednost a zůstává uvnitř vlastní firmy.
declare(strict_types=1);

/* Audit HR se potvrzuje spolecne se zmenou; neuspesny pokus zustava odlisnou udalosti. */
require_once __DIR__ . '/../hr_lib/hr_audit.php';

/* Ucel: Zaklada aktivni oblasti, meni pouze jejich stav a spravuje casove prirazeni pobocek pres spolecnou kontrolu s Provozem. */
require_once __DIR__ . '/hr_mista_zapis.php';

// Nazev existujici oblasti je nemenny; novou zakladame aktivni a pouzivanou nelze deaktivovat.
function hr_oblast_ulozit(mysqli $db, int $id, string $nazev, bool $aktivni): void
{
    if (!cb_hr_nastaveni_ma_pravo()) throw new CbUserVisibleException('Nemáte právo spravovat oblasti.');
    $nazev=trim($nazev);
    if ($id<0 || ($id===0 && ($nazev==='' || mb_strlen($nazev)>100))) throw new CbUserVisibleException('Zadejte platný název oblasti.');
    hr_audit_transaction_begin($db);
    try {
        // Stejny zamek serializuje deaktivaci oblasti s presunem pobocky a zapisovaci kontrolou osob.
        $db->query('SELECT id_oblast_prace FROM cis_oblast_prace ORDER BY id_oblast_prace FOR UPDATE')->free();
        if ($id>0) {
            $exists=$db->query('SELECT id_oblast_prace FROM cis_oblast_prace WHERE id_oblast_prace='.(int)$id)->num_rows===1;
            if (!$exists) throw new CbUserVisibleException('Oblast nebyla nalezena.');
            if (!$aktivni) {
                $used=$db->query("SELECT 1 FROM pobocka_oblast_prace a WHERE a.id_oblast_prace=$id AND a.platny=1 AND a.zruseno IS NULL AND (a.platnost_do IS NULL OR a.platnost_do>=CURRENT_DATE())
                    UNION ALL SELECT 1 FROM hr_misto_vykonu_prace_polozka i JOIN hr_misto_vykonu_prace h USING(id_hr_misto_vykonu_prace)
                    WHERE i.id_oblast_prace=$id AND h.platny=1 AND h.zruseno IS NULL AND (h.platnost_do IS NULL OR h.platnost_do>=CURRENT_DATE()) LIMIT 1")->num_rows>0;
                if ($used) throw new CbUserVisibleException('Používanou oblast nelze deaktivovat.');
            }
            $state=(int)$aktivni;
            $stmt=$db->prepare('UPDATE cis_oblast_prace SET aktivni=? WHERE id_oblast_prace=?');
            $stmt->bind_param('ii',$state,$id);
        } else {
            // Kod je trvaly technicky identifikator; nova oblast je aktivni bez ohledu na vstup formulare.
            $kod='oblast_'.bin2hex(random_bytes(8));
            $stmt=$db->prepare('INSERT INTO cis_oblast_prace(kod,nazev,aktivni) VALUES(?,?,1)'); $stmt->bind_param('ss',$kod,$nazev);
        }
        $stmt->execute(); $stmt->close(); hr_audit_transaction_commit($db);
    } catch (Throwable $e) { hr_audit_transaction_rollback($db); throw $e; }
}

// Presun pobocky je nova casova verze; nelze jim zneplatnit MAIN lidi s oblastnim mistem vykonu prace.
function hr_pobocka_oblast_ulozit(mysqli $db, int $branch, int $region, string $od, int $idUser): void
{
    if (!cb_hr_nastaveni_ma_pravo()) throw new CbUserVisibleException('Nemáte právo spravovat oblasti.');
    hr_audit_transaction_begin($db);
    try {
        cb_hr_pobocka_oblast_ulozit($db, $branch, $region, $od, $idUser);
        hr_audit_transaction_commit($db);
    } catch (Throwable $e) { hr_audit_transaction_rollback($db); throw $e; }
}
