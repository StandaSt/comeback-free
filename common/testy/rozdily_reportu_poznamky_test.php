<?php
// Bez DB overuje bezpecnost vlozeneho obsahu a zobrazeni autora i casu u pridavanych poznamek.
declare(strict_types=1);
require_once __DIR__.'/../../provoz/lib/rozdily_reportu_poznamky.php';
$count=0;
$check=static function(bool $ok,string $label) use (&$count): void { if (!$ok) throw new RuntimeException($label);$count++; };
$clean=cb_rr_poznamka_html('<p onclick="alert(1)">Text <b>tučně</b></p><script>alert(1)</script>');
$check($clean==='<p>Text <b>tučně</b></p>','Skript a udalosti se nesmi uchovat.');
$check(!str_contains(cb_rr_poznamka_html('<a href="javascript:alert(1)">Text</a>'),'href'),'Vlozene odkazy nesmi spoustet kod.');
foreach (['<p><br></p>','<img src="https://example.org/track.png">','<img src="data:image/png;base64,YQ==">'] as $bad) {
    $rejected=false;try { cb_rr_poznamka_html($bad); } catch (InvalidArgumentException $e) { $rejected=true; }
    $check($rejected,'Prazdny text, externi a podvrzeny obrazek se odmitnou.');
}
$png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';
$check(str_contains(cb_rr_poznamka_html('<img src="'.$png.'" onerror="alert(1)">'),$png),'Skutecny obrazek ze schranky zustane.');
$html=cb_rr_poznamky_zobraz([['autor'=>'Honza <test>','zadano'=>'2026-11-16 16:05:00','obsah'=>'<p>První</p>'],['autor'=>'Stanislav','zadano'=>'2026-11-16 16:06:00','obsah'=>'<p>Odpověď</p>']]);
$check(str_contains($html,'Honza &lt;test&gt; · 16. 11. 2026 16:05'),'Hlavicka escapuje jmeno a obsahuje cas.');
$check(strpos($html,'První')<strpos($html,'Odpověď'),'Odpoved navazuje na puvodni text.');
echo 'OK: '.$count.' kontrol poznamek.'.PHP_EOL;
