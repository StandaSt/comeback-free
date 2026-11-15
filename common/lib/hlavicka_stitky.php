<?php
// Připravuje pouze čtením osobní štítky, tikety a nepřečtené zprávy; směny odfiltrují historické kandidáty před drahými spojeními a zachovají ranní náhled i poslední tým do 04:00.
declare(strict_types=1);
// Jmeno ve smenovem tooltipu zahrnuje titul ze stejneho osobniho zdroje jako ostatni moduly.
require_once __DIR__.'/osoba_jmeno.php';
require_once __DIR__ . '/../db/db_user_pobocka.php';
require_once __DIR__ . '/smeny_verejny_zdroj.php';
require_once __DIR__ . '/../../helpdesk/hl_lib/hl_prava.php';
require_once __DIR__ . '/../../hr/hr_lib/hr_vd_stavy.php';
require_once __DIR__ . '/../../hr/hr_db/hr_zamestnanci_pristup.php';

/** Jednotný datový tvar; tabulky obsahují jen text, nikoli HTML z databáze. */
function cb_hlavicka_stitek(string $text, string $tooltip, array $table = []): array
{
    return ['text'=>$text, 'tooltip'=>$tooltip, 'table'=>$table];
}

/** K řešení zahrnuje všechny neuzavřené tikety; červený počet jen nové, které uživatel dosud neotevřel. */
function cb_hlavicka_helpdesk(mysqli $db, int $user): array
{
    $scope=cb_helpdesk_visible_scope($user);
    $sql="SELECT
        SUM(CASE WHEN h.stav<>'vyřešeno' THEN 1 ELSE 0 END) unresolved,
        SUM(CASE WHEN h.stav='nový' AND hr.id_helpdesk_read IS NULL THEN 1 ELSE 0 END) fresh,
        COALESCE(SUM(CASE WHEN h.id_user_zalozil=? THEN
            (SELECT COUNT(*) FROM helpdesk_zprava z WHERE z.id_helpdesk=h.id_helpdesk
             AND z.id_user<>? AND z.systemova=0 AND (hr.precteno IS NULL OR z.vytvoreno>hr.precteno))
             ELSE 0 END),0) replies
        FROM helpdesk h LEFT JOIN helpdesk_read hr ON hr.id_helpdesk=h.id_helpdesk AND hr.id_user=?
        WHERE ".cb_helpdesk_allowed_area_condition()." AND COALESCE(h.id_firma,1)=".cb_helpdesk_current_company_id()." AND ".$scope['sql'];
    $stmt=$db->prepare($sql);
    $params=[$user,$user,$user,...$scope['params']];
    $stmt->bind_param('iii'.$scope['types'],...$params);
    $stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    $fresh=(int)$row['fresh'];$replies=(int)$row['replies'];
    $tags=[cb_hlavicka_stitek('K řešení '.(int)$row['unresolved'],
        'Počet všech neuzavřených tiketů, které máš oprávnění vidět, včetně nových.')];
    // Červené kolečko upozorňuje pouze na dosud neotevřené nové tikety tohoto uživatele.
    $tags[0]['new_count']=$fresh;
    if($replies>0)$tags[]=cb_hlavicka_stitek($replies.' '.($replies===1?'odpověď':($replies<5?'odpovědi':'odpovědí')),
        'Počet nepřečtených nesystémových zpráv ostatních na tvoje vlastní tikety. Vlastní zprávy se nepočítají.');
    return $tags;
}

/** Stáří odvozuje z úspěšných online importů bez chyb; přerušený běh nesmí omladit data. */
function cb_hlavicka_provoz(mysqli $db, array $branches): array
{
    if($branches===[])return [];
    $ids=implode(',',array_map('intval',array_column($branches,'id_pob')));
    $rows=$db->query("SELECT id_pob,MAX(CASE WHEN stav='ok' AND COALESCE(pocet_chyb,0)=0 THEN dokonceno END) finished
        FROM obj_import WHERE typ_importu='online' AND id_pob IN ($ids) GROUP BY id_pob")->fetch_all(MYSQLI_ASSOC);
    if($rows===[])return [cb_hlavicka_stitek('Data —','Pro tvoje pobočky není zaznamenán úspěšný online import objednávek.')];
    $oldest=null;
    foreach($rows as $row){
        if(empty($row['finished']))return [cb_hlavicka_stitek('Data —','U některé z tvých poboček chybí úspěšný online import objednávek bez chyb.')];
        $ts=(new DateTimeImmutable($row['finished'],new DateTimeZone('Europe/Prague')))->getTimestamp();
        $oldest=$oldest===null?$ts:min($oldest,$ts);
    }
    $tag=cb_hlavicka_stitek('Data …','Čas od poslední úspěšné aktualizace dat z Restie');
    $tag['updated_at']=$oldest;
    return [$tag];
}

/** Vedoucí od 08:00 vidí i nástupy v 10 a 11, poslední tým do 04:00; zaměstnanci pouze vlastní budoucí směnu. */
function cb_hlavicka_smeny(mysqli $db, int $user, array $branches, DateTimeImmutable $now): array
{
    $ids=implode(',',array_map('intval',array_column($branches,'id_pob')));
    if($ids==='')return [];
    $source=cb_smeny_verejny_zdroj_sql();
    $management=false;
    foreach([1,2,3,4,5] as $role)$management=$management||cb_user_ma_roli($role);
    $manager=$management && cb_pravo_ma(403);
    $time=$now->format('Y-m-d H:i:s');
    if($manager){
        // Hranice patří pouze tomuto přehledu: po půlnoci držíme předchozí odpoledne, v 04:00 jej opustíme.
        $dayStart=$now->setTime(4,0);
        if($now<$dayStart)$dayStart=$dayStart->modify('-1 day');
        $shiftDate=$dayStart->format('Y-m-d');
        // Ranní tým lze prohlížet už od osmi; nástupy v jedenáct z náhledu v deset nezmizí.
        $opening=$now->setTime(10,0);
        $morningPreview=(int)($now>=$now->setTime(8,0) && $now<$now->setTime(11,0));
        // Omezení platí jen pro kandidáty aktuálního týmu; poslední nástup dál vychází ze všech směn zvoleného dne.
        $teamSource=cb_smeny_verejny_zdroj_sql(false,true);
        // Levé spojení ponechá i neobsazené restaurace; Výrobu určuje stabilní kód pobočky.
        // Jméno bereme z posledního platného osobního záznamu, pozici ze skutečného slotu směny.
        // Poslední nástup určí odpolední tým pro danou pozici; zahrneme i dlouhou směnu přes tento nástup.
        $stmt=$db->prepare("SELECT b.id_pob,b.nazev,team.id_person,team.id_slot,team.jmeno,team.prijmeni,team.titul_za,team.zacatek,team.konec,team.zdroj
            FROM pobocka b LEFT JOIN (
                SELECT s.id_pob,s.id_person,s.id_slot,ou.jmeno,ou.prijmeni,ou.titul_za,s.zacatek,s.konec,s.zdroj
                FROM ($teamSource) s JOIN hr_person p ON p.id_person=s.id_person
                LEFT JOIN (SELECT closing.id_pob,closing.id_slot,MAX(closing.zacatek) posledni_nastup
                    FROM ($source) closing JOIN hr_person closing_person ON closing_person.id_person=closing.id_person
                    WHERE closing.datum=? AND closing.id_pob IN ($ids) AND closing_person.aktivni=1 AND closing_person.testovaci=0
                    GROUP BY closing.id_pob,closing.id_slot) last_team
                    ON last_team.id_pob=s.id_pob AND last_team.id_slot=s.id_slot
                LEFT JOIN " . cb_osoby_zdroj_sql() . " ou ON ou.id_person=p.id_person
                WHERE s.id_pob IN ($ids) AND p.aktivni=1 AND p.testovaci=0
                    AND ((s.zacatek<=? AND (s.konec>? OR (s.datum=? AND s.konec>last_team.posledni_nastup)))
                        OR (?=1 AND s.datum=? AND s.cas_od IN ('10:00:00','11:00:00')))
            ) team ON team.id_pob=b.id_pob
            WHERE b.id_pob IN ($ids) AND b.kod<>'Vyroba'
            ORDER BY b.id_pob,team.prijmeni,team.id_person,team.zacatek");
        $stmt->bind_param('ssssssssis',$time,$shiftDate,$time,$shiftDate,$shiftDate,$time,$time,$shiftDate,$morningPreview,$shiftDate);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
        if($rows===[])return [];
        $people=[];$byBranch=[];
        foreach($rows as $row){
            $branch=(int)$row['id_pob'];
            $byBranch[$branch]??=['name'=>$row['nazev'],'source'=>'',1=>[],2=>[]];
            $person=(int)($row['id_person']??0);
            if($person<=0)continue;
            // Označení vychází ze skutečně vybraných zveřejněných směn; starý zdroj zůstává bez textu.
            if((int)$row['zdroj']===2)$byBranch[$branch]['source']='IS';
            // Budoucí ranní nástup patří do tooltipu, do počtu probíhajících směn až od skutečného začátku.
            if((string)$row['zacatek']<=$time)$people[$person]=true;
            $slot=(int)$row['id_slot'];
            // Další křestní jména vynecháme i tehdy, když jsou uložená přímo v poli jmeno.
            $firstName=preg_split('/\s+/u',trim((string)$row['jmeno']),2)[0]??'';
            // Klíč zachová více různých směn stejné osoby; počet lidí zůstává počtem unikátních osob.
            $shiftKey=$person.':'.(string)$row['zacatek'].':'.(string)$row['konec'];
            if(in_array($slot,[1,2],true))$byBranch[$branch][$slot][$shiftKey]=
                (cb_osoba_jmeno(['jmeno'=>$firstName,'prijmeni'=>$row['prijmeni'],'titul_za'=>$row['titul_za']])?:'—').' '.cb_format('t',$row['zacatek']).'-'.cb_format('t',$row['konec']);
        }
        $table=[['Pobočka','Pizzař','Kurýr','Zdroj']];
        foreach($byBranch as $branch)$table[]=[$branch['name'],implode("\n",$branch[1])?:'—',implode("\n",$branch[2])?:'—',$branch['source']];
        $label=$morningPreview && $now<$opening ? 'Směna začne v 10 hod.'
            : 'Ve směně '.count($people).' '.(count($people)===1?'člověk':(count($people)<5&&count($people)>0?'lidé':'lidí'));
        return [cb_hlavicka_stitek($label,
            "Přehled aktuálního obsazení směn.\nJde o naplánované směny, není to doložená docházka.",$table)];
    }
    $stmt=$db->prepare("SELECT s.zacatek,s.konec,b.nazev FROM ($source) s JOIN pobocka b ON b.id_pob=s.id_pob
        WHERE s.id_pob IN ($ids) AND s.id_user=? AND s.zacatek>? ORDER BY s.zacatek,s.id_pob LIMIT 1");
    $stmt->bind_param('is',$user,$time);$stmt->execute();$shift=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$shift)return [cb_hlavicka_stitek('Žádná další směna','Ve zveřejněném rozpisu nemáš další směnu, která ještě nezačala. Probíhající směna se zde nezobrazuje.')];
    $start=new DateTimeImmutable($shift['zacatek']);$end=new DateTimeImmutable($shift['konec']);
    $day=$start->format('Y-m-d')===$now->format('Y-m-d')?'Dnes':($start->format('Y-m-d')===$now->modify('+1 day')->format('Y-m-d')?'Zítra':$start->format('j. n.'));
    return [cb_hlavicka_stitek($day.' '.$start->format('H:i').' · '.$shift['nazev'],
        'Tvoje nejbližší zveřejněná směna, která ještě nezačala: '.$shift['nazev'].', '.$start->format('j. n. Y H:i').' – '.$end->format('j. n. Y H:i').'.')];
}

/** Nepřečtení VD vychází z existující osobní historie Otevření VD, bez nového zápisu. */
function cb_hlavicka_hr(mysqli $db, int $user): array
{
    $firms=cb_firemni_pristup_firmy($db,$user);
    if($firms===[])return [];
    $ids=implode(',',array_map('intval',$firms));
    $stmt=$db->prepare("SELECT COUNT(*) cnt FROM hr_vd vd WHERE vd.aktivni=1 AND vd.id_person IS NULL
        AND vd.id_vd_stav=".HR_VD_STAV_NOVY." AND vd.id_firma IN ($ids)
        AND NOT EXISTS (SELECT 1 FROM hr_vd_akce a JOIN hr_cis_vd_akce_vysledek v ON v.id_vd_akce_vysledek=a.id_vd_akce_vysledek
            WHERE a.id_vd=vd.id_vd AND a.id_user_zadal=? AND v.id_vd_akce_typ=2)");
    $stmt->bind_param('i',$user);$stmt->execute();$count=(int)$stmt->get_result()->fetch_assoc()['cnt'];$stmt->close();
    $tags=$count>0?[cb_hlavicka_stitek($count.' '.($count===1?'nový VD':($count<5?'nové VD':'nových VD')),
        'Aktivní vstupní dotazníky ve stavu Nový z povolených firem, jejichž detail jsi dosud neotevřel.')]:[];
    // K řešení znamená aktivní neověřené zaměstnance ve stejném rozsahu jako seznam HR.
    if(cb_pravo_ma(306)){
        $scope=hr_zamestnanci_pobocka_sql($db,$user);
        $unverified=(int)$db->query("SELECT COUNT(*) cnt FROM hr_person p WHERE p.aktivni=1 AND p.overen=0 AND ($scope)")->fetch_assoc()['cnt'];
        if($unverified>0)$tags[]=cb_hlavicka_stitek($unverified.' k řešení','Počet zaměstnanců u kterých je nutné doplnit údaje.');
    }
    return $tags;
}

/** Každý modul má vlastní kontrolu oprávnění; chybný zdroj se skryje a chyba se předá společnému logování. */
function cb_hlavicka_stitky_data(mysqli $db): array
{
    $user=(int)($_SESSION['cb_user']['id_user']??0);
    if(empty($_SESSION['login_ok'])||$user<=0)throw new RuntimeException('Nutné přihlášení.');
    $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Prague'));
    $out=['server_ts'=>$now->getTimestamp(),'modules'=>[]];
    $branches=cb_db_user_pobocky($db,$user);
    foreach(['provoz','hr','smeny','helpdesk'] as $module){
        if(!cb_modul_ma_pristup($module))continue;
        try{
            $out['modules'][$module]=match($module){
                'provoz'=>cb_hlavicka_provoz($db,$branches),
                'hr'=>cb_hlavicka_hr($db,$user),
                'smeny'=>cb_hlavicka_smeny($db,$user,$branches,$now),
                'helpdesk'=>cb_hlavicka_helpdesk($db,$user),
            };
        }catch(Throwable $e){
            $out['modules'][$module]=[];
            cb_chyba_oznam($e,['module'=>strtoupper($module),'action'=>'Načtení štítků hlavičky']);
        }
    }
    // Selhani Co-Linku nesmi vyradit stitky ostatnich modulu ani otevrit pristup bez prava 700.
    $out['co_link_unread']=0;
    if(array_key_exists(700,$_SESSION['prava_stav']??[]) && cb_pravo_ma(700)){
        try{
            require_once __DIR__.'/../../co_link/co_db/co_unread.php';
            $out['co_link_unread']=co_neprecteno_hlavicka($user);
        }catch(Throwable $e){cb_chyba_oznam($e,['module'=>'CO_LINK','action'=>'Nepřečtené zprávy v hlavičce']);}
    }
    $out['email_unread']=0;
    if (cb_modul_ma_pristup('email')) {
        try { require_once __DIR__.'/../../email/core.php'; $out['email_unread']=em_neprecteno($db); }
        catch (Throwable) { /* Posta nesmi ovlivnit ostatni stitky ani zverejnit tajne hodnoty. */ }
    }
    return $out;
}
