<?php
/* Co-Tym: osobni nastenka s vlastnimi zadani, projekty a archivem bez zobrazeni cizich firem. */
declare(strict_types=1);
require_once __DIR__.'/../uk_db/uk_tym_nastenka_nacist.php';
$filter=(string)($_GET['filtr']??'moje');if(!in_array($filter,['moje','zadal','projekty','archiv'],true))$filter='moje';
$page=max(1,(int)($_GET['strana']??1));$search=mb_substr(trim((string)($_GET['hledat']??'')),0,100);
$rows=uk_tym_nastenka($db,$actor,$filter,$page,$search);$next=count($rows)>40;$rows=array_slice($rows,0,40);
?>
<div class="uk-tym-toolbar"><nav aria-label="Výběr úkolů"><?php foreach(['moje'=>'Moje práce','zadal'=>'Zadal/a jsem','projekty'=>'Projekty','archiv'=>'Archiv'] as $key=>$label): ?><a class="<?= $filter===$key?'is-active':'' ?>" href="<?= h(uk_tym_url(['filtr'=>$key])) ?>"><?= h($label) ?></a><?php endforeach; ?></nav><form method="get"><?php if(uk_tym_v_is()): ?><input type="hidden" name="m" value="ukoly"><?php endif; ?><input aria-label="Hledat podle názvu" name="hledat" value="<?= h($search) ?>" placeholder="Hledat…"><input type="hidden" name="filtr" value="<?= h($filter) ?>"><button>Hledat</button></form></div>
<?php if(!$rows): ?><div class="uk-tym-empty"><h2>Všechno má svůj tým.</h2><p>Zatím tu nemáte žádné zadání. Jakmile vám někdo přidělí projekt nebo úkol, najdete ho zde.</p><p>U úkolu můžete přijmout práci, zapisovat výsledky, komunikovat a přidávat přílohy. O další oprávnění požádejte člověka, který vás do Co-Týmu pozval.</p></div><?php else: ?><div class="uk-tym-grid"><?php foreach($rows as $t)uk_tym_karta($t); ?></div><?php endif; ?>
<nav class="uk-tym-pager" aria-label="Stránkování"><?php if($page>1): ?><a href="<?= h(uk_tym_url(['filtr'=>$filter,'hledat'=>$search,'strana'=>$page-1])) ?>">← Předchozí</a><?php endif; ?><?php if($next): ?><a href="<?= h(uk_tym_url(['filtr'=>$filter,'hledat'=>$search,'strana'=>$page+1])) ?>">Další →</a><?php endif; ?></nav>
