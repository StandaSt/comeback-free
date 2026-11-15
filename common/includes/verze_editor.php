<?php
/* Účel: Kompaktní řádkový formulář editace jedné novinky; hodnoty a oprávnění připravuje společný vstup. */
declare(strict_types=1);
?>
<form class="cb_verze_editor" data-verze-form action="<?= h(cb_root_url('index.php?cb_verze=upravit')) ?>" method="post">
    <input type="hidden" name="id" value="<?= (int)$radek['id'] ?>">
    <input type="hidden" name="revize" value="<?= h(cb_verze_revize($radek)) ?>">
    <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
    <div class="cb_verze_fields">
        <label>Datum<input type="date" name="datum" min="1000-01-01" max="9999-12-31" value="<?= h($radek['datum']) ?>" required></label>
        <label>Typ<select name="typ" required><?php foreach (cb_verze_typy() as $id => $nazev): ?><option value="<?= $id ?>"<?= (int)$radek['typ'] === $id ? ' selected' : '' ?>><?= h($nazev) ?></option><?php endforeach; ?></select></label>
        <label>Modul<select name="id_modul" required><option value="0">Obecná změna IS</option><?php foreach ($moduly as $modul): ?><option value="<?= (int)$modul['id_modul'] ?>"<?= (int)$radek['id_modul'] === (int)$modul['id_modul'] ? ' selected' : '' ?>><?= h($modul['modul']) ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Text novinky<textarea name="obsah" rows="3" maxlength="4000" required><?= h($radek['obsah']) ?></textarea></label>
    <div class="cb_verze_form_akce"><button type="submit" class="head_task_btn">Uložit</button><button type="button" class="head_task_btn" data-verze-cancel>Zrušit</button></div>
    <p class="cb_verze_chyba" role="status" data-verze-error></p>
</form>
