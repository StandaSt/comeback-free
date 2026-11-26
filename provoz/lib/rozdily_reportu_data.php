<?php
// Cte rozdily IS/Google vcetne vazeneho MT nad 4 minuty bez nevyrobenych storen, chybejicich reportu IS a poznamek; radi pobocky podle ID.
// Právo 223 omezuje nabídku i oba zdroje na vlastní firmu.
declare(strict_types=1);
require_once __DIR__.'/make_time.php';
require_once __DIR__.'/../../common/lib/pobocky_pravo_223.php';

/** Nove pravo ve starsi relaci nesmi rozbit menu ani umoznit pristup bez opravneni. */
function cb_rr_ma_pravo(): bool
{
    return array_key_exists(222, $_SESSION['prava_stav'] ?? []) && cb_pravo_ma(222);
}

/** Katalog pokryva vecne hodnoty hlavicky, pokladny, Restie a jednotlivych smen; technicka ID nesoucitame. */
function cb_rr_polozky(): array
{
    $items = [];
    // Definice je soucasne seznamem povolenych sloupcu pro SQL; vstup uzivatele se do nazvu nedostane.
    $add = static function (string $key, string $label, string $source, string $format, string $formula = '', bool $google = true, string $aggregate = 'sum') use (&$items): void {
        $items[$key] = compact('key', 'label', 'source', 'format', 'formula', 'google', 'aggregate');
    };
    $add('report', 'Uložené reporty', 'presence', 'i', 'Počet platných reportů za zvolený měsíc a pobočky. Párování podle pobočky a provozního dne; při více platných verzích se použije nejvyšší ID a zobrazí se upozornění.');
    foreach (['oteviral' => 'Otevíral', 'zaviral' => 'Zavíral', 'poznamka' => 'Poznámka'] as $key => $label) {
        $add($key, $label, 'report', 'text', '', true, 'none');
    }
    foreach (['hotovost'=>'Hotovost', 'terminal'=>'Terminál', 'stravenky'=>'Stravenky', 'vydaje_benzin'=>'PHM firemní auta', 'vydaje_auta'=>'PHM výroba', 'vydaje_suroviny'=>'Suroviny', 'vydaje_ostatni'=>'Ostatní'] as $key=>$label) {
        $add($key, $label, 'cash', 'p2');
    }
    $add('vydaje_phm_soukrome', 'PHM soukromé', 'cash', 'p2', 'Formulář sčítá náhrady PHM jednotlivých kurýrů a zaokrouhlí součet na celé Kč. Náhrada kurýra = (rozvozy Restia + ruční rozvozy) × sazba za rozvoz, pouze při vlastním voze. Zobrazuje se uložená částka.');
    $add('vydaje_doklady_ks', 'Doklady PHM', 'cash', 'i', 'Při uložení počet řádků kurýrů (slot 2) s náhradou PHM větší než nula.');
    $add('rozdil', 'Rozdíl pokladna', 'cash', 'p2', 'Wolt + Bolt + Foodora online + Web online + Wolt Drive cash + terminál + stravenky + hotovost + PHM firemní auta + PHM výroba + suroviny + ostatní výdaje + PHM soukromé − celková tržba. Foodora cash se samostatně nepřičítá. Výsledek se ukládá na dvě desetinná místa.');
    $base = 'Objednávky z Restie pro pobočku a provozní den podle data report v obj_casy. Storna jsou stavy canceled, rejected, expired, not_accepted a cancel_accepted. ';
    $add('trzba', 'Tržba', 'restia', 'p2', $base.'Součet cena_celk všech objednávek mimo storna.');
    $channels = [
        'wolt'=>['Wolt', 'Platforma wolt a platba jiná než cash.'],
        'bolt'=>['Bolt', 'Platforma bolt bez omezení platby.'],
        'damejidlo'=>['Foodora', 'Platforma foodora nebo damejidlo a platba jiná než cash.'],
        'web'=>['Web', 'Platforma generic a platba online.'],
        'wolt_cash'=>['Wolt Drive cash', 'Platforma generic nebo manual, doručení delivery, platba cash a přiřazený kurýr se jménem Wolt Kurýr.'],
        'dj_cash'=>['Foodora cash', 'Platforma foodora nebo damejidlo a platba cash.'],
    ];
    foreach ($channels as $key=>[$label,$condition]) {
        $add($key,$label,'restia','p2',$base.'Součet cena_celk bez storen. '.$condition);
        $add($key.'_obj',$label.' — objednávky','restia','i',$base.'Počet různých objednávek bez storen. '.$condition,false);
    }
    $add('col_pomer','COL','restia','pr','(Mzdové náklady + PHM firemní auta + PHM soukromé + počet Wolt Drive × sazba Wolt Drive) / (tržba / 1,12). Hodinová mzda = odpracované hodiny × náklad COL/hod. Fixní náklady se přičítají jednou denně podle MAIN pobočky, i bez směny. Mzdové sazby se vybírají k prvnímu dni měsíce reportu. Při tržbě bez DPH ≤ 0 je výsledek neurčený. Poměr se ukládá na šest desetinných míst.',true,'avg');
    $add('zrusene_obj_ks','Zrušené objednávky','restia','i',$base.'Počet objednávek ve stavech storna.');
    $add('zrusene_obj_kc','Zrušené objednávky — Kč','restia','p2',$base.'Součet cena_celk objednávek ve stavech storna.');
    $own = 'Vlastní kurýr: provider delivery a žádný z přiřazených kurýrů se nejmenuje Wolt Kurýr. ';
    $drive = 'Wolt Drive: provider delivery a alespoň jeden přiřazený kurýr se jmenuje Wolt Kurýr. ';
    $add('objednavky_nezrusene_ks','Nezrušené objednávky','restia','i',$base.'Počet různých objednávek mimo storna.');
    $add('nase_rozvozy_ks','Naše rozvozy','restia','i',$base.$own.'Počet přiřazených objednávek bez omezení konečného stavu, včetně storen.');
    $add('zpozdene_rozvozy_5_min','Naše rozvozy — zpoždění 5+ min','restia','i',$base.$own.'Bez storen, vyplněné časy slíbeného i skutečného doručení a TIMESTAMPDIFF(MINUTE, cas_slib, cas_doruc) ≥ 5.');
    $add('make_time_prumer_sec','Průměrný make time','restia','ms',cb_mt_popis().' Google zůstává původním historickým srovnáním; jeho měsíční průměr je vážený původním počtem objednávek.',true,'weighted');
    $add('woltdrive_ks','Wolt Drive — rozvozy','restia','i',$base.$drive.'Počet různých nezrušených objednávek.');
    $add('woltdrive_pozde_5_min','Wolt Drive — zpoždění nad 5 min','restia','i',$base.$drive.'Bez storen, vyplněné časy slíbeného i skutečného doručení a TIMESTAMPDIFF(MINUTE, cas_slib, cas_doruc) > 5 (celé minuty).');
    $add('woltdrive_zpozdene_ks','Wolt Drive — zpožděné celkem','restia','i','Při uložení se převezme woltdrive_late_count; pokud jej souhrn neposkytuje, uloží se stejný počet jako Wolt Drive — zpoždění nad 5 min.');
    $add('woltdrive_pozde_nase_vina','Wolt Drive — naše vina','restia','i','Při uložení se přebírá woltdrive_our_fault. Současný souhrn Restie tuto hodnotu nevytváří, proto zápis použije 0. Jde o popis současného kódu, nikoli doložení příčiny historické hodnoty.');
    foreach (['nase_rozvozy_pozde_pomer'=>['Naše rozvozy — podíl zpoždění','own_delivery_late_ratio'], 'doruceno_vcas_pomer'=>['Doručeno včas — podíl','delivered_on_time_ratio'], 'woltdrive_zpozdene_pomer'=>['Wolt Drive — podíl zpoždění','woltdrive_late_ratio']] as $key=>[$label,$input]) {
        $add($key,$label,'restia','pr','Při uložení se přebírá '.$input.'. Současný souhrn Restie tento poměr nevytváří, proto se uloží NULL (neurčeno). Starší uložené hodnoty se v tomto přehledu nepřepočítávají.',true,'avg');
    }
    $add('smeny','Odpracované směny','people','i','Počet uložených řádků osob ve všech slotech, včetně výroby. Přiřazení směn mezi zdroji podle ID osoby a slotu; nejdříve shodné intervaly, poté zbývající směny podle začátku a konce.');
    $add('odpracovano','Odpracované hodiny','people','hours','(Konec směny − začátek směny) v hodinách − délka pauzy. Při konci před začátkem se přidá 24 hodin. Ukládají se dvě desetinná místa. Porovnáváme každou směnu zvlášť, takže se rozdíly osob ani směn ve stejné hodnotě nevyruší.');
    foreach (['smena_od'=>'Začátky směn','smena_do'=>'Konce směn','pauza_od'=>'Začátky přestávek','pauza_do'=>'Konce přestávek'] as $key=>$label) {
        $add($key,$label,'people','time','',!str_starts_with($key,'pauza_'),'none');
    }
    $add('pauza','Přestávky — hodiny','people','hours','Při zadaném intervalu délka přestávky od–do uvnitř směny, jinak ručně zadaná historická délka. Ukládají se dvě desetinná místa.');
    $add('rozvozu_restia','Kurýři — rozvozy Restia','people','i','Počet přiřazených objednávek vlastního kurýra z Restie v provozním dni. Kurýr se páruje podle jména; uložení tento počet přebírá z formuláře.');
    $add('rozvozu_manual','Kurýři — ruční rozvozy','people','i');
    $add('rozvozu_celkem','Kurýři — rozvozy celkem','people','i','U kurýra (slot 2) rozvozy Restia + ručně doplněné rozvozy. U ostatních slotů se ukládá 0.');
    $add('vlastni_vuz','Vlastní vůz — směny','people','i');
    $add('vyplatit_phm','Kurýři — náhrady PHM','people','p2','Při vlastním voze (rozvozy Restia + ruční rozvozy) × sazba náhrady za rozvoz platná pro datum reportu; bez vlastního vozu 0. Formulář předává částku k uložení.');
    $add('sazba','Sazba uložená u směny','people','p2','Současný zápis denního reportu sloupec sazba nevyplňuje; zůstává výchozí hodnota databáze. Není to sazba z HR použitá pro výpočet COL.',false,'avg');
    return $items;
}

/** Rozsah je pevne rok 2026; neplatny filtr nesmi potichu rozsirit vyber na vsechny pobocky. */
function cb_rr_filtry(array $query): array
{
    $month = filter_var($query['rr_month'] ?? (new DateTimeImmutable('now',new DateTimeZone('Europe/Prague')))->format('n'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>12]]);
    $branch = filter_var($query['rr_branch'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $only=$query['rr_only']??'all';
    $pairs=filter_var($query['rr_pairs']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1]]);
    if ($month === false || $branch === false || $pairs === false || !in_array($only,['all','differences'],true)) { throw new InvalidArgumentException('Neplatný měsíc, pobočka nebo zobrazení položek.'); }
    $from = new DateTimeImmutable(sprintf('2026-%02d-01',$month));
    return ['month'=>$month,'branch'=>$branch,'only'=>$only,'pairs'=>$pairs===1,'from'=>$from->format('Y-m-d'),'to'=>$from->modify('+1 month')->format('Y-m-d')];
}

/** Oba zdroje nacitame hromadne, nikoli samostatnymi dotazy pro kazdy den nebo osobu. */
function cb_rr_nacti_zdroj(mysqli $db, array $filters, bool $google, array $items): array
{
    $base = $google ? 'reporty' : 'reporty_is';
    $where = 'platny=1'.($google ? ' AND zdroj=1' : '').' AND datum_reportu>=? AND datum_reportu<?';
    // Podmínka je součástí obou SQL zdrojů, před párováním a součty.
    $firm = cb_pobocky_223_firma($db, (int)($_SESSION['cb_user']['id_user'] ?? 0));
    if ($firm > 0) $where .= ' AND id_pob IN (SELECT id_pob FROM pobocka WHERE id_firma=' . $firm . ')';
    if ($filters['branch'] > 0) { $where .= ' AND id_pob=?'; }
    $latest = 'SELECT MAX(id_reportu) id_reportu, COUNT(*) versions FROM '.$base.' WHERE '.$where.' GROUP BY id_pob,datum_reportu';
    $params = [$filters['from'],$filters['to']];
    $types = 'ss';
    if ($filters['branch'] > 0) { $params[]=$filters['branch']; $types.='i'; }
    $columns = ['r.*','v.versions','pk.id_reportu cash_id','ri.id_reportu restia_id'];
    $columns[]=$google?'NULL AS make_time_objednavky_ks':cb_mt_sql_pocet().' AS make_time_objednavky_ks';
    foreach ($items as $item) {
        if (!in_array($item['source'],['cash','restia'],true)) { continue; }
        $columns[] = $google && !$item['google'] ? 'NULL AS '.$item['key'] : ($item['source']==='cash'?'pk.':'ri.').$item['key'];
    }
    $stmt=$db->prepare('SELECT '.implode(',',$columns).' FROM '.$base.' r INNER JOIN ('.$latest.') v ON v.id_reportu=r.id_reportu LEFT JOIN '.$base.'_pokladna pk ON pk.id_reportu=r.id_reportu LEFT JOIN '.$base.'_restia ri ON ri.id_reportu=r.id_reportu ORDER BY r.datum_reportu DESC,r.id_pob');
    $stmt->bind_param($types,...$params);
    $stmt->execute();
    $reports=[]; $ids=[]; $duplicates=0;
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $key=$row['datum_reportu'].':'.$row['id_pob'];
        $reports[$key]=['report'=>$row,'people'=>[]];
        $ids[(int)$row['id_reportu']]=$key;
        $duplicates+=max(0,(int)$row['versions']-1);
    }
    $stmt->close();
    $stmt=$db->prepare('SELECT o.* FROM '.$base.'_osoby o INNER JOIN ('.$latest.') v ON v.id_reportu=o.id_reportu ORDER BY o.id_reportu,o.slot,o.smena_od,o.smena_do,o.id_reporty_osoby');
    $stmt->bind_param($types,...$params);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $reports[$ids[(int)$row['id_reportu']]]['people'][]=$row;
    }
    $stmt->close();
    return ['reports'=>$reports,'duplicates'=>$duplicates];
}

/** Osoby s ID neparujeme odhadem se jmeny bez ID; shodne intervaly maji prednost pred poradim smen. */
function cb_rr_smeny(array $left, array $right): array
{
    $groups=[];
    foreach (['is'=>$left,'google'=>$right] as $side=>$rows) {
        foreach ($rows as $row) {
            $id=(int)($row['id_user']??0);
            $name=mb_strtolower(trim(($row['jmeno']??'').' '.($row['prijmeni']??'')),'UTF-8');
            $key=($id>0?'id:'.$id:'name:'.$name).':slot:'.(int)($row['slot']??0);
            $groups[$key][$side][]=$row;
        }
    }
    $pairs=[];
    foreach ($groups as $group) {
        $a=$group['is']??[]; $b=$group['google']??[];
        $sort=static fn(array $x,array $y):int=>strcmp(($x['smena_od']??'').'|'.($x['smena_do']??''),($y['smena_od']??'').'|'.($y['smena_do']??''));
        usort($a,$sort); usort($b,$sort);
        foreach ($a as $i=>$row) {
            foreach ($b as $j=>$other) {
                if (($row['smena_od']??null)===($other['smena_od']??null) && ($row['smena_do']??null)===($other['smena_do']??null)) {
                    $pairs[]=[$row,$other]; unset($a[$i],$b[$j]); break;
                }
            }
        }
        $a=array_values($a); $b=array_values($b);
        for ($i=0;$i<max(count($a),count($b));$i++) { $pairs[]=[$a[$i]??null,$b[$i]??null]; }
    }
    return $pairs;
}

/** Rozlisuje neexistujici zaznam, NULL a chybejici sloupec Google; nula zustava skutecnou nulou. */
function cb_rr_hodnota(?array $data, array $item): array
{
    if ($data===null) { return ['value'=>null,'status'=>'Chybí '.($item['source']==='people'?'směna':'report')]; }
    if ($item['source']==='presence' || $item['key']==='smeny') { return ['value'=>1,'status'=>'']; }
    if ($item['source']==='people') { $row=$data; }
    else {
        $row=$data['report'];
        if (in_array($item['source'],['cash','restia'],true) && $row[$item['source'].'_id']===null) { return ['value'=>null,'status'=>'Chybí '.($item['source']==='cash'?'pokladna':'Restia')]; }
    }
    $value=$row[$item['key']]??null;
    if (in_array($item['key'],['oteviral','zaviral'],true)) {
        $text=trim((string)($row[$item['key'].'_text']??''));
        $id=(int)($row[$item['key']]??0);
        return ['value'=>$id>0?'id:'.$id:mb_strtolower($text,'UTF-8'),'display'=>$text!==''?$text:($id>0?'ID '.$id:'—'),'status'=>''];
    }
    if ($value===null) { return ['value'=>null,'status'=>'Neurčeno']; }
    if ($item['format']==='text') { $value=trim(str_replace("\r\n","\n",(string)$value)); }
    if ($item['format']==='time') { $value=substr((string)$value,0,8); }
    return ['value'=>$value,'status'=>''];
}

/** Porovnava ulozenou presnost, nikoli zaokrouhlene popisky v tabulce. */
function cb_rr_shoda(array $a, array $b, array $item): bool
{
    if ($a['status']!==$b['status']) { return false; }
    if ($a['value']===null || $b['value']===null) { return $a['value']===$b['value']; }
    if (in_array($item['format'],['text','time'],true)) { return (string)$a['value']===(string)$b['value']; }
    return abs((float)$a['value']-(float)$b['value'])<0.0000001;
}

/** Filtr paru vylouci cely nespárovany report ze souctu i detailu; rozdily smen uvnitr paru zustavaji viditelne. */
function cb_rr_souhrny(array $is, array $google, array $items, array $slots, bool $onlyPairs = false): array
{
    $rows=[];$missingIs=[];
    foreach ($items as $key=>$item) { $rows[$key]=$item+['count'=>0,'is_sum'=>0.0,'google_sum'=>0.0,'is_n'=>0,'google_n'=>0,'details'=>[],'missing'=>0,'is_weight_sum'=>0.0,'is_weight_count'=>0,'google_weight_sum'=>0.0,'google_weight_count'=>0]; }
    $keys=array_unique(array_merge(array_keys($is),array_keys($google)));
    // V ramci stejneho dne se pobocky radi ciselne podle ID, nikoli opacne podle textoveho klice.
    usort($keys,static function (string $left,string $right) use ($is,$google): int {
        $a=($is[$left]??$google[$left])['report'];
        $b=($is[$right]??$google[$right])['report'];
        return strcmp($b['datum_reportu'],$a['datum_reportu']) ?: ((int)$a['id_pob']<=>(int)$b['id_pob']);
    });
    $stats=['is'=>count($is),'google'=>count($google),'paired'=>0,'missing_is'=>0,'missing_google'=>0,'included'=>0];
    foreach ($keys as $key) {
        $a=$is[$key]??null; $b=$google[$key]??null;
        if ($a!==null && $b!==null) { $stats['paired']++; }
        else { $stats[$a===null?'missing_is':'missing_google']++; }
        // Seznam chybejicich reportu IS musi zustat dostupny i pri zapnutem filtru Pouze pary.
        if ($a===null) { $missingIs[]=['date'=>$b['report']['datum_reportu'],'branch'=>(int)$b['report']['id_pob']]; }
        // Statistiky zdroju zustavaji uplne, ale nespárovany den nesmi ovlivnit porovnavane hodnoty.
        if ($onlyPairs && ($a===null || $b===null)) { continue; }
        $stats['included']++;
        $report=($a??$b)['report'];
        $pairs=cb_rr_smeny($a['people']??[],$b['people']??[]);
        foreach ($items as $field=>$item) {
            $values=$item['source']==='people'?$pairs:[[$a,$b]];
            foreach ($values as [$left,$right]) {
                $va=cb_rr_hodnota($left,$item);
                $vb=$item['google']?cb_rr_hodnota($right,$item):['value'=>null,'status'=>'Google neukládá'];
                foreach (['is'=>$va,'google'=>$vb] as $side=>$value) {
                    if (is_numeric($value['value']) && $value['status']==='') { $rows[$field][$side.'_sum']+=(float)$value['value']; $rows[$field][$side.'_n']++; }
                }
                // Vaha IS zahrnuje jen objednavky splnujici sdilene pravidlo MT vcetne storen; Google si zachovava puvodni vahy.
                if($field==='make_time_prumer_sec'){
                    if($a!==null&&is_numeric($va['value'])&&$va['status']===''){$w=(int)($a['report']['make_time_objednavky_ks']??0);$rows[$field]['is_weight_sum']+=(float)$va['value']*$w;$rows[$field]['is_weight_count']+=$w;}
                    if($b!==null&&is_numeric($vb['value'])){$w=(int)($b['report']['objednavky_nezrusene_ks']??0);$rows[$field]['google_weight_sum']+=(float)$vb['value']*$w;$rows[$field]['google_weight_count']+=$w;}
                }
                $same=$item['google'] && cb_rr_shoda($va,$vb,$item);
                if ($same) { continue; }
                if (!$item['google'] && $left===null) { continue; }
                if ($item['google']) { $rows[$field]['count']++; }
                if ($va['status']!=='' || $vb['status']!=='') { $rows[$field]['missing']++; }
                $person='';
                if ($item['source']==='people') {
                    $p=$left??$right;
                    $name=trim(($p['jmeno']??'').' '.($p['prijmeni']??''));
                    $person=($name!==''?$name:'ID '.($p['id_user']??'?')).' · '.($slots[(int)($p['slot']??0)]??('Slot '.($p['slot']??'?')));
                    $interval=static fn(?array $r):string=>$r===null?'chybí':substr((string)($r['smena_od']??'?'),0,5).'–'.substr((string)($r['smena_do']??'?'),0,5);
                    $person.=' · IS '.$interval($left).' / G '.$interval($right);
                }
                $rows[$field]['details'][]=['date'=>$report['datum_reportu'],'branch'=>(int)$report['id_pob'],'person'=>$person,'is'=>$va,'google'=>$vb,
                    'notes'=>['is'=>trim((string)($a['report']['poznamka']??'')),'google'=>trim((string)($b['report']['poznamka']??''))]];
            }
        }
    }
    return ['rows'=>$rows,'stats'=>$stats,'missing_is_reports'=>$missingIs];
}

/** Vstupni bod ma vlastni kontrolu prava a obsahuje vyhradne SELECT dotazy. */
function cb_rr_data(mysqli $db, array $query): array
{
    if (!cb_rr_ma_pravo()) { throw new RuntimeException('Nemáte právo zobrazit rozdíly reportů.',403); }
    $filters=cb_rr_filtry($query);
    $branches=[];
    $firm = cb_pobocky_223_firma($db, (int)($_SESSION['cb_user']['id_user'] ?? 0));
    $branchWhere = $firm > 0 ? ' WHERE id_firma=' . $firm : '';
    foreach ($db->query('SELECT id_pob,nazev FROM pobocka' . $branchWhere . ' ORDER BY id_pob')->fetch_all(MYSQLI_ASSOC) as $branch) { $branches[(int)$branch['id_pob']]=$branch['nazev']; }
    if ($filters['branch']>0 && !isset($branches[$filters['branch']])) { throw new InvalidArgumentException('Pobočka neexistuje.'); }
    $slots=[];
    foreach ($db->query('SELECT id_slot,slot FROM cis_slot')->fetch_all(MYSQLI_ASSOC) as $slot) { $slots[(int)$slot['id_slot']]=$slot['slot']; }
    $items=cb_rr_polozky();
    $is=cb_rr_nacti_zdroj($db,$filters,false,$items);
    $google=cb_rr_nacti_zdroj($db,$filters,true,$items);
    return cb_rr_souhrny($is['reports'],$google['reports'],$items,$slots,$filters['pairs'])+['filters'=>$filters,'branches'=>$branches,'duplicates'=>$is['duplicates']+$google['duplicates']];
}
