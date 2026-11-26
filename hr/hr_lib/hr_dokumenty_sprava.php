<?php
declare(strict_types=1);
/* Účel: Správa názvu, platnosti a obnovy příloh i společného číselníku typů. */

/** Při postupném nasazení zůstane původní čtení příloh dostupné i před migrací. */
function hr_dokumenty_sprava_pripravena(mysqli $db): bool
{
    static $connections;
    $connections ??= new WeakMap();
    return $connections[$db] ??= $db->query("SHOW COLUMNS FROM hr_dokument WHERE Field IN ('rok_dokumentu','datum_podpisu','id_user_odstranil')")->num_rows === 3;
}

/** Koncovka vychází ze skutečného názvu uloženého souboru. */
function hr_dokumenty_koncovka(string $filename): string
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return preg_match('/^[a-z0-9]{1,10}$/D', $ext) ? '.'.$ext : '';
}

/** Z názvu odebereme jen skutečnou koncovku, tečky uvnitř názvu zachováme. */
function hr_dokumenty_nazev_bez_koncovky(string $name, string $suffix): string
{
    return $suffix !== '' && str_ends_with(strtolower($name), $suffix) ? substr($name, 0, -strlen($suffix)) : $name;
}

/** Rok určuje personalista a příponu doplní server podle souboru. Ponechaný starší název nepřejmenováváme. */
function hr_dokumenty_metadata(array $input, string $suffix, ?string $currentName = null): array
{
    $rawName = $input['nazev_bez_koncovky'] ?? '';
    $maxLength = 200 - strlen($suffix);
    if (!is_string($rawName) || !mb_check_encoding($rawName, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/u', $rawName)) {
        throw new CbUserVisibleException('Název dokumentu nesmí obsahovat řídicí znaky.');
    }
    $base = trim($rawName);
    $sameName = $currentName !== null && $rawName === hr_dokumenty_nazev_bez_koncovky($currentName, $suffix);
    if (!$sameName && ($base === '' || mb_strlen($base) > $maxLength)) {
        throw new CbUserVisibleException('Zadejte název dokumentu o délce nejvýše '.$maxLength.' znaků bez koncovky.');
    }
    $name = $sameName ? $currentName : $base.$suffix;
    $year = filter_var($input['rok_dokumentu'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>2017,'max_range'=>(int)date('Y')]]);
    if ($year === false) throw new CbUserVisibleException('Vyberte rok dokumentu od roku 2017 do aktuálního roku.');
    $dates = [];
    foreach (['datum_podpisu'=>'Datum podpisu', 'platnost_od'=>'Platí od', 'platnost_do'=>'Platí do'] as $field=>$label) {
        $value = trim((string)($input[$field] ?? ''));
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($value !== '' && (!$parsed || $parsed->format('Y-m-d') !== $value || (int)$parsed->format('Y') < 1000)) {
            throw new CbUserVisibleException($label . ' musí být platné datum.');
        }
        $dates[$field] = $value === '' ? null : $value;
    }
    if ($dates['platnost_od'] && $dates['platnost_do'] && $dates['platnost_od'] > $dates['platnost_do']) {
        throw new CbUserVisibleException('Konec platnosti musí být stejný jako začátek nebo pozdější.');
    }
    return ['nazev'=>$name, 'rok'=>$year] + $dates;
}

/** Číselník nesmí zpřístupnit samotné vypnutí kontroly práva. */
function hr_dokumenty_ciselnik_ma_pravo(): bool
{
    return (int)($_SESSION['prava_stav'][321] ?? 0) === 1 && cb_pravo_ma(321);
}

/** Správa názvů funguje i na databázi, do které se pořadí typů ještě nedoplnilo. */
function hr_dokumenty_typy_ma_poradi(mysqli $db): bool
{
    static $connections;
    $connections ??= new WeakMap();
    return $connections[$db] ??= $db->query("SHOW COLUMNS FROM hr_cis_dokument_typ LIKE 'poradi'")->num_rows === 1;
}

/** Stejné pořadí mají správa číselníku, filtr a výběr typu na kartě zaměstnance. */
function hr_dokumenty_typy(mysqli $db): array
{
    $custom = hr_dokumenty_typy_ma_poradi($db);
    $column = $custom ? 'poradi' : 'NULL AS poradi';
    $order = $custom ? 'poradi IS NULL,poradi,' : '';
    return $db->query("SELECT id_dokument_typ,nazev,kod_souboru,aktivni,{$column}
        FROM hr_cis_dokument_typ ORDER BY {$order}nazev,id_dokument_typ")->fetch_all(MYSQLI_ASSOC);
}

/** Prohodí pouze současné sousedy. Stará stránka nemůže přesunout typ přes jiný řádek. */
function hr_dokumenty_typ_posunout(mysqli $db, int $id, int $adjacent, string $direction): void
{
    if (!hr_dokumenty_typy_ma_poradi($db)) throw new CbUserVisibleException('Řazení typů čeká na aktualizaci databáze.');
    if (!in_array($direction, ['nahoru','dolu'], true)) throw new CbUserVisibleException('Neplatný směr přesunu.');
    // HR audit před handlerem uzamyká číselník a potvrzuje změny společně se snímkem.
    $types = hr_dokumenty_typy($db);
    $ids = array_map('intval', array_column($types, 'id_dokument_typ'));
    $index = array_search($id, $ids, true);
    $neighbor = $index === false ? -1 : $index + ($direction === 'nahoru' ? -1 : 1);
    if ($index === false || $adjacent <= 0 || ($ids[$neighbor] ?? 0) !== $adjacent) {
        throw new CbUserVisibleException('Pořadí se mezitím změnilo. Obnovte správu typů a zkuste přesun znovu.');
    }
    [$ids[$index], $ids[$neighbor]] = [$ids[$neighbor], $ids[$index]];
    $positions = array_column($types, 'poradi', 'id_dokument_typ');
    $stmt = $db->prepare('UPDATE hr_cis_dokument_typ SET poradi=? WHERE id_dokument_typ=?');
    foreach ($ids as $offset=>$typeId) {
        $position = $offset + 1;
        if ((int)$positions[$typeId] === $position) continue;
        $stmt->bind_param('ii', $position, $typeId);
        $stmt->execute();
    }
    $stmt->close();
}

/** Změnu opakovaného požadavku nebo souběžného přepisu poznáme podle aktuálních metadat. */
function hr_dokumenty_revize(array $row): string
{
    $keys = ['nazev','id_dokument_typ','rok_dokumentu','datum_podpisu','platnost_od','platnost_do','zruseno','id_user_odstranil'];
    return hash('sha256', json_encode(array_map(static fn(string $key): ?string =>
        isset($row[$key]) ? (string)$row[$key] : null, $keys), JSON_THROW_ON_ERROR));
}

/** Mění jen dokument vybrané osoby a verze; u odstranění soubor zůstane v úložišti. */
function hr_post_dokument_sprava(mysqli $db, int $idUser, string $action): never
{
    $person = (int)($_POST['id_person'] ?? 0);
    $id = (int)($_POST['id_dokument'] ?? 0);
    $version = (int)($_POST['verze'] ?? 0);
    $url = cb_root_url('index.php?m=hr&page=zamestnanec&sekce=dokumenty&id='.$person);
    try {
        if (!cb_pravo_ma(301) || !cb_pravo_ma(307)) throw new CbUserVisibleException('Nemáte právo spravovat dokumenty zaměstnance.');
        hr_zamestnanci_vyzaduj_osobu($db, $idUser, $person);
        if (!hr_dokumenty_sprava_pripravena($db)) throw new CbUserVisibleException('Správa dokumentů čeká na aktualizaci databáze.');
        $stmt = $db->prepare('SELECT d.*,s.ulozeny_nazev FROM hr_dokument d
            LEFT JOIN hr_dokument_soubor s ON s.id_dokument=d.id_dokument AND s.verze=d.verze AND s.poradi=1
            WHERE d.id_person=? AND d.id_dokument=? AND d.verze=? AND d.platny=1 FOR UPDATE');
        $stmt->bind_param('iii', $person, $id, $version);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || !hash_equals(hr_dokumenty_revize($row), (string)($_POST['dokument_revize'] ?? ''))) {
            throw new CbUserVisibleException('Dokument se mezitím změnil. Obnovte kartu a zkontrolujte aktuální stav.');
        }
        if ($action === 'hr_zamestnanec_dokument_upravit') {
            if ($row['zruseno'] !== null) throw new CbUserVisibleException('Před úpravou dokument obnovte.');
            $values = hr_dokumenty_metadata($_POST, hr_dokumenty_koncovka((string)$row['ulozeny_nazev']), (string)$row['nazev']);
            $type = (int)($_POST['id_dokument_typ'] ?? 0);
            if ($type !== (int)$row['id_dokument_typ']) {
                $check = $db->prepare('SELECT id_dokument_typ FROM hr_cis_dokument_typ WHERE id_dokument_typ=? AND aktivni=1 FOR UPDATE');
                $check->bind_param('i', $type);
                $check->execute();
                $available = $check->get_result()->num_rows === 1;
                $check->close();
                if (!$available) throw new CbUserVisibleException('Vybraný typ již není dostupný.');
            }
            $stmt = $db->prepare('UPDATE hr_dokument SET nazev=?,id_dokument_typ=?,rok_dokumentu=?,datum_podpisu=?,platnost_od=?,platnost_do=? WHERE id_person=? AND id_dokument=? AND verze=?');
            $stmt->bind_param('siisssiii', $values['nazev'], $type, $values['rok'], $values['datum_podpisu'],
                $values['platnost_od'], $values['platnost_do'], $person, $id, $version);
            $message = 'Údaje dokumentu byly uloženy.';
        } elseif ($action === 'hr_zamestnanec_dokument_odstranit') {
            $stmt = $db->prepare('UPDATE hr_dokument SET zruseno=NOW(),id_user_odstranil=? WHERE id_person=? AND id_dokument=? AND verze=? AND zruseno IS NULL');
            $stmt->bind_param('iiii', $idUser, $person, $id, $version);
            $message = 'Dokument byl odstraněn. Obnovíte ho v přehledu odstraněných dokumentů.';
        } else {
            if (!$row['id_user_odstranil']) throw new CbUserVisibleException('Tento dokument nelze obnovit z karty zaměstnance.');
            $stmt = $db->prepare('UPDATE hr_dokument SET zruseno=NULL,id_user_odstranil=NULL WHERE id_person=? AND id_dokument=? AND verze=?');
            $stmt->bind_param('iii', $person, $id, $version);
            $message = 'Dokument byl obnoven.';
        }
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $error) {
        hr_audit_form_finish($url, false, cb_hr_chyba_text($error, 'Správa dokumentů zaměstnance'));
    }
    hr_audit_form_finish($url, true, $message);
}

/** Přejmenování zachová ID i technický kód, aby zůstaly použitelné vazby a importy. */
function hr_post_dokument_typ(mysqli $db, int $idUser): never
{
    $person = (int)($_POST['id_person'] ?? 0);
    $url = cb_root_url('index.php?m=hr&page=zamestnanec&sekce=dokumenty&sprava_typu=1&id='.$person);
    try {
        if (!hr_dokumenty_ciselnik_ma_pravo() || !cb_pravo_ma(301)) throw new CbUserVisibleException('Nemáte právo spravovat typy dokumentů.');
        hr_zamestnanci_vyzaduj_osobu($db, $idUser, $person);
        $id = (int)($_POST['id_dokument_typ'] ?? 0);
        if (isset($_POST['smer_poradi'])) {
            if ($id > 0) $url .= '#hr-doc-type-'.$id;
            hr_dokumenty_typ_posunout($db, $id, (int)($_POST['sousedni_typ'] ?? 0), (string)$_POST['smer_poradi']);
            hr_audit_form_finish($url, true, 'Pořadí typů dokumentů bylo uloženo.');
        }
        $name = trim((string)($_POST['nazev_typu'] ?? ''));
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120 || preg_match('/[\x00-\x1f\x7f]/u', $name)) {
            throw new CbUserVisibleException('Zadejte název typu dokumentu o délce nejvýše 120 znaků.');
        }
        $active = (int)isset($_POST['aktivni']);
        $check = $db->prepare('SELECT 1 FROM hr_cis_dokument_typ WHERE nazev=? AND id_dokument_typ<>? LIMIT 1');
        $check->bind_param('si', $name, $id);
        $check->execute();
        $duplicate = $check->get_result()->num_rows > 0;
        $check->close();
        if ($duplicate) throw new CbUserVisibleException('Typ s tímto názvem již existuje.');
        if ($id > 0) {
            $stmt = $db->prepare('UPDATE hr_cis_dokument_typ SET nazev=?,aktivni=? WHERE id_dokument_typ=?');
            $stmt->bind_param('sii', $name, $active, $id);
        } else {
            $code = 'vlastni_'.bin2hex(random_bytes(10));
            $stmt = $db->prepare('INSERT INTO hr_cis_dokument_typ (nazev,kod_souboru,aktivni) VALUES (?,?,1)');
            $stmt->bind_param('ss', $name, $code);
        }
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $error) {
        hr_audit_form_finish($url, false, cb_hr_chyba_text($error, 'Správa typů dokumentů'));
    }
    hr_audit_form_finish($url, true, 'Typ dokumentu byl uložen.');
}
