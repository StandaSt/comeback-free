<?php
/* Co-Tým: dávkové plánování upomínek práce a kontroly s ochranou proti duplicitám. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';
require_once __DIR__.'/../uk_db/uk_tym_detail_nacist.php';

/** Jeden SQL zapis pro vsechny prijemce a duvody; pocet dotazu nezavisi na poctu ukolu. */
function uk_tym_upozorneni_naplanovat(mysqli $db): void
{
    uk_sql($db,"INSERT INTO uk_upozorneni(klic,uzivatel,uzivatel_typ,zadani,druh,nadpis,obsah,otisk)
      SELECT CONCAT('tym-plan:',z.id,':',d.druh,':',COALESCE(UNIX_TIMESTAMP(z.termin),0),':',UNIX_TIMESTAMP(z.posledni_prace),':',
        IF(d.druh='predterminem',0,FLOOR(UNIX_TIMESTAMP(NOW())/(n.opakovani_hodin*3600)))),r.uzivatel,r.typ,z.id,d.druh,'Co-Tým',
        CASE d.druh WHEN 'stagnace' THEN 'U zadání delší dobu chybí záznam o práci.' WHEN 'poterminu' THEN 'Zadání překročilo termín dokončení.' WHEN 'kontrola' THEN 'Odevzdaná práce čeká na vaši kontrolu.' ELSE 'Blíží se termín dokončení zadání.' END,
        SHA2(CONCAT_WS('|',COALESCE(z.termin,''),z.posledni_prace),256)
      FROM uk_zadani z JOIN uk_nastaveni n ON n.id=1 CROSS JOIN (SELECT 'stagnace' druh UNION ALL SELECT 'predterminem' UNION ALL SELECT 'poterminu' UNION ALL SELECT 'kontrola') d
      JOIN (SELECT id zadani,zadavatel uzivatel,zadavatel_typ typ FROM uk_zadani
        UNION SELECT p.zadani,u.uzivatel,u.uzivatel_typ FROM uk_prideleni p JOIN uk_ucastnik u ON u.prideleni=p.id WHERE u.odebran IS NULL
        UNION SELECT zadani,zadal,zadal_typ FROM uk_prideleni
        UNION SELECT child.id,p.zadavatel,p.zadavatel_typ FROM uk_zadani child JOIN uk_zadani p ON p.id=child.projekt_id
        UNION SELECT child.id,u.uzivatel,u.uzivatel_typ FROM uk_zadani child JOIN uk_prideleni p ON p.zadani=child.projekt_id JOIN uk_ucastnik u ON u.prideleni=p.id WHERE u.odebran IS NULL) r ON r.zadani=z.id
      WHERE (z.stav='hotovo' AND d.druh='kontrola' AND r.uzivatel=z.zadavatel AND r.typ=z.zadavatel_typ
        AND z.posledni_prace<=DATE_SUB(NOW(),INTERVAL n.opakovani_hodin HOUR)) OR (z.stav IN ('nabidnuto','resi','namitka') AND (
        (d.druh='stagnace' AND z.stav IN ('nabidnuto','resi') AND z.posledni_prace<=DATE_SUB(NOW(),INTERVAL n.stagnace_hodin HOUR)) OR
        (d.druh='predterminem' AND z.termin>NOW() AND z.termin<=DATE_ADD(NOW(),INTERVAL n.predstih_hodin HOUR)) OR
        (d.druh='poterminu' AND z.termin<NOW())))
      ON DUPLICATE KEY UPDATE id=uk_upozorneni.id");
}

/** Stara fronta po zmene terminu nebo novem pracovnim zapisu nesmi posilat neplatne upominky. */
function uk_tym_pripominka_platna(array $task,string $kind,array $settings,int $now,?string $fingerprint=null): bool
{
    if(!in_array($kind,['stagnace','predterminem','poterminu','kontrola'],true))return true;
    if($fingerprint!==null && $fingerprint!==hash('sha256',($task['termin']??'').'|'.$task['posledni_prace']))return false;
    if($kind==='kontrola')return $task['stav']==='hotovo' && strtotime($task['posledni_prace'])<=$now-(int)$settings['opakovani_hodin']*3600;
    if(!in_array($task['stav'],['nabidnuto','resi','namitka'],true))return false;
    $due=$task['termin']?strtotime($task['termin']):null;
    if($kind==='stagnace')return in_array($task['stav'],['nabidnuto','resi'],true)&&strtotime($task['posledni_prace'])<=$now-(int)$settings['stagnace_hodin']*3600;
    if($kind==='poterminu')return $due!==null&&$due<$now;
    return $due!==null&&$due>$now&&$due<=$now+(int)$settings['predstih_hodin']*3600;
}

/** Těsně před odesláním se znovu vyhodnotí přidělení a viditelnost obsahu. */
function uk_tym_oznameni_overit(array $context, array $person, array $job, array $settings, int $now): void
{
    $branch = $job['prideleni'] === null ? null : (int)$job['prideleni'];
    $kind = $job['druh'];
    if (($branch !== null || in_array($kind, ['komentar','priloha','postup','uprava'], true))
        && !uk_tym_obsah_viditelny($context['pristup'], $branch)) {
        throw new DomainException('Přístup k obsahu již neplatí.');
    }
    if (in_array($kind, ['zadani','projekt_zadani'], true) && $branch !== null) {
        foreach ($context['ucastnici'] as $member) {
            if ((int)$member['prideleni'] === $branch && $member['odebran'] === null
                && uk_tym_je($person, (int)$member['uzivatel_typ'], (int)$member['uzivatel'])) {
                if ($context['zadani']['stav'] === 'uzavreno') break;
                return;
            }
        }
        throw new DomainException('Přidělení již neplatí.');
    }
    if (!uk_tym_pripominka_platna($context['zadani'], $kind, $settings, $now, $job['otisk'] ?? null)) {
        throw new DomainException('Připomínka již neplatí.');
    }
}
