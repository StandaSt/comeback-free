<?php
// Sdili bezpecne zobrazeni a cteni postupne pridavanych poznamek k polozkam rozdilu reportu.
declare(strict_types=1);

/** Povolime jen jednoduche formatovani a overene rastrové obrazky ze schranky; cizi HTML ani URL se neukladaji. */
function cb_rr_poznamka_html(string $html): string
{
    if (strlen($html)>4*1024*1024) { throw new InvalidArgumentException('Poznámka je příliš velká (maximum 4 MB včetně obrázků).'); }
    $doc=new DOMDocument();
    $previous=libxml_use_internal_errors(true);
    try { $doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING); }
    finally { libxml_clear_errors();libxml_use_internal_errors($previous); }
    // Vystup skladame znovu; zadny atribut, styl ani odkaz ze vstupu se neprebira.
    $clean=function(DOMNode $node) use (&$clean): string {
        if ($node instanceof DOMText) { return htmlspecialchars($node->textContent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
        if (!($node instanceof DOMElement)) { return ''; }
        $tag=strtolower($node->tagName);
        if (in_array($tag,['script','style','iframe','object','svg','math','template'],true)) { return ''; }
        if ($tag==='img') {
            $src=$node->getAttribute('src');
            if (!preg_match('~^data:image/(png|jpeg|gif|webp|avif);base64,([A-Za-z0-9+/]*={0,2})$~D',$src,$m)) { throw new InvalidArgumentException('Obrázky vložte ze schránky, externí obrázky nejsou podporované.'); }
            $bytes=base64_decode($m[2],true);$info=$bytes===false?false:@getimagesizefromstring($bytes);
            if (!$info || ($info['mime']??'')!=='image/'.$m[1] || $info[0]*$info[1]>40000000) { throw new InvalidArgumentException('Neplatný nebo příliš rozměrný obrázek.'); }
            return '<img src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'" alt="Obrázek v poznámce">';
        }
        $inside='';foreach ($node->childNodes as $child) { $inside.=$clean($child); }
        if ($tag==='br') { return '<br>'; }
        return in_array($tag,['p','div','b','strong','i','em','u','s','ul','ol','li','blockquote'],true)?'<'.$tag.'>'.$inside.'</'.$tag.'>':$inside;
    };
    $result=$clean($doc->getElementsByTagName('body')->item(0));
    if (trim(html_entity_decode(strip_tags($result),ENT_QUOTES,'UTF-8'))==='' && !str_contains($result,'<img ')) { throw new InvalidArgumentException('Napište poznámku nebo vložte obrázek.'); }
    return $result;
}

/** Ulozene prispevky se zobrazi jako jeden navazujici text s autorem a casem nad kazdou poznamkou. */
function cb_rr_poznamky_zobraz(array $rows): string
{
    $out='';
    foreach ($rows as $r) {
        $head=htmlspecialchars($r['autor'].' · '.(new DateTimeImmutable($r['zadano']))->format('d. m. Y H:i'),ENT_QUOTES,'UTF-8');
        $out.='<div class="rr-note-entry"><b>'.$head.'</b><div>'.cb_rr_poznamka_html($r['obsah']).'</div></div>';
    }
    return $out;
}

/** Jednim ctecim dotazem zjistime, ktere ikony maji ukazat existujici poznamku; migraci spousti spravce rucne. */
function cb_rr_poznamky_stav(mysqli $db): array
{
    $r=$db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='report_rozdily_poznamky'");
    if (!$r->fetch_row()) { return ['ready'=>false,'items'=>[]]; }
    $items=[];foreach ($db->query('SELECT DISTINCT polozka FROM report_rozdily_poznamky')->fetch_all(MYSQLI_ASSOC) as $row) { $items[$row['polozka']]=true; }
    return ['ready'=>true,'items'=>$items];
}
