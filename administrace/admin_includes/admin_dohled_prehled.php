<?php
declare(strict_types=1);
/* Zobrazuje seskupené akce nebo jednotlivé pokusy notifikací se společným filtrem a stránkováním. */
if (!cb_dohled_povolen()) { http_response_code(403); return; }
$dhStates=[''=>'Všechny výsledky','ok'=>'Potvrzený úspěch','chyba'=>'Chyba / odmítnutí','ceka'=>'Čeká','info'=>'Záznam / pozorování'];
$dhFilters['strana']=$dhData['page'];
$dhPush=$dhFilters['typ']==='notifikace';
if($dhPush)$dhStates=[''=>'Všechny výsledky','ok'=>'Přijato poskytovatelem','chyba'=>'Selhání / neodesláno','ceka'=>'Čeká na další pokus','info'=>'Obnoveno / ukončeno'];
?>
<link rel="stylesheet" href="<?= h(cb_root_url('administrace/admin_style/admin_dohled.css').'?v='.filemtime(__DIR__.'/../admin_style/admin_dohled.css')) ?>">
<section class="dh_panel" data-cb-preserve-page="1">
    <?php if(!$dhPush): ?><p class="dh_note">Uživatelské akce. Kliknutím na řádek rozbalíš navazující kroky a výsledky.</p><?php endif; ?>
    <form id="dh-filter-form" method="get" action="<?= h(cb_root_url('index.php')) ?>" class="dh_filters" data-cb-filter-ignore="1" data-cb-module-filter="1">
        <input type="hidden" name="m" value="administrace"><input type="hidden" name="page" value="dohled_problemu">
        <label class="dh_search">Jméno nebo e-mail<input type="search" name="dh_q" maxlength="150" placeholder="Jméno, současný nebo dřívější e-mail" value="<?= h($dhFilters['q']) ?>"></label>
        <label>Od<input type="date" name="dh_od" value="<?= h($dhFilters['od']) ?>" required></label>
        <label>Do<input type="date" name="dh_do" value="<?= h($dhFilters['do']) ?>" required></label>
        <label>Kategorie<select name="dh_typ"><?php foreach(cb_dohled_kategorie() as $key=>$label): ?><option value="<?= h($key) ?>"<?= $dhFilters['typ']===$key?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
        <label>Výsledek<select name="dh_stav"><?php foreach($dhStates as $key=>$label): ?><option value="<?= h($key) ?>"<?= $dhFilters['stav']===$key?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
        <?php if($dhPush): ?><label>Druh oznámení<input name="dh_druh" maxlength="64" value="<?= h($dhFilters['druh']) ?>"></label><?php endif; ?>
        <label>Modul / aplikace<select name="dh_modul"><option value="">Všechny</option><?php foreach(($dhPush?['prihlaseni'=>'Přihlášení']:[])+['is'=>'IS','administrace'=>'Administrace','provoz'=>'Provoz','hr'=>'HR','smeny'=>'Směny','ukoly'=>'Úkoly','helpdesk'=>'Helpdesk','co_link'=>'Co-Link','co_tym'=>'Co-Tým','email'=>'E-mail'] as $key=>$label): ?><option value="<?= h($key) ?>"<?= $dhFilters['modul']===$key?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
        <?php if($dhFilters['osoba']): ?><input type="hidden" name="dh_osoba" value="<?= (int)$dhFilters['osoba'] ?>"><?php endif; ?>
        <button type="submit">Zobrazit</button>
        <a href="<?= h(cb_dohled_url($dhFilters,['q'=>'','osoba'=>0,'typ'=>'','stav'=>'','modul'=>'','strana'=>1])) ?>">Celkový přehled</a>
    </form>
    <nav class="dh_categories" aria-label="Kategorie událostí"><?php foreach(cb_dohled_kategorie() as $key=>$label): ?><a<?= $dhFilters['typ']===$key?' aria-current="page"':'' ?> href="<?= h(cb_dohled_url($dhFilters,['typ'=>$key,'strana'=>1])) ?>"><?= h($label) ?></a><?php endforeach; ?></nav>
    <?php if($dhData['people']): ?>
        <div class="dh_people"><strong>Nalezené účty:</strong><?php foreach($dhData['people'] as $person): ?>
            <a href="<?= h(cb_dohled_url($dhFilters,['q'=>'','osoba'=>(int)$person['id_user'],'strana'=>1])) ?>"><?= h($person['jmeno'] ?: 'Účet') ?> · <?= h($person['email']) ?> · ID <?= (int)$person['id_user'] ?></a>
        <?php endforeach; ?></div>
    <?php elseif($dhFilters['q']!=='' && !$dhFilters['osoba']): ?><p class="dh_note">Nenalezen účet. Přehled přesto hledá adresu přímo mezi historickými příjemci zpráv.</p><?php endif; ?>
    <?php if($dhFilters['osoba']): $dhSelected=$dhData['selected']??null; ?><p><strong><?= h($dhSelected?($dhSelected['jmeno'].' · '.$dhSelected['email'].' · ID '.$dhSelected['id_user']):('Historie účtu ID '.$dhFilters['osoba'])) ?></strong> · <a href="<?= h(cb_dohled_url($dhFilters,['osoba'=>0,'strana'=>1])) ?>">Zrušit výběr účtu</a></p><?php endif; ?>
    <?php if($dhData['missing']): ?><p class="dh_warning">Nedostupné zdroje: <?= h(implode(', ',$dhData['missing'])) ?>. Přehled proto není úplný.</p><?php endif; ?>
    <?php if($dhPush): require __DIR__.'/admin_dohled_notifikace.php'; else: ?>
    <div class="dh_table_wrap"><table class="dh_table"><thead><tr><th>Čas</th><th>Kdo provedl</th><th>Událost</th><th>Koho se týká / příjemce</th><th>Výsledek</th><th>Podrobnosti</th></tr></thead><tbody>
    <?php if(!$dhData['rows']): ?><tr><td colspan="6">Pro období <?= h($dhFilters['od']) ?> až <?= h($dhFilters['do']) ?> a zvolené filtry nejsou zaznamenané události.<?php if($dhFilters['typ']!==''||$dhFilters['stav']!==''||$dhFilters['modul']!==''): ?> <a href="<?= h(cb_dohled_url($dhFilters,['typ'=>'','stav'=>'','modul'=>'','strana'=>1])) ?>">Zobrazit všechny události v tomto období</a><?php endif; ?></td></tr><?php endif; ?>
    <?php foreach($dhData['rows'] as $row): $dhDetailId='dh-detail-'.preg_replace('/[^a-zA-Z0-9_-]/','-',$row['id']); ?>
        <tr class="dh_state_<?= h($row['stav']) ?> dh_action" data-dh-toggle="<?= h($dhDetailId) ?>" tabindex="0" aria-expanded="false" aria-controls="<?= h($dhDetailId) ?>">
            <td class="dh_time"><?= h((new DateTimeImmutable($row['cas'],new DateTimeZone('Europe/Prague')))->format('j. n. Y H:i:s')) ?></td>
            <td><?= h((int)$row['autor']>0?($row['autor_jmeno'] ?: 'Účet č. '.$row['autor']):'Neověřený původce') ?></td>
            <td><?= h($row['udalost']) ?><small><?= h(cb_dohled_kategorie()[$row['typ']]??$row['typ']) ?> · <?= h($row['modul']) ?></small></td>
            <td><?php if((int)$row['osoba']>0): ?><?= h($row['osoba_jmeno'] ?: 'Účet č. '.$row['osoba']) ?><?php endif; ?>
                <?php if($row['prijemce']!==''): ?><small>Adresát tehdy: <?= h($row['prijemce']) ?></small><?php elseif($row['ucet_email']): ?><small>Aktuální účet: <?= h($row['ucet_email']) ?></small><?php endif; ?>
            </td>
            <td><?= h($dhStates[$row['stav']]??'Nezjištěno') ?></td>
            <td><button type="button" class="dh_detail_button" aria-expanded="false" aria-controls="<?= h($dhDetailId) ?>">Detail (<?= count($row['children'])+1 ?>)</button></td>
        </tr>
        <tr id="<?= h($dhDetailId) ?>" class="dh_detail_row" hidden><td class="dh_detail_gutter" aria-hidden="true"></td><td colspan="5" class="dh_detail_cell"><div class="dh_detail">
            <div class="dh_detail_meta"><?= h($row['modul']) ?> · <?= h($row['id']) ?><?php if($row['detail']!==''): ?> · <?= nl2br(h($row['detail'])) ?><?php endif; ?></div>
            <?php if($row['children']): ?><table class="dh_steps"><thead><tr><th>Čas</th><th>Krok</th><th>Příjemce</th><th>Výsledek</th><th>Podrobnosti / vazba</th></tr></thead><tbody>
            <?php foreach($row['children'] as $child): ?><tr><td><?= h($child['cas']) ?></td><td><?= h($child['udalost']) ?></td><td><?= h($child['prijemce']) ?></td><td><?= h($dhStates[$child['stav']]??$child['stav']) ?></td><td><?= nl2br(h($child['detail'])) ?><small><?= h($child['id'].' · '.$child['vazba']) ?></small></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?>
        </div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <div class="cb_table_footer list-bottom" aria-label="Stránkování událostí">
        <div class="cb_table_footer_summary">Zobrazuji řádky <?= $dhData['total']?$dhData['offset']+1:0 ?>–<?= $dhData['offset']+count($dhData['rows']) ?> z celkem <strong><?= $dhData['total'] ?></strong></div>
        <div class="pagination-icon">
            <?php foreach(['«'=>1,'‹'=>max(1,$dhFilters['strana']-1),'›'=>min($dhData['pages'],$dhFilters['strana']+1),'»'=>$dhData['pages']] as $label=>$page): $disabled=in_array($label,['«','‹'],true)?$dhFilters['strana']<=1:$dhFilters['strana']>=$dhData['pages']; ?>
                <?php if($label==='›'): ?><span class="page-current"><?= $dhFilters['strana'] ?> / <?= $dhData['pages'] ?></span><?php endif; ?>
                <a class="icon-btn<?= $disabled?' disabled':'' ?>" aria-label="<?= h(['«'=>'První stránka','‹'=>'Předchozí stránka','›'=>'Další stránka','»'=>'Poslední stránka'][$label]) ?>"<?= $disabled?' aria-disabled="true" tabindex="-1"':'' ?> href="<?= $disabled?'#':h(cb_dohled_url($dhFilters,['strana'=>$page])) ?>"><?= $label ?></a>
            <?php endforeach; ?>
        </div>
        <label class="cb_table_footer_size">Zobrazovat <select name="dh_pocet" form="dh-filter-form" data-dh-page-size class="filter-input"><?php foreach([25,50,100] as $count): ?><option value="<?= $count ?>"<?= $dhFilters['pocet']===$count?' selected':'' ?>><?= $count ?> řádků</option><?php endforeach; ?></select></label>
    </div>
    <?php if(!empty($dhData['technical'])): ?><details class="dh_technical"><summary>Technické události bez jednoznačné vazby (<?= count($dhData['technical']) ?>)</summary>
        <p class="dh_note">Tyto záznamy nemají jednoznačně přiřazenou uživatelskou akci. Nejsou přimíchané k jinému pokusu. Zobrazeno nejvýše 100 nejnovějších; pro další zúž období nebo kontakt.</p>
        <table class="dh_steps"><tbody><?php foreach(array_slice(array_reverse($dhData['technical']),0,100) as $item): ?><tr><td><?= h($item['cas']) ?></td><td><?= h($item['udalost']) ?></td><td><?= h($item['prijemce']) ?></td><td><?= h($dhStates[$item['stav']]??$item['stav']) ?></td><td><?= nl2br(h($item['detail'])) ?><small><?= h($item['id']) ?></small></td></tr><?php endforeach; ?></tbody></table>
    </details><?php endif; ?>
    <?php if(!$dhPush): ?><p class="dh_note">SMTP ani push přijetí nepotvrzuje doručení či přečtení. Detail odlišuje vazbu podle ID od časové souvislosti účtu, příjemce a účelu. Nejednoznačné technické kroky zůstávají oddělené. Starší evidence nerozlišuje všechny první vstupy a obnovy hesla ani nezaznamenává každou změnu hesla či PINu.</p><?php endif; ?>
</section>
