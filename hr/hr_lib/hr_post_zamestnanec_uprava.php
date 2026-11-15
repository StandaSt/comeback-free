<?php
declare(strict_types=1);

/* Audit HR se potvrzuje spolecne se zmenou; neuspesny pokus zustava odlisnou udalosti. */
require_once __DIR__ . '/hr_audit.php';
require_once __DIR__.'/hr_casove_zmeny.php';
require_once __DIR__.'/hr_pracovni_vztah_pravidla.php';
require_once __DIR__.'/hr_dokumenty_upload.php';

// Společná místa a MAIN se uzavírají až podle konce všech platných vztahů osoby.
require_once __DIR__ . '/../../common/lib/hr_pracoviste_main.php';

/*
 * Ucel souboru: Zpracuje ulozeni zakladnich udaju a pracovniho pomeru zamestnance.
 * Soubor nema HTML vystup a po zpracovani vraci uzivatele zpet na kartu zamestnance.
 * Pred kazdym ulozenim kontroluje cil podle jednotneho osobniho rozsahu HR.
 * Novy vztah nevyzaduje predchozi vztah; prekryv HPP uzavre az po potvrzeni presnych intervalu.
 * Ulozeni ponechava kartu v editaci; odchod do jine zalozky ji ukonci.
 * Ukonceni potvrzuje i nepovinne dokumenty v jedne transakci s auditem.
 * Ukončení jedné smlouvy zachová přiřazení pro ostatní vztahy a oznámí, které dále trvají.
 */
require_once __DIR__ . '/../hr_db/hr_zamestnanci_pristup.php';

/**
 * Ulozi vsechny editovane zakladni udaje jedne karty zamestnance.
 */
function hr_post_zamestnanec_uprava(mysqli $db, int $zadalUser): void
{
    $idPerson = (int)($_POST['id_person'] ?? 0);
    try {
        if (!cb_pravo_ma(307)) {
            throw new CbUserVisibleException('Nemáte právo upravit zaměstnance.');
        }
        hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);
        hr_update_employee_basic_data($db, $idPerson, $_POST, $zadalUser);
        $message = 'Karta zaměstnance byla uložena.';
        hr_audit_form_finish(
            cb_root_url('index.php?m=hr&page=zamestnanec&id=' . rawurlencode((string)$idPerson) . '&sekce=osobni_udaje&upravit=1'),
            true,
            $message
        );
    } catch (Throwable $e) {
        $_SESSION['hr_edit_input'] = $_POST;
        hr_audit_form_finish(
            cb_root_url('index.php?m=hr&page=zamestnanec&id=' . rawurlencode((string)$idPerson) . '&sekce=osobni_udaje&upravit=1'),
            false,
            cb_hr_chyba_text($e, 'Uložení karty zaměstnance', ['table' => 'hr_person']),
            $_POST
        );
    }
}

/**
 * Prida samostatny vztah nebo upravi konkretni vztah vcetne uvazku, mzdy a benefitu atomicky.
 */
function hr_post_pracovni_pomer_uprava(mysqli $db, bool $novyVztah = false): void
{
    $idPerson = (int)($_POST['id_person'] ?? 0);
    try {
        $zadalUser = hr_current_user_id();
        if ($zadalUser <= 0) {
            throw new CbUserVisibleException('Přihlášení vypršelo. Přihlaste se prosím znovu.');
        }
        if (!cb_pravo_ma(307)) {
            throw new CbUserVisibleException('Nemáte právo upravit pracovní poměr.');
        }
        hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);
        $typ = (int)($_POST['id_pracovni_vztah_typ'] ?? 0);
        $nastupInput = str_replace(',', '.', trim((string)($_POST['datum_nastupu'] ?? '')));
        $nastupDate = DateTimeImmutable::createFromFormat('!d.m.Y', $nastupInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!in_array($typ, [1, 2, 3, 5], true) || $nastupDate === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $nastupDate->format('d.m.Y') !== $nastupInput) {
            throw new CbUserVisibleException('Vyplňte platný typ vztahu a datum nástupu ve formátu DD.MM.RRRR.');
        }
        [$uvazek, $hodin] = hr_pracovni_pomer_uvazek_z_postu($typ, $_POST);
        [$mzdaTyp, $mzdaCastka] = hr_pracovni_pomer_mzda_z_postu($_POST);
        $benefity = hr_pracovni_pomer_benefity_z_postu($db, $_POST);
        $nastup = $nastupDate->format('Y-m-d');
        $platnostOd = hr_pracovni_pomer_datum_z_postu((string)($_POST['platnost_od'] ?? ''), 'datum platnosti');
        if ($platnostOd < $nastup) {
            throw new CbUserVisibleException('Datum platnosti nesmí být před datem nástupu.');
        }
        hr_casove_schema_vyzaduj($db);
        hr_audit_transaction_begin($db);
        cb_hr_osobu_zamkni($db,$idPerson);
        // Upravujeme hodnoty platne k zadanemu dni; dnesni verze mohou byt odlisne.
        $vybranyVztah=$novyVztah ? 0 : (int)($_POST['id_pracovni_vztah']??0);
        if (!$novyVztah && $vybranyVztah<=0) throw new CbUserVisibleException('Vyberte pracovní vztah k úpravě.');
        $current = $novyVztah ? null : hr_fetch_employee_work_relation($db, $idPerson,$platnostOd,$vybranyVztah);
        if (!$novyVztah && !$current) $current=hr_fetch_employee_work_relation($db,$idPerson,null,$vybranyVztah);
        if (!$novyVztah && !$current) {
            $stmt=$db->prepare('SELECT datum_nastupu FROM hr_pracovni_vztah WHERE id_person=? AND (?=0 OR id_pracovni_vztah=?) AND platny=1 AND zruseno IS NULL ORDER BY datum_nastupu DESC LIMIT 1');
            $stmt->bind_param('iii',$idPerson,$vybranyVztah,$vybranyVztah); $stmt->execute(); $last=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($last) $current=hr_fetch_employee_work_relation($db,$idPerson,$last['datum_nastupu'],$vybranyVztah);
        }
        if (!$novyVztah && !is_array($current)) {
            throw new CbUserVisibleException('Aktuální pracovní poměr nebyl nalezen.');
        }
        // Zmena typu nesmi potichu ukoncit soubezne DPP nebo DPC; dalsi typ patri do pridani.
        if (!$novyVztah && (int)$current['id_pracovni_vztah_typ']!==$typ) {
            throw new CbUserVisibleException('Jiný typ vztahu přidejte v bloku Přidat pracovní vztah. Stávající vztah tím zůstane zachován.');
        }
        $verzeOsoby=hr_casove_verze($db,'hr_pracovni_vztah',$idPerson);
        if ($typ===1) {
            $prekryvy=hr_pracovni_hpp_prekryvy($verzeOsoby,$nastup,$novyVztah ? null : ($current['datum_ukonceni']??null),$vybranyVztah);
            if ($prekryvy!==[] && ((string)($_POST['potvrdit_hpp']??'')!=='1'
                || !hash_equals(hr_pracovni_hpp_otisk($prekryvy),(string)($_POST['potvrzene_hpp']??'')))) {
                throw new CbUserVisibleException('Nový HPP se překrývá s evidovaným HPP. Obnovte kartu a potvrďte ukončení předchozího HPP (případně zrušení budoucího HPP).');
            }
            // Zamek osoby chrani kontrolu i uzavreni pred soubeznym zalozenim druheho HPP.
            $pred=(new DateTimeImmutable($nastup))->modify('-1 day')->format('Y-m-d');
            foreach ($prekryvy as $vztah) hr_casovy_interval_uzavrit($db,'hr_pracovni_vztah','id_pracovni_vztah',
                ['id'=>(int)$vztah['id_pracovni_vztah'],'storno'=>$vztah['datum_nastupu']>=$nastup,'pred'=>$pred],$zadalUser);
        }
        if ($novyVztah) {
            $odVztahu=$nastup;
            $stmt=$db->prepare('INSERT INTO hr_pracovni_vztah (id_person,id_pracovni_vztah_typ,datum_nastupu,id_user_zadal,vytvoreno,platny) VALUES (?,?,?,?,NOW(),1)');
            $stmt->bind_param('iisi',$idPerson,$typ,$nastup,$zadalUser); $stmt->execute(); $relationId=(int)$db->insert_id; $stmt->close();
            $current=['id_pracovni_vztah'=>0,'uvazek'=>null,'hodin_tydne'=>null,'id_mzda_typ'=>null,'mzda_castka'=>null];
        } elseif ((string)$current['datum_nastupu'] !== $nastup) {
            $oldRelationId = (int)$current['id_pracovni_vztah'];
            // Posun data verzuje pouze vybrany vztah; jiny typ se zaklada samostatne.
            $odVztahu=$nastup;
            // DPP a DPC mohou soubezne existovat; zmena patri pouze vybranemu vztahu.
            $verzeVztahu=array_values(array_filter(hr_casove_verze($db,'hr_pracovni_vztah',$idPerson),static fn($v)=>(int)$v['id_pracovni_vztah']===$oldRelationId));
            $planVztahu=cb_hr_casovy_plan($verzeVztahu,$odVztahu,'id_pracovni_vztah','datum_nastupu','datum_ukonceni');
            // Posun zacatku dosud budouciho vztahu je oprava jeho planu, nikoli druhy soubezny vztah.
            if ($planVztahu['id']===null && $odVztahu<$current['datum_nastupu']) {
                $planVztahu['id']=$oldRelationId;
                $planVztahu['storno']=true;
                $planVztahu['do']=$current['datum_ukonceni'];
            }
            hr_casovy_interval_uzavrit($db,'hr_pracovni_vztah','id_pracovni_vztah',$planVztahu,$zadalUser);
            $stmt = $db->prepare('INSERT INTO hr_pracovni_vztah (id_person, id_pracovni_vztah_typ, datum_nastupu, datum_ukonceni, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, NOW(), 1)');
            $stmt->bind_param('iissi', $idPerson, $typ, $odVztahu, $planVztahu['do'], $zadalUser);
            $stmt->execute();
            $relationId = (int)$db->insert_id;
            $stmt->close();
        } else {
            $relationId = (int)$current['id_pracovni_vztah'];
        }

        $currentWorkloadCode = $current['uvazek'] === null ? null : (int)$current['uvazek'];
        $currentHours = $current['hodin_tydne'] === null ? null : (float)$current['hodin_tydne'];
        $workloadChanged = $currentWorkloadCode !== $uvazek
            || $currentHours !== $hodin
            || $relationId !== (int)$current['id_pracovni_vztah'];

        if ($workloadChanged) {
            $planUvazek=cb_hr_casovy_plan(hr_casove_verze($db,'hr_pracovni_uvazek',$relationId),$platnostOd,'id_pracovni_uvazek');
            hr_casovy_interval_uzavrit($db,'hr_pracovni_uvazek','id_pracovni_uvazek',$planUvazek,$zadalUser);
            $stmt = $db->prepare('INSERT INTO hr_pracovni_uvazek (id_pracovni_vztah, uvazek, hodin_tydne, platnost_od, platnost_do, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, ?, NOW(), 1)');
            $stmt->bind_param('iddssi', $relationId, $uvazek, $hodin, $platnostOd, $planUvazek['do'], $zadalUser);
            $stmt->execute();
            $stmt->close();
        }

        $currentSalaryType = $current['id_mzda_typ'] === null ? null : (int)$current['id_mzda_typ'];
        $currentSalaryAmount = $current['mzda_castka'] === null ? null : (int)$current['mzda_castka'];
        $salaryChanged = $currentSalaryType !== $mzdaTyp
            || $currentSalaryAmount !== $mzdaCastka
            || $relationId !== (int)$current['id_pracovni_vztah'];
        if ($salaryChanged) {
            $planMzda=cb_hr_casovy_plan(hr_casove_verze($db,'hr_mzda',$relationId),$platnostOd,'id_mzda');
            hr_casovy_interval_uzavrit($db,'hr_mzda','id_mzda',$planMzda,$zadalUser);
            $stmt = $db->prepare('INSERT INTO hr_mzda (id_pracovni_vztah, id_mzda_typ, castka, platnost_od, platnost_do, id_user_zadal, vytvoreno, platny) VALUES (?, ?, ?, ?, ?, ?, NOW(), 1)');
            $stmt->bind_param('iiissi', $relationId, $mzdaTyp, $mzdaCastka, $platnostOd, $planMzda['do'], $zadalUser);
            $stmt->execute();
            $stmt->close();
        }

        $currentBenefits=hr_fetch_employee_work_benefit_ids($db,$relationId,$platnostOd);
        // Kazdy benefit ma vlastni interval, pridani ani odebrani neprepise dalsi plan.
        foreach(array_unique(array_merge($currentBenefits,$benefity)) as $idBenefit) {
            if(in_array($idBenefit,$currentBenefits,true)===in_array($idBenefit,$benefity,true)) continue;
            $plan=cb_hr_casovy_plan(hr_casove_verze($db,'hr_benefit',$relationId,$idBenefit),$platnostOd,'id_benefit');
            hr_casovy_interval_uzavrit($db,'hr_benefit','id_benefit',$plan,$zadalUser);
            if(in_array($idBenefit,$benefity,true)) {
                $stmt=$db->prepare('INSERT INTO hr_benefit(id_pracovni_vztah,id_cis_benefit,platnost_od,platnost_do,id_user_zadal,vytvoreno,platny) VALUES(?,?,?,?,?,NOW(),1)');
                $stmt->bind_param('iissi',$relationId,$idBenefit,$platnostOd,$plan['do'],$zadalUser); $stmt->execute(); $stmt->close();
            }
        }
        if($relationId!==(int)$current['id_pracovni_vztah']) hr_casova_aktivace_naplanovat($db,$idPerson,$odVztahu);
        // Pracovni vztah, uvazek a mzda patri mezi povinne casti kompletni karty.
        hr_casovy_stav_obnovit($db,$idPerson,$zadalUser);
        hr_audit_transaction_commit($db);
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson).'&vztah='.$relationId.'&hr_den='.rawurlencode($platnostOd), true,
            $novyVztah ? 'Pracovní vztah byl přidán.' : 'Pracovní poměr byl uložen.');
    } catch (Throwable $e) {
        try { hr_audit_transaction_rollback($db); } catch (Throwable $ignored) {}
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), false, cb_hr_chyba_text($e, 'Uložení pracovního poměru', ['table' => 'hr_pracovni_vztah']), $_POST);
    }
}

/**
 * Pripravi kod uvazku a pocet hodin z formulare podle typu pracovniho vztahu.
 */
function hr_pracovni_pomer_uvazek_z_postu(int $typ, array $input): array
{
    if ($typ === 2) {
        return [null, null];
    }
    if ($typ === 3) {
        return [0, hr_pracovni_pomer_hodiny_z_postu($input, 60.0)];
    }

    $uvazek = (int)($input['uvazek'] ?? -1);
    $pevneHodiny = [1 => 40.0, 2 => 20.0, 4 => 10.0];
    if (isset($pevneHodiny[$uvazek])) {
        return [$uvazek, $pevneHodiny[$uvazek]];
    }
    if ($uvazek !== 0) {
        throw new CbUserVisibleException('Vyberte platný úvazek.');
    }
    return [0, hr_pracovni_pomer_hodiny_z_postu($input, 99.5)];
}

/**
 * Overi pocet hodin: jen cele hodiny nebo pulhodiny v povolenem rozsahu.
 */
function hr_pracovni_pomer_hodiny_z_postu(array $input, float $maximum): float
{
    $hodin = str_replace(',', '.', trim((string)($input['hodin_tydne'] ?? '')));
    if (!preg_match('/^\d+(?:\.[05])?$/', $hodin)) {
        throw new CbUserVisibleException('Počet hodin týdně musí být celý nebo půlhodinový.');
    }
    $value = (float)$hodin;
    if ($value <= 0 || $value > $maximum) {
        throw new CbUserVisibleException('Počet hodin týdně musí být vyšší než 0 a nejvýše ' . str_replace('.', ',', (string)$maximum) . '.');
    }
    return $value;
}

/**
 * Overi typ a celou korunovou castku mzdy z formulare.
 */
function hr_pracovni_pomer_mzda_z_postu(array $input): array
{
    $typ = (int)($input['id_mzda_typ'] ?? 0);
    $castka = trim((string)($input['mzda_castka'] ?? ''));
    if (!in_array($typ, [1, 2], true) || !ctype_digit($castka) || $castka === '0' || strlen($castka) > 10 || (strlen($castka) === 10 && $castka > '4294967295')) {
        throw new CbUserVisibleException('Vyplňte platný typ mzdy a částku v celých Kč.');
    }
    return [$typ, (int)$castka];
}

/**
 * Overi vybrane benefity proti aktualne aktivnimu ciselniku.
 */
function hr_pracovni_pomer_benefity_z_postu(mysqli $db, array $input): array
{
    $benefity = $input['benefity'] ?? [];
    if (!is_array($benefity)) {
        throw new CbUserVisibleException('Výběr benefitů není platný.');
    }

    $selected = [];
    foreach ($benefity as $benefit) {
        if (!is_scalar($benefit) || !ctype_digit((string)$benefit) || (int)$benefit <= 0) {
            throw new CbUserVisibleException('Výběr benefitů není platný.');
        }
        $selected[(int)$benefit] = true;
    }
    $ids = array_keys($selected);
    sort($ids);

    $allowed = [];
    foreach (hr_fetch_active_benefits($db) as $benefit) {
        $allowed[(int)$benefit['id']] = true;
    }
    foreach ($ids as $idBenefit) {
        if (!isset($allowed[$idBenefit])) {
            throw new CbUserVisibleException('Vybraný benefit již není aktivní.');
        }
    }

    return $ids;
}

/** Ulozi nove preruseni aktualniho pracovniho pomeru. */
function hr_post_pracovni_preruseni_ulozit(mysqli $db, int $zadalUser): void
{
    $idPerson = (int)($_POST['id_person'] ?? 0);
    try {
        if (!cb_pravo_ma(307)) {
            throw new CbUserVisibleException('Nemáte právo upravit pracovní poměr.');
        }
        hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);
        $idVztah = hr_pracovni_vztah_z_postu($db, $idPerson);
        $idTyp = (int)($_POST['id_pracovni_preruseni_typ'] ?? 0);
        $datumOd = hr_pracovni_pomer_datum_z_postu((string)($_POST['datum_od'] ?? ''), 'datum začátku přerušení');
        $datumDoInput = trim((string)($_POST['datum_do'] ?? ''));
        $datumDo = $datumDoInput === '' ? null : hr_pracovni_pomer_datum_z_postu($datumDoInput, 'datum konce přerušení');
        $poznamka = trim((string)($_POST['poznamka'] ?? ''));
        if ($datumDo !== null && $datumDo < $datumOd) {
            throw new CbUserVisibleException('Datum konce přerušení nesmí být před datem začátku.');
        }
        $stmt = $db->prepare('SELECT id_pracovni_preruseni_typ FROM hr_cis_pracovni_preruseni_typ WHERE id_pracovni_preruseni_typ = ? AND aktivni = 1 LIMIT 1');
        $stmt->bind_param('i', $idTyp);
        $stmt->execute();
        $typ = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($typ)) {
            throw new CbUserVisibleException('Vyberte platný typ přerušení.');
        }
        $stmt = $db->prepare('SELECT id_pracovni_preruseni FROM hr_pracovni_preruseni WHERE id_pracovni_vztah = ? AND (datum_do IS NULL OR datum_do >= ?) AND (? IS NULL OR datum_od <= ?) LIMIT 1');
        $stmt->bind_param('isss', $idVztah, $datumOd, $datumDo, $datumDo);
        $stmt->execute();
        $overlap = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($overlap)) {
            throw new CbUserVisibleException('Přerušení se nesmí překrývat s již evidovaným přerušením.');
        }
        $stmt = $db->prepare('INSERT INTO hr_pracovni_preruseni (id_pracovni_vztah, id_pracovni_preruseni_typ, datum_od, datum_do, poznamka, id_user_zadal, vytvoreno) VALUES (?, ?, ?, ?, ?, ?, NOW())');
        $stmt->bind_param('iisssi', $idVztah, $idTyp, $datumOd, $datumDo, $poznamka, $zadalUser);
        $stmt->execute();
        $stmt->close();
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), true, 'Přerušení pracovního poměru bylo uloženo.');
    } catch (Throwable $e) {
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), false, cb_hr_chyba_text($e, 'Uložení přerušení pracovního poměru', ['table' => 'hr_pracovni_preruseni']), $_POST);
    }
}

/** Uzavre dosud otevrene preruseni pracovniho pomeru. */
function hr_post_pracovni_preruseni_uzavrit(mysqli $db, int $zadalUser): void
{
    $idPerson = (int)($_POST['id_person'] ?? 0);
    try {
        if (!cb_pravo_ma(307)) {
            throw new CbUserVisibleException('Nemáte právo upravit pracovní poměr.');
        }
        hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);
        $idPreruseni = (int)($_POST['id_pracovni_preruseni'] ?? 0);
        $datumDo = hr_pracovni_pomer_datum_z_postu((string)($_POST['datum_do'] ?? ''), 'datum konce přerušení');
        $stmt = $db->prepare('SELECT pp.datum_od FROM hr_pracovni_preruseni pp INNER JOIN hr_pracovni_vztah pv ON pv.id_pracovni_vztah = pp.id_pracovni_vztah WHERE pp.id_pracovni_preruseni = ? AND pv.id_person = ? AND pp.datum_do IS NULL LIMIT 1');
        $stmt->bind_param('ii', $idPreruseni, $idPerson);
        $stmt->execute();
        $preruseni = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($preruseni) || $datumDo < (string)$preruseni['datum_od']) {
            throw new CbUserVisibleException('Datum konce přerušení není platný.');
        }
        $stmt = $db->prepare('UPDATE hr_pracovni_preruseni SET datum_do = ?, id_user_zadal = ? WHERE id_pracovni_preruseni = ?');
        $stmt->bind_param('sii', $datumDo, $zadalUser, $idPreruseni);
        $stmt->execute();
        $stmt->close();
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), true, 'Přerušení pracovního poměru bylo uzavřeno.');
    } catch (Throwable $e) {
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), false, cb_hr_chyba_text($e, 'Uzavření přerušení pracovního poměru', ['table' => 'hr_pracovni_preruseni']), $_POST);
    }
}

/** Eviduje ukonceni a nepovinne dokumenty spolecne; chyba souboru ci auditu vraci cely zapis. */
function hr_post_pracovni_pomer_ukoncit(mysqli $db, int $zadalUser): void
{
    $idPerson = (int)($_POST['id_person'] ?? 0);
    $documentPaths=[];
    try {
        if (!cb_pravo_ma(307)) {
            throw new CbUserVisibleException('Nemáte právo ukončit pracovní poměr.');
        }
        hr_zamestnanci_vyzaduj_osobu($db, $zadalUser, $idPerson);
        $idVztah = hr_pracovni_vztah_z_postu($db, $idPerson);
        $idTyp = (int)($_POST['id_pracovni_ukonceni_typ'] ?? 0);
        $datumOznameniInput = trim((string)($_POST['datum_oznameni'] ?? ''));
        $datumOznameni = $datumOznameniInput === '' ? null : hr_pracovni_pomer_datum_z_postu($datumOznameniInput, 'datum oznámení');
        $datumUkonceni = hr_pracovni_pomer_datum_z_postu((string)($_POST['datum_ukonceni'] ?? ''), 'datum ukončení');
        $poznamka = trim((string)($_POST['poznamka'] ?? ''));
        $stmt = $db->prepare('SELECT datum_nastupu, datum_ukonceni FROM hr_pracovni_vztah WHERE id_pracovni_vztah = ? AND id_person = ? AND platny = 1 LIMIT 1');
        $stmt->bind_param('ii', $idVztah, $idPerson);
        $stmt->execute();
        $vztah = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($vztah) || $datumUkonceni < (string)$vztah['datum_nastupu']) {
            throw new CbUserVisibleException('Datum ukončení musí být v den nástupu nebo později.');
        }
        if ($datumOznameni !== null && $datumOznameni > $datumUkonceni) {
            throw new CbUserVisibleException('Datum oznámení nesmí být po datu ukončení.');
        }
        $stmt = $db->prepare('SELECT id_pracovni_ukonceni_typ FROM hr_cis_pracovni_ukonceni_typ WHERE id_pracovni_ukonceni_typ = ? AND aktivni = 1 LIMIT 1');
        $stmt->bind_param('i', $idTyp);
        $stmt->execute();
        $typ = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($typ)) {
            throw new CbUserVisibleException('Vyberte platný důvod ukončení.');
        }
        hr_casove_schema_vyzaduj($db);
        $documents=hr_dokumenty_vyber($idPerson,$zadalUser,'hr_pracovni_pomer_ukoncit',0);
        hr_audit_transaction_begin($db);
        cb_hr_osobu_zamkni($db,$idPerson);
        // Vztahy čteme až pod zámkem osoby, aby souběžné ukončení rozhodovalo nad aktuálními smlouvami.
        $vztahyPred = hr_fetch_employee_work_relations($db, $idPerson);
        $ukoncovany = null;
        foreach ($vztahyPred as $vztah) {
            if ((int)$vztah['id_pracovni_vztah'] === $idVztah) $ukoncovany = $vztah;
        }
        if ($ukoncovany === null) throw new CbUserVisibleException('Pracovní vztah již není platný. Obnovte kartu zaměstnance.');
        $stmt = $db->prepare('INSERT INTO hr_pracovni_ukonceni (id_pracovni_vztah, id_pracovni_ukonceni_typ, datum_oznameni, datum_ukonceni, poznamka, id_user_zadal, vytvoreno) VALUES (?, ?, ?, ?, ?, ?, NOW())');
        $stmt->bind_param('iisssi', $idVztah, $idTyp, $datumOznameni, $datumUkonceni, $poznamka, $zadalUser);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('UPDATE hr_pracovni_vztah SET datum_ukonceni = ? WHERE id_pracovni_vztah = ?');
        $stmt->bind_param('si', $datumUkonceni, $idVztah);
        $stmt->execute();
        $stmt->close();
        $vztahyPo = hr_fetch_employee_work_relations($db, $idPerson);
        $konecPrirazeni = hr_pracovni_konec_prirazeni($vztahyPo);
        // MAIN a místo patří osobě, nikoli jedné smlouvě; otevřená i budoucí smlouva je musí zachovat.
        foreach ($konecPrirazeni === null ? [] : ['hr_misto_vykonu_prace','hr_pracoviste_main'] as $tabulka) {
            $stmt = $db->prepare("UPDATE {$tabulka} SET platny=0,zruseno=NOW() WHERE id_person=? AND platny=1 AND platnost_od>?");
            $stmt->bind_param('is', $idPerson, $konecPrirazeni);
            $stmt->execute();
            $stmt->close();
            $stmt = $db->prepare("UPDATE {$tabulka} SET platnost_do=? WHERE id_person=? AND platny=1 AND zruseno IS NULL AND (platnost_do IS NULL OR platnost_do>?)");
            $stmt->bind_param('sis', $konecPrirazeni, $idPerson, $konecPrirazeni);
            $stmt->execute();
            $stmt->close();
        }
        hr_casovy_stav_obnovit($db,$idPerson,$zadalUser);
        // Výsledek odlišuje konec vybrané smlouvy od skutečné aktivity zaměstnance dnes.
        $stavOsoby = hr_casovy_stav_snimnout($db, $idPerson);
        $dnes = cb_hr_den();
        $pokracuji = array_values(array_filter($vztahyPo, static fn(array $v): bool =>
            (int)$v['id_pracovni_vztah'] !== $idVztah && $v['datum_nastupu'] <= $dnes
            && (empty($v['datum_ukonceni']) || $v['datum_ukonceni'] >= $dnes)));
        $message = 'Pracovní vztah ' . $ukoncovany['vztah'] . ' byl ukončen k ' . hr_format_date($datumUkonceni) . '.';
        if ((int)$stavOsoby['aktivni'] !== 1) {
            $message .= ' Zaměstnanec je neaktivní.';
        } elseif ($pokracuji !== []) {
            $message .= ' Zaměstnanec zůstává aktivní — pokračuje ' . implode(', ', array_unique(array_column($pokracuji, 'vztah'))) . '.';
        } elseif ($datumUkonceni >= $dnes) {
            $message .= ' Zaměstnanec zůstává aktivní do dne ukončení včetně.';
        } else {
            $message .= ' Zaměstnanec již nemá aktuální pracovní vztah.';
        }
        if ($documents) {
            $documentType=$db->query("SELECT id_dokument_typ FROM hr_cis_dokument_typ WHERE kod_souboru='ukonceni_vztahu' AND aktivni=1")->fetch_assoc();
            hr_dokumenty_uloz($db,$idPerson,$zadalUser,$documents,(int)($documentType['id_dokument_typ']??0),$documentPaths);
        }
        hr_audit_transaction_commit($db);
        // Soubory potvrdime az s auditem; jeho selhani se tak vrati do stejneho catch jako chyba DB.
        hr_audit_dokoncit($db,true,$message);
        hr_dokumenty_potvrd($documents);
        $documentPaths=[];
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), true, $message);
    } catch (Throwable $e) {
        try { hr_audit_transaction_rollback($db); } catch (Throwable $ignored) {}
        hr_dokumenty_vrat_soubory($documentPaths);
        hr_audit_form_finish(hr_pracovni_pomer_url($idPerson), false, cb_hr_chyba_text($e, 'Ukončení pracovního poměru', ['table' => 'hr_pracovni_ukonceni']), $_POST);
    }
}

function hr_pracovni_vztah_z_postu(mysqli $db, int $idPerson): int
{
    $idVztah = (int)($_POST['id_pracovni_vztah'] ?? 0);
    $stmt = $db->prepare('SELECT id_pracovni_vztah FROM hr_pracovni_vztah WHERE id_pracovni_vztah = ? AND id_person = ? AND platny = 1 LIMIT 1');
    $stmt->bind_param('ii', $idVztah, $idPerson);
    $stmt->execute();
    $vztah = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($vztah)) {
        throw new CbUserVisibleException('Pracovní poměr nebyl nalezen.');
    }
    return $idVztah;
}

function hr_pracovni_pomer_datum_z_postu(string $value, string $label): string
{
    $value = str_replace(',', '.', trim($value));
    $date = DateTimeImmutable::createFromFormat('!d.m.Y', $value);
    $errors = DateTimeImmutable::getLastErrors();
    // Jednociferny den i mesic jsou platny vstup; neexistujici datum se nesmi prelit do dalsiho mesice.
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D',$value,$parts) || !checkdate((int)($parts[2]??0),(int)($parts[1]??0),(int)($parts[3]??0)) || $date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        throw new CbUserVisibleException('Vyplňte platné ' . $label . ' ve formátu DD.MM.RRRR.');
    }
    return $date->format('Y-m-d');
}

// Spolecny navrat po ulozeni zachovava editaci vsech pracovnich bloku.
function hr_pracovni_pomer_url(int $idPerson): string
{
    return cb_root_url('index.php?m=hr&page=zamestnanec&id=' . rawurlencode((string)$idPerson) . '&sekce=pracovni_pomer&upravit=1');
}
