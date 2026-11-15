<?php
/* Co-Tym: hromadne efektivni prava adresare, vcetne individualnich zakazu a neaktivnich ciselniku. */
declare(strict_types=1);
require_once __DIR__.'/uk_sql.php';
require_once __DIR__.'/../uk_lib/uk_tym_osoba.php';

/** Prava celeho adresare se nactou jednim dotazem; individualni vyjimka prepisuje globalni grant. */
function uk_tym_prava_davka(mysqli $db,array $ids): array
{
    if(!$ids)return [];$ids=array_values(array_unique(array_map('intval',$ids)));$marks=implode(',',array_fill(0,count($ids),'?'));
    // Seznam pochazi pouze z pevne mapy kodu, aby jednotlive a davkove cteni pouzivalo stejna prava.
    $rightIds=implode(',',array_unique([500,...array_values(uk_tym_prava())]));
    $rows=uk_sql($db,"SELECT hp.id_person id,g.id_pravo,1 povoleno,0 priorita FROM hr_pristupovy_profil hp JOIN cis_role r ON r.id_role=hp.id_role AND r.aktivni=1 JOIN prava_global g ON g.id_role=hp.id_role JOIN cis_prava c ON c.id_pravo=g.id_pravo AND c.aktivni=1 WHERE hp.id_person IN ($marks) AND g.id_pravo IN ($rightIds)
        UNION ALL SELECT v.id_user,v.id_pravo,v.povoleno,1 FROM prava_vyjimky v JOIN cis_prava c ON c.id_pravo=v.id_pravo AND c.aktivni=1 WHERE v.id_user IN ($marks) AND v.povoleno IS NOT NULL AND v.id_pravo IN ($rightIds) ORDER BY priorita",[...$ids,...$ids])->get_result()->fetch_all(MYSQLI_ASSOC);
    $out=[];foreach($rows as $r)$out[(int)$r['id']][(int)$r['id_pravo']]=(bool)$r['povoleno'];return $out;
}
