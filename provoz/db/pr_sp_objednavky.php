<?php
// Čte tržbu nezrušených objednávek a spotřebu včetně připravených storen; report určuje provozní den.
declare(strict_types=1);

/** Jedna sada pro období, bez osobních údajů zákazníků a bez dotazu pro každý den. */
function pr_sp_objednavky(mysqli $db, int $branch, string $from, string $to): array
{
    $base = " FROM objednavky_restia o JOIN obj_casy ca ON ca.id_obj=o.id_obj ";
    // Ověřená ID číselníku: canceled=2, rejected=6, expired=7, not_accepted=8, cancel_accepted=9.
    // preparedAt znamená dokončenou přípravu; finishedAt není podmínkou fyzické spotřeby.
    $sale = 'o.id_stav NOT IN (2,6,7,8,9)';
    $where = " WHERE o.id_pob=? AND ca.report>=? AND ca.report<?
        AND ($sale OR ca.cas_pripr_v IS NOT NULL) ";
    // Kontrolní ceny všech zahrnutých položek odhalí i chybějící položky připraveného storna.
    $stmt = $db->prepare("SELECT ca.report datum,SUM(CASE WHEN $sale THEN 1 ELSE 0 END) objednavky,
        SUM(CASE WHEN $sale THEN c.cena_celk ELSE 0 END) trzba,
        SUM(CASE WHEN $sale THEN c.cena_pol ELSE 0 END) polozky,
        SUM(c.cena_pol) kontrolni_polozky,
        SUM(CASE WHEN $sale THEN ABS(c.sleva) ELSE 0 END) sleva,
        SUM(CASE WHEN $sale THEN c.cena_balne+c.cena_dopr+c.dyska+c.cena_do_min+c.cena_servis+c.zaokrouhleni ELSE 0 END) poplatky"
        . $base . ' JOIN obj_ceny c ON c.id_obj=o.id_obj ' . $where . ' GROUP BY ca.report ORDER BY ca.report');
    $stmt->bind_param('iss', $branch, $from, $to); $stmt->execute();
    $days = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) { $days[$row['datum']] = $row; }
    $stmt->close();
    $stmt = $db->prepare("SELECT ca.report datum,p.res_item,p.je_extra,p.id_res_polozka,
        COALESCE(k.id_restia_kategorie,'') kategorie_id,MAX(COALESCE(p.restia_nazev,r.nazev,'')) nazev,
        SUM(p.mnozstvi) mnozstvi,SUM(p.cena_celk) kontrolni_castka,
        SUM(CASE WHEN $sale THEN p.cena_celk ELSE 0 END) castka" . $base . '
        JOIN obj_polozky p ON p.id_obj=o.id_obj LEFT JOIN res_polozky r ON r.id_res_polozka=p.id_res_polozka
        LEFT JOIN res_kategorie k ON k.id_res_kategorie=r.id_res_kategorie ' . $where . '
        GROUP BY ca.report,p.res_item,p.je_extra,p.id_res_polozka,k.id_restia_kategorie ORDER BY ca.report');
    $stmt->bind_param('iss', $branch, $from, $to); $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    $stmt = $db->prepare('SELECT datum_reportu datum,SUM(ri.trzba) trzba,COUNT(*) pocet FROM reporty_is r
        JOIN reporty_is_restia ri ON ri.id_reportu=r.id_reportu
        WHERE r.id_pob=? AND r.platny=1 AND r.datum_reportu>=? AND r.datum_reportu<? GROUP BY r.datum_reportu');
    $stmt->bind_param('iss', $branch, $from, $to); $stmt->execute();
    $reports = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) { $reports[$row['datum']] = $row; }
    $stmt->close();
    // Jen jednoznačný nulový report potvrzuje nulu; absence importu se nikdy nedoplní nulovou poptávkou.
    foreach ($reports as $date=>$report) {
        if (!isset($days[$date]) && (int)$report['pocet']===1 && abs((float)$report['trzba'])<0.001) {
            $days[$date]=['datum'=>$date,'objednavky'=>0,'trzba'=>0,'polozky'=>0,'sleva'=>0,'poplatky'=>0];
        }
    }
    ksort($days);
    return ['days'=>$days, 'items'=>$items, 'reports'=>$reports];
}
