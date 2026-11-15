<?php
/* Co-Tym: davkove planovani stagnace a terminu s trvalou ochranou proti duplicitnim upozornenim. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_sql.php';

/** Jeden SQL zapis pro vsechny prijemce a duvody; pocet dotazu nezavisi na poctu ukolu. */
function uk_tym_upozorneni_naplanovat(mysqli $db): void
{
    uk_sql($db,"INSERT IGNORE INTO uk_upozorneni(klic,uzivatel,uzivatel_typ,zadani,druh,nadpis,obsah)
      SELECT CONCAT('tym-plan:',z.id,':',d.druh,':',COALESCE(UNIX_TIMESTAMP(z.termin),0),':',UNIX_TIMESTAMP(z.posledni_prace),':',
        IF(d.druh='predterminem',0,FLOOR(UNIX_TIMESTAMP(NOW())/(n.opakovani_hodin*3600)))),r.uzivatel,r.typ,z.id,d.druh,'Co-Tým',
        CASE d.druh WHEN 'stagnace' THEN 'U zadání delší dobu chybí záznam o práci.' WHEN 'poterminu' THEN 'Zadání překročilo termín dokončení.' ELSE 'Blíží se termín dokončení zadání.' END
      FROM uk_zadani z JOIN uk_nastaveni n ON n.id=1 CROSS JOIN (SELECT 'stagnace' druh UNION ALL SELECT 'predterminem' UNION ALL SELECT 'poterminu') d
      JOIN (SELECT id zadani,zadavatel uzivatel,zadavatel_typ typ FROM uk_zadani
        UNION SELECT p.zadani,u.uzivatel,u.uzivatel_typ FROM uk_prideleni p JOIN uk_ucastnik u ON u.prideleni=p.id WHERE u.odebran IS NULL
        UNION SELECT zadani,zadal,zadal_typ FROM uk_prideleni
        UNION SELECT child.id,p.zadavatel,p.zadavatel_typ FROM uk_zadani child JOIN uk_zadani p ON p.id=child.projekt_id
        UNION SELECT child.id,u.uzivatel,u.uzivatel_typ FROM uk_zadani child JOIN uk_prideleni p ON p.zadani=child.projekt_id JOIN uk_ucastnik u ON u.prideleni=p.id WHERE u.odebran IS NULL) r ON r.zadani=z.id
      WHERE z.stav<>'uzavreno' AND (
        (d.druh='stagnace' AND z.stav IN ('nabidnuto','resi') AND z.posledni_prace<=DATE_SUB(NOW(),INTERVAL n.stagnace_hodin HOUR)) OR
        (d.druh='predterminem' AND z.termin>NOW() AND z.termin<=DATE_ADD(NOW(),INTERVAL n.predstih_hodin HOUR)) OR
        (d.druh='poterminu' AND z.termin<NOW()))");
}

/** Stara fronta po zmene terminu nebo novem pracovnim zapisu nesmi posilat neplatne upominky. */
function uk_tym_pripominka_platna(array $task,string $kind,array $settings,int $now): bool
{
    if(!in_array($kind,['stagnace','predterminem','poterminu'],true))return true;
    if($task['stav']==='uzavreno')return false;
    $due=$task['termin']?strtotime($task['termin']):null;
    if($kind==='stagnace')return in_array($task['stav'],['nabidnuto','resi'],true)&&strtotime($task['posledni_prace'])<=$now-(int)$settings['stagnace_hodin']*3600;
    if($kind==='poterminu')return $due!==null&&$due<$now;
    return $due!==null&&$due>$now&&$due<=$now+(int)$settings['predstih_hodin']*3600;
}
