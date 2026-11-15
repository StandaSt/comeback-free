<?php
declare(strict_types=1);
// Zobrazovane jmeno vcetne titulu cteme pres spolecny zdroj osoby.
require_once __DIR__ . '/../../common/lib/osoba_jmeno.php';

// Ucel rozsahu: Kandidaty urcuje MAIN; vypomoc rozsiri nabidku jen na MAIN ostatnich pobocek stejne oblasti.
require_once __DIR__ . '/../../common/lib/hr_pracoviste_main.php';
require_once __DIR__.'/sm_planovani_hr.php';
/* Kolize a obsazene intervaly vyhodnocuje pouze z internich pracovnich a zverejnenych verzi IS. */
/* Účel: Nabízí kvalifikované netestovací pracovníky ve skupinách podle MAIN a požadavku, s hromadnou denní kontrolou HR; chrání zápis do sloupců i kolize napříč pobočkami. */

/** Popisek rozsahu pouziva nazvy oblasti platnych pro pobocku v planovanem tydnu. */
function cb_smeny_planovani_oblast_popisek(mysqli $db, int $idBranch, string $weekStart): ?string
{
    $weekEnd=(new DateTimeImmutable($weekStart))->modify('+6 days')->format('Y-m-d');
    $stmt=cb_smeny_planovani_sql($db,'SELECT DISTINCT o.nazev FROM pobocka_oblast_prace a
        JOIN cis_oblast_prace o ON o.id_oblast_prace=a.id_oblast_prace AND o.aktivni=1
        WHERE a.id_pob=? AND a.platny=1 AND a.zruseno IS NULL
          AND (a.platnost_od IS NULL OR a.platnost_od<=?) AND (a.platnost_do IS NULL OR a.platnost_do>=?)
        ORDER BY o.nazev','iss',[$idBranch,$weekEnd,$weekStart]);
    $names=array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'nazev'); $stmt->close();
    return $names===[] ? null : 'Všechny pobočky '.implode(' / ',$names);
}

/** Kandidati maji platny slot a MAIN; rozsah oblasti odvozuje jejich MAIN, nikoli misto vykonu prace. */
function cb_smeny_planovani_kandidati_radky(mysqli $db, array $plan, string $date, int $idSlot): array
{
    $slotTable = cb_hr_schema_table($db, 'slot');
    $day = (int)(new DateTimeImmutable($date))->format('N');
    $closingColumn = [1=>'end_po',2=>'end_ut',3=>'end_st',4=>'end_ct',5=>'end_pa',6=>'end_so',7=>'end_ne'][$day];
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)!==1) throw new InvalidArgumentException('Neplatné datum směny.');
    $branch=(int)$plan['id_pob'];
    // Clenstvi obou pobocek ve stejne oblasti musi platit primo v den planovane smeny.
    $dateSql="'".$date."'";
    $sql = 'SELECT hp.id_person,' . cb_osoba_jmeno_sql('ou.id_person',true) . ' jmeno,
        pr.pocet ma_main,pr.nazvy hlavni_pobocka,
        EXISTS(SELECT 1 FROM hr_pracoviste_main main_oblast
            JOIN pobocka_oblast_prace domaci ON domaci.id_pob=' . $branch . '
            JOIN cis_oblast_prace oblast ON oblast.id_oblast_prace=domaci.id_oblast_prace AND oblast.aktivni=1
            JOIN pobocka_oblast_prace jina ON jina.id_pob=main_oblast.id_pob AND jina.id_oblast_prace=domaci.id_oblast_prace
            JOIN pobocka main_pob ON main_pob.id_pob=main_oblast.id_pob AND main_pob.aktivni=1 AND main_pob.id_firma=hp.id_firma
            WHERE main_oblast.id_person=hp.id_person AND ' . cb_hr_ucinne_sql('main_oblast',$dateSql) . '
              AND ' . cb_hr_ucinne_sql('domaci',$dateSql) . ' AND ' . cb_hr_ucinne_sql('jina',$dateSql) . ') je_v_oblasti,
        EXISTS(SELECT 1 FROM ' . cb_hr_main_sql($db) . ' main WHERE main.id_person=hp.id_person AND main.id_pob=' . $branch . '
            AND ' . cb_hr_ucinne_sql('main',"'".$date."'") . ') je_hlavni_pobocka,
        EXISTS(SELECT 1 FROM hr_pracovni_vztah pv WHERE pv.id_person=hp.id_person AND pv.id_pracovni_vztah_typ=1 AND pv.platny=1 AND (pv.datum_nastupu IS NULL OR pv.datum_nastupu<=?) AND (pv.datum_ukonceni IS NULL OR pv.datum_ukonceni>=?)) je_hpp,
        sp.rezim,sp.volno_datum,TIME_FORMAT(pd.cas_od,"%H:%i") pozadavek_od,TIME_FORMAT(pd.cas_do,"%H:%i") pozadavek_do,
        TIME_FORMAT(p.' . $closingColumn . ',"%H:%i") zavira,
        COALESCE((SELECT ROUND(SUM(TIMESTAMPDIFF(MINUTE,s.zacatek,s.konec))/60,1) FROM smeny_smena s JOIN smeny_rozpis r ON r.id_smeny_rozpis=s.id_smeny_rozpis WHERE s.id_person=hp.id_person AND r.tyden_od=? AND s.verze=COALESCE(r.pracovni_verze,r.zverejnena_verze)),0) hodin_tyden
        FROM hr_person hp
        LEFT JOIN ' . cb_osoby_zdroj_sql() . ' ou ON ou.id_person=hp.id_person
        JOIN (SELECT m.id_person,COUNT(DISTINCT m.id_pob) pocet,GROUP_CONCAT(DISTINCT b.nazev ORDER BY b.nazev SEPARATOR ", ") nazvy
            FROM hr_pracoviste_main m JOIN hr_person osoba ON osoba.id_person=m.id_person
            JOIN pobocka b ON b.id_pob=m.id_pob AND b.id_firma=osoba.id_firma AND b.aktivni=1
            WHERE ' . cb_hr_ucinne_sql('m','?') . ' GROUP BY m.id_person) pr ON pr.id_person=hp.id_person
        JOIN pobocka p ON p.id_pob=' . $branch . '
        LEFT JOIN smeny_pozadavek sp ON sp.id_person=hp.id_person AND sp.tyden_od=?
        LEFT JOIN smeny_pozadavek_den pd ON pd.id_smeny_pozadavek=sp.id_smeny_pozadavek AND pd.den_tydne=?
        WHERE pr.pocet>0 AND hp.aktivni=1 AND hp.testovaci=0 AND hp.id_firma=? AND EXISTS(SELECT 1 FROM ' . $slotTable . ' z WHERE z.id_person=hp.id_person AND z.id_slot=? AND z.platny=1 AND z.zruseno IS NULL AND (z.platnost_od IS NULL OR z.platnost_od<=?) AND (z.platnost_do IS NULL OR z.platnost_do>=?))';
    $stmt = cb_smeny_planovani_sql($db,$sql,'ssssssiiiss',[$date,$date,$plan['tyden_od'],$date,$date,$plan['tyden_od'],$day,(int)$plan['id_firma'],$idSlot,$date,$date]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    // Nezpusobily rozsah vyradime pred nacitanim HR; kontrolovane podminky se tim nemeni.
    return array_values(array_filter($rows,static fn(array $row):bool=>!empty($row['je_hlavni_pobocka']) || !empty($row['je_v_oblasti'])));
}

/** Z jednou nacteneho HR kontextu doplni nabidku; osoba a den se nesmi kontrolovat znovu pro kazdy slot. */
function cb_smeny_planovani_kandidati_vyhodnotit(array $rows, string $date, array &$hr): array
{
    foreach ($rows as &$row) {
        $row['id_person'] = (int)$row['id_person'];
        $row['je_hpp'] = (int)$row['je_hpp'];
        $row['je_v_oblasti']=(int)$row['je_v_oblasti'];
        $row['je_hlavni_pobocka']=(int)$row['je_hlavni_pobocka'];
        $profile=cb_smeny_planovani_hr_den($hr,$row['id_person'],$date);
        if ($profile['chyby']!==[]) { $row['ma_main']=0; continue; }
        $row['oblast']=$profile['oblast'];
        if (!$row['je_v_oblasti']) $row['jmeno'].=' — '.$row['oblast'];
        $row['ma_volno'] = (string)$row['volno_datum'] === $date ? 1 : 0;
        if ($row['rezim'] === 'kdykoliv') {
            $row['pozadavek_od'] = $row['zavira'] ? '10:00' : null;
            $row['pozadavek_do'] = $row['zavira'];
        }
        $row['podle_pozadavku'] = $row['je_hpp'] === 1 ? $row['ma_volno'] === 0 : !empty($row['pozadavek_od']);
        $row['hodin_tyden'] = (float)$row['hodin_tyden'];
    }
    unset($row);
    // Mimo oblast se osoba nenabizi ani pri rozsirenem vyberu; vlastni MAIN funguje i bez oblasti.
    $rows=array_values(array_filter($rows,static fn($r)=>(int)$r['ma_main']>0 && (!empty($r['je_hlavni_pobocka']) || !empty($r['je_v_oblasti']))));
    usort($rows,static fn(array $a,array $b):int => ($b['je_hlavni_pobocka'] <=> $a['je_hlavni_pobocka']) ?: ((int)$b['podle_pozadavku'] <=> (int)$a['podle_pozadavku']) ?: strcoll($a['jmeno'],$b['jmeno']));
    return $rows;
}

/** Pri zapisu se jednorazove nacte cerstve HR pro dany den, bez sdileni s drivejsim GET. */
function cb_smeny_planovani_kandidati(mysqli $db, array $plan, string $date, int $idSlot): array
{
    $rows=cb_smeny_planovani_kandidati_radky($db,$plan,$date,$idSlot);
    $hr=cb_smeny_planovani_hr_nacist($db,array_column($rows,'id_person'),[$date]);
    return cb_smeny_planovani_kandidati_vyhodnotit($rows,$date,$hr);
}

/** Cely tyden sdili sest HR dotazu a denni vysledky pro vsechny pozice; kontext se nikam neuklada. */
function cb_smeny_planovani_kandidati_tyden(mysqli $db, array $plan, array $dates, array $slotIds): array
{
    $raw=[]; $ids=[];
    foreach ($dates as $date) foreach ($slotIds as $slot) {
        $rows=cb_smeny_planovani_kandidati_radky($db,$plan,$date,(int)$slot);
        $raw[$date.':'.$slot]=$rows;
        foreach ($rows as $row) $ids[]=$row['id_person'];
    }
    $hr=cb_smeny_planovani_hr_nacist($db,$ids,$dates);
    $out=[];
    foreach ($dates as $date) foreach ($slotIds as $slot) {
        $key=$date.':'.$slot;
        $out[$key]=cb_smeny_planovani_kandidati_vyhodnotit($raw[$key],$date,$hr);
    }
    return $out;
}

/** Časovou osu provozního dne převede na skutečná data; noční konec má následující datum. */
function cb_smeny_planovani_interval(array $branch, array $week, array $post): array
{
    $date = (string)($post['datum'] ?? '');
    $idSlot = (int)($post['id_slot'] ?? 0);
    $dates = array_column($week['days'],'date');
    $day = array_search($date,$dates,true);
    if ($day === false || !isset(cb_smeny_sablony_pozice($branch)[$idSlot])) throw new CbUserVisibleException('Den nebo pracovní pozice nepatří k tomuto rozpisu.');
    $closing = cb_smeny_sablony_zaviraci_cas($branch,$day+1);
    if ($closing === '') throw new CbUserVisibleException('Pobočka nemá pro tento den nastavený zavírací čas.');
    $from = cb_smeny_sablony_cas_overit((string)($post['cas_od'] ?? ''),false,$closing);
    $to = cb_smeny_sablony_cas_overit((string)($post['cas_do'] ?? ''),true,$closing);
    if ($from < 600 || $to <= $from || $to > cb_smeny_sablony_cas_minuty($closing,true)) throw new CbUserVisibleException('Směna musí začínat nejdříve v 10:00, končit později než začíná a nepřekročit zavírací dobu.');
    $base = new DateTimeImmutable($date,new DateTimeZone('Europe/Prague'));
    $stamp = static fn(int $minute):string => $base->modify('+' . intdiv($minute,1440) . ' days')->format('Y-m-d') . sprintf(' %02d:%02d:00',intdiv($minute%1440,60),$minute%60);
    return ['datum'=>$date,'id_slot'=>$idSlot,'od'=>$from,'do'=>$to,'zacatek'=>$stamp($from),'konec'=>$stamp($to)];
}

/** Jinou MAIN povoli prepinac jen uvnitr stejne oblasti; kontrola plati i pro primy POST. */
function cb_smeny_planovani_main_overit(array $candidate, bool $ignoreBranch): void
{
    if ((int)$candidate['ma_main'] <= 0) throw new CbUserVisibleException('Pracovník nemá platnou hlavní pobočku. Nejprve ji nastavte v HR.');
    if (empty($candidate['je_hlavni_pobocka'])) {
        if (empty($candidate['je_v_oblasti'])) throw new CbUserVisibleException('MAIN pobočka pracovníka nepatří do oblasti plánované pobočky.');
        if (!$ignoreBranch) throw new CbUserVisibleException('Pracovník má jinou MAIN pobočku. Zapněte volbu Všechny pobočky pro oblast plánované pobočky.');
    }
}

/** Požadavek je pouze řadicí údaj; odpovídá, pokud pokrývá celý vybraný interval. */
function cb_smeny_planovani_pozadavek_odpovida(array $candidate, array $interval): bool
{
    if((int)$candidate['je_hpp']===1) return empty($candidate['ma_volno']);
    if(empty($candidate['pozadavek_od']) || empty($candidate['pozadavek_do'])) return false;
    return cb_smeny_sablony_cas_minuty((string)$candidate['pozadavek_od'],false)<=$interval['od']
        && cb_smeny_sablony_cas_minuty((string)$candidate['pozadavek_do'],true)>=$interval['do'];
}

/** Stejná volba interních verzí chrání nabídku i zápis; vlastní publikaci nahrazuje pracovní kopie. */
function cb_smeny_planovani_interni_verze_sql(): string
{
    return '((r.id_smeny_rozpis=? AND s.verze=COALESCE(r.pracovni_verze,r.zverejnena_verze) AND s.klic_smeny<>?) OR (r.id_smeny_rozpis<>? AND (s.verze=r.pracovni_verze OR s.verze=r.zverejnena_verze)))';
}

/** Jediny hromadny cteci dotaz vrati obsazeni nabizenych osob napric pobockami a sloty. */
function cb_smeny_planovani_obsazene_intervaly(mysqli $db, array $plan, array $personIds): array
{
    $personIds = array_values(array_unique(array_filter(array_map('intval',$personIds),static fn(int $id):bool=>$id>0)));
    if ($personIds === []) return [];
    $ids = implode(',',$personIds);
    $start = $plan['tyden_od'].' 00:00:00';
    $end = (new DateTimeImmutable($plan['tyden_od']))->modify('+7 days')->format('Y-m-d').' 06:00:00';
    $idPlan = (int)$plan['id_smeny_rozpis'];
    $stmt = cb_smeny_planovani_sql($db,'SELECT s.id_person,s.zacatek,s.konec FROM smeny_smena s JOIN smeny_rozpis r ON r.id_smeny_rozpis=s.id_smeny_rozpis WHERE s.id_person IN ('.$ids.') AND s.zacatek<? AND s.konec>? AND '.cb_smeny_planovani_interni_verze_sql(),'ssisi',[$end,$start,$idPlan,'',$idPlan]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    $busy = [];
    foreach ($rows as $row) $busy[(int)$row['id_person']][$row['zacatek'].'|'.$row['konec']] = ['od'=>$row['zacatek'],'do'=>$row['konec']];
    foreach ($busy as &$intervals) $intervals = array_values($intervals);
    unset($intervals);
    return $busy;
}

/** Po zamčení osoby zkontroluje skutečné intervaly i přes půlnoc a hranici týdne. */
function cb_smeny_planovani_kolize(mysqli $db, array $plan, int $idPerson, string $start, string $end, string $exceptKey = ''): void
{
    $idPlan = (int)$plan['id_smeny_rozpis'];
    // Na jiných pobočkách chráníme také dosud platnou publikaci, i když se tam už upravuje kopie.
    $stmt = cb_smeny_planovani_sql($db, 'SELECT s.id_smeny_smena FROM smeny_smena s JOIN smeny_rozpis r ON r.id_smeny_rozpis=s.id_smeny_rozpis WHERE s.id_person=? AND s.zacatek<? AND s.konec>? AND '.cb_smeny_planovani_interni_verze_sql().' LIMIT 1 FOR UPDATE', 'issisi',[$idPerson,$end,$start,$idPlan,$exceptKey,$idPlan]);
    $collision = $stmt->get_result()->fetch_assoc() !== null; $stmt->close();
    if ($collision) throw new CbUserVisibleException('Pracovník už má v tomto čase jinou směnu v IS.');

}

/** Zápis jedné směny patří do transakce dispatcheru a mění výhradně pracovní verzi. */
function cb_smeny_planovani_priradit(mysqli $db, array $plan, array $branch, array $week, array $post, int $plannerId): void
{
    if ($plan['stav'] !== 'rozpracovany') throw new CbUserVisibleException('Nejprve otevřete týden k úpravám.');
    $interval = cb_smeny_planovani_interval($branch,$week,$post);
    $columnKey=(string)($post['klic_slotu'] ?? '');
    cb_smeny_planovani_slot_overit($plan,$columnKey,$interval['datum'],$interval['id_slot']);
    $idPerson = (int)($post['id_person'] ?? 0);
    $editing = ($post['action'] ?? '') === 'smeny_plan_zmenit';
    $oldShift = null;
    if ($editing) {
        foreach ($plan['blocks'] as $row) if ((int)$row['id_smeny_smena'] === (int)($post['id_smeny_smena'] ?? 0)) $oldShift = $row;
        if ($oldShift === null || (int)$oldShift['id_person'] !== $idPerson) throw new CbUserVisibleException('Upravovaná směna není dostupná. Pro změnu pracovníka směnu odeberte a přidělte znovu.');
    }
    // Rodičovská osoba serializuje plánování stejného člověka ze dvou různých poboček.
    $stmt = cb_smeny_planovani_sql($db, 'SELECT id_person FROM hr_person WHERE id_person=? AND aktivni=1 FOR UPDATE', 'i',[$idPerson]);
    $active = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($active === null) throw new CbUserVisibleException('Pracovník již není aktivní v HR.');
    $candidate = null;
    foreach (cb_smeny_planovani_kandidati($db,$plan,$interval['datum'],$interval['id_slot']) as $row) if ($row['id_person'] === $idPerson) $candidate = $row;
    if ($candidate === null) throw new CbUserVisibleException('Pracovník nemá pro tento den platný slot, MAIN nebo bezchybné zařazení v HR.');
    // Nova smena na jine MAIN vyzaduje prepinac; ani uprava existujici smeny nesmi prekrocit oblast.
    cb_smeny_planovani_main_overit($candidate, !empty($plan['bez_ohledu_na_pobocku']) || $editing);
    // Dostupnost podle požadavku řadí nabídku, ale neomezuje zápis. Auditní příznak popisuje skutečný interval.
    $ignore = !cb_smeny_planovani_pozadavek_odpovida($candidate,$interval);
    foreach($plan['blocks'] as $row) if(($row['klic_slotu'] ?? '')===$columnKey && (int)$row['id_smeny_smena']!==(int)($oldShift['id_smeny_smena'] ?? 0) && $row['zacatek']<$interval['konec'] && $interval['zacatek']<$row['konec']) throw new CbUserVisibleException('V tomto sloupci už je pro zvolený čas naplánovaná směna. Přidejte další sloupec.');
    $key = $oldShift['klic_smeny'] ?? bin2hex(random_bytes(16));
    cb_smeny_planovani_kolize($db,$plan,$idPerson,$interval['zacatek'],$interval['konec'],$editing?$key:'');
    if ($editing) {
        cb_smeny_planovani_sql($db,'UPDATE smeny_smena SET id_slot=?,klic_slotu=?,zacatek=?,konec=?,bez_ohledu_na_pozadavky=?,ulozil_id_person=?,ulozeno=NOW() WHERE id_smeny_smena=? AND id_smeny_rozpis=? AND verze=?','isssiiiii',[$interval['id_slot'],$columnKey,$interval['zacatek'],$interval['konec'],(int)$ignore,$plannerId,(int)$oldShift['id_smeny_smena'],(int)$plan['id_smeny_rozpis'],(int)$plan['pracovni_verze']])->close();
    } else {
        cb_smeny_planovani_sql($db, 'INSERT INTO smeny_smena (id_smeny_rozpis,verze,klic_smeny,klic_slotu,id_person,id_slot,zacatek,konec,bez_ohledu_na_pozadavky,ulozil_id_person) VALUES (?,?,?,?,?,?,?,?,?,?)', 'iissiissii',[(int)$plan['id_smeny_rozpis'],(int)$plan['pracovni_verze'],$key,$columnKey,$idPerson,$interval['id_slot'],$interval['zacatek'],$interval['konec'],(int)$ignore,$plannerId])->close();
    }
    // ID nově vložené směny zachytíme před insertem auditního záznamu.
    $savedShiftId=$editing?(int)$oldShift['id_smeny_smena']:(int)$db->insert_id;
    cb_smeny_audit_zapis($db,$plannerId,$editing?'zmenena_smena':'pridana_smena','rozpis',(int)$plan['id_smeny_rozpis'],$oldShift,['id_smeny_smena'=>$savedShiftId,'klic'=>$key,'id_person'=>$idPerson]+$interval);
}

/** Odebere pouze řádek pracovní kopie, nikdy původní publikovanou směnu. */
function cb_smeny_planovani_odebrat(mysqli $db, array $plan, int $idShift, int $plannerId): void
{
    if ($plan['stav'] !== 'rozpracovany') throw new CbUserVisibleException('Nejprve otevřete týden k úpravám.');
    $shift = null;
    foreach ($plan['blocks'] as $row) if ((int)$row['id_smeny_smena'] === $idShift) $shift = $row;
    if ($shift === null) throw new CbUserVisibleException('Směna už není v této pracovní verzi. Obnovte stránku.');
    cb_smeny_planovani_sql($db, 'SELECT id_person FROM hr_person WHERE id_person=? FOR UPDATE', 'i',[(int)$shift['id_person']])->close();
    cb_smeny_planovani_sql($db, 'DELETE FROM smeny_smena WHERE id_smeny_smena=? AND id_smeny_rozpis=? AND verze=?', 'iii',[$idShift,(int)$plan['id_smeny_rozpis'],(int)$plan['pracovni_verze']])->close();
    cb_smeny_audit_zapis($db,$plannerId,'odebrana_smena','rozpis',(int)$plan['id_smeny_rozpis'],$shift,null);
}
