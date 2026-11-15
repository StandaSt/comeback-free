<?php
declare(strict_types=1);
/* Účel: Kompaktní správa Veřejného info: volby před obsahem, popisky vlevo, náhled příjemců a archiv se zarovnanými sloupci nadpisu, autora a přečtení. */
require_once __DIR__.'/../lib/verejne_info.php';
require_once __DIR__.'/../../common/lib/admin_sdeleni.php';
$sdFirmy=cb_provoz_sdeleni_firmy(db(),cb_sdeleni_user());
$sdPage=max(0,(int)($_GET['sd_strana']??0));
$sdId=max(0,(int)($_GET['sd_id']??0));
$sdArchive=cb_sdeleni_admin_archiv(db(),$sdFirmy,$sdId,$sdPage*50);
$sdMore=count($sdArchive)>50;$sdArchive=array_slice($sdArchive,0,50);
?>
<div class="sd_admin" data-sdeleni-admin>
    <details class="sd_compose"<?= $sdId===0?' open':'' ?>>
        <summary>Nové sdělení</summary>
        <form method="post" action="<?= h(cb_root_url('index.php')) ?>" class="sd_form" data-sdeleni-form>
            <?php // Druh, platnost a příjemce zvolíme před zadáním obsahu; pole mají popisky ve společném levém sloupci. ?>
            <div class="sd_form_row">
                <label>Druh sdělení<select name="id_druh" required><option value="">Vyberte druh sdělení</option></select></label>
                <label>Platnost ve dnech<input name="dny" type="number" min="1" max="10" value="3" required></label>
                <label>Příjemci<select name="rezim" required><option value="">Vyberte příjemce</option><option value="vsichni">Všichni aktivní</option><option value="skupina">Skupina</option><option value="jednotlivec">Konkrétní uživatelé</option></select></label>
            </div>
            <div class="sd_filters" data-sdeleni-skupina hidden>
                <?php foreach (['role'=>'Role','sloty'=>'Pracovní slot','pobocky'=>'Pobočky'] as $sdKey=>$sdLabel): ?>
                    <fieldset><legend><?= h($sdLabel) ?></legend><div data-sdeleni-list="<?= h($sdKey) ?>"></div></fieldset>
                <?php endforeach; ?>
            </div>
            <div class="sd_users" data-sdeleni-jednotlivec hidden>
                <span class="sd_users_label">Uživatelé</span>
                <details class="sd_users_picker">
                    <summary data-sdeleni-users-summary>Vyberte uživatele</summary>
                    <div class="sd_users_list" data-sdeleni-users role="group" aria-label="Uživatelé"></div>
                </details>
            </div>
            <label class="sd_form_field"><span>Nadpis</span><input name="nadpis" maxlength="120" required></label>
            <label class="sd_form_field sd_form_field_body"><span>Text</span><textarea name="obsah" rows="3" maxlength="1000" required></textarea></label>
            <button class="sd_button" type="submit" data-sdeleni-preview-btn disabled>Zobrazit náhled a příjemce</button>
        </form>
        <p class="sd_status" data-sdeleni-status role="status"></p>
        <section class="sd_preview" data-sdeleni-preview hidden>
            <div class="sd_note"><span class="sd_kind" data-sdeleni-preview-kind></span> <strong data-sdeleni-preview-title></strong><p data-sdeleni-preview-body></p></div>
            <p data-sdeleni-preview-count></p>
            <ol class="sd_names" data-sdeleni-preview-names></ol>
            <button class="sd_button" type="button" data-sdeleni-publish>Zveřejnit sdělení</button>
        </section>
    </details>
    <section data-sdeleni-admin-archive>
    <h2 class="sd_title">Archiv sdělení</h2>
    <?php if ($sdArchive===[]): ?><p>Žádná sdělení.</p><?php endif; ?>
    <?php foreach ($sdArchive as $sd): ?>
        <?php // Pevné sloupce odliší autora a zarovnají počty i při různých délkách nadpisů a jmen. ?>
        <details class="sd_archive_item sd_archive_fold" data-sdeleni-item="<?= (int)$sd['id_sdeleni'] ?>"<?= $sdId>0?' open':'' ?>>
            <summary class="sd_archive_summary">
                <span class="sd_meta sd_archive_id"><?= (int)$sd['id_sdeleni'] ?></span>
                <strong class="sd_archive_subject"><?= h($sd['nadpis']) ?></strong>
                <span class="sd_archive_author"><?= h($sd['autor']?:'Uživatel #'.$sd['id_user_vytvoril']) ?></span>
                <span class="sd_archive_counts">Zobrazeno <?= (int)$sd['zobrazeno_pocet'] ?> z <?= (int)$sd['celkem'] ?> (přečteno <?= (int)$sd['precteno_pocet'] ?>)</span>
                <span class="sd_archive_toggle">Detail</span>
            </summary>
            <div class="sd_archive_detail">
            <p class="sd_text"><?= h($sd['obsah']) ?></p>
            <p class="sd_meta"><?= h($sd['druh_nazev']) ?> · <?= h($sd['autor']?:'Uživatel #'.$sd['id_user_vytvoril']) ?><?= $sd['autor_pozice']?' · '.h($sd['autor_pozice']):'' ?> · <?= h(cb_sdeleni_cas($sd['odeslano'])) ?> · Platnost do <?= h(cb_sdeleni_cas($sd['platnost_do'])) ?></p>
            <form class="sd_form" data-sdeleni-edit-form hidden>
                <input type="hidden" name="id_sdeleni" value="<?= (int)$sd['id_sdeleni'] ?>">
                <input type="hidden" name="verze" value="<?= h(hash('sha256',$sd['nadpis']."\0".$sd['obsah'])) ?>">
                <label>Nadpis<input name="nadpis" maxlength="120" value="<?= h($sd['nadpis']) ?>" required></label>
                <label>Text<textarea name="obsah" rows="4" maxlength="1000" required><?= h($sd['obsah']) ?></textarea></label>
                <p class="sd_meta">Příjemci, platnost a potvrzení přečtení zůstanou zachované.</p>
                <button class="sd_button" type="submit">Uložit změny</button>
                <button class="sd_button" type="button" data-sdeleni-edit-cancel>Zrušit</button>
            </form>
            <p class="sd_status" data-sdeleni-item-status role="status"></p>
            <?php if ($sdId>0): $sdRecipients=cb_sdeleni_admin_prijemci(db(),$sdId); ?>
                <div class="sd_table_scroll"><table class="sd_table"><thead><tr><th>Uživatel</th><th>Zobrazeno</th><th>Přečteno</th></tr></thead><tbody>
                <?php foreach ($sdRecipients as $person): ?><tr><td><?= h($person['jmeno']?:'Uživatel #'.$person['id_user']) ?></td><td><?= h(cb_sdeleni_cas($person['zobrazeno'])) ?></td><td><?= h(cb_sdeleni_cas($person['precteno'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <?php // Navigace a ovládání sdílejí jediný kompaktní řádek. ?>
            <div class="sd_archive_footer">
                <?php if ($sdId===0): ?>
                    <a data-sdeleni-nav href="<?= h(cb_root_url('index.php?m=provoz&page=sdeleni&sd_id='.(int)$sd['id_sdeleni'])) ?>">Příjemci a časy přečtení</a>
                <?php else: ?>
                    <a data-sdeleni-nav href="<?= h(cb_root_url('index.php?m=provoz&page=sdeleni')) ?>">Zpět na všechna sdělení</a>
                <?php endif; ?>
                <div data-sdeleni-actions>
                    <button class="sd_button" type="button" data-sdeleni-edit>Upravit sdělení</button>
                    <?php if ($sd['aktivni']): ?><button class="sd_button" type="button" data-sdeleni-stop>Ukončit zobrazování</button><?php else: ?><span class="sd_meta">Zobrazování ukončeno</span><?php endif; ?>
                </div>
            </div>
            </div>
        </details>
    <?php endforeach; ?>
    <?php if ($sdId===0): ?><nav class="sd_pagination" aria-label="Stránky archivu">
        <?php if ($sdPage>0): ?><a href="<?= h(cb_root_url('index.php?m=provoz&page=sdeleni&sd_strana='.($sdPage-1))) ?>">Novější</a><?php endif; ?>
        <?php if ($sdMore): ?><a href="<?= h(cb_root_url('index.php?m=provoz&page=sdeleni&sd_strana='.($sdPage+1))) ?>">Starší</a><?php endif; ?>
    </nav><?php endif; ?>
    </section>
</div>
