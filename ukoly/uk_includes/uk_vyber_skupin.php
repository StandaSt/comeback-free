<?php
/* Vyber pracovnich skupin HR a levelu pro hromadne ukoly a pozvanky; clenove se urci pri ulozeni. */
declare(strict_types=1);
$ukGroupRoles=uk_sql($db,'SELECT id_role,role FROM cis_role WHERE aktivni=1 ORDER BY id_role')->get_result()->fetch_all(MYSQLI_ASSOC);
$ukGroupLevels=uk_sql($db,'SELECT id,nazev FROM uk_level WHERE aktivni=1 ORDER BY poradi')->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<details><summary>Vybrat příjemce také podle skupin HR nebo levelů</summary><div class="uk-fields">
<label>Pracovní skupiny HR<select name="role_prijemci[]" multiple size="5"><?php foreach($ukGroupRoles as $ukGroup): ?><option value="<?= (int)$ukGroup['id_role'] ?>"><?= h($ukGroup['role']) ?></option><?php endforeach; ?></select></label>
<label>Levely<select name="level_prijemci[]" multiple size="5"><?php foreach($ukGroupLevels as $ukGroup): ?><option value="<?= (int)$ukGroup['id'] ?>"><?= h($ukGroup['nazev']) ?></option><?php endforeach; ?></select></label>
</div><p class="uk-muted">Přidají se lidé ve vaší působnosti HR. Seznam se uloží napevno, pozdější změny pozic ho nezmění.</p></details>
