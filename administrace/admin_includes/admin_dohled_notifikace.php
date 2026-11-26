<?php
declare(strict_types=1);
/* Zobrazuje pokusy o doručení i obnovu odběru, bez obsahu zprávy a soukromých adres. */
if (!cb_dohled_povolen()) { http_response_code(403); return; }
$labels = [
    'prijato'=>'Přijato poskytovatelem', 'selhalo'=>'Odmítnuto poskytovatelem',
    'neodeslano'=>'Neodesláno', 'starsi_selhani'=>'Neúspěšný záznam', 'nezjisteno'=>'Výsledek neznámý',
    'zahajeno'=>'Zahájeno', 'ceka'=>'Čeká na opakování', 'ceka_na_odber'=>'Čeká na nový odběr',
    'preskoceno'=>'Přeskočeno', 'vyprselo'=>'Vypršelo', 'obnoven'=>'Odběr obnoven',
    'prijato_smtp'=>'Přijato SMTP serverem', 'selhalo_smtp'=>'Chyba SMTP', 'selhala_obnova'=>'Obnova se nezdařila',
];
$apps = ['is'=>'IS','prihlaseni'=>'Přihlášení','co_link'=>'Co-Link','co_tym'=>'Co-Tým',
    'smeny'=>'Směny','helpdesk'=>'HelpDesk','provoz'=>'Provoz','ukoly'=>'Úkoly','hr'=>'HR','administrace'=>'Administrace'];
?>
<div class="dh_table_wrap"><table class="dh_table">
    <thead><tr><th>Čas</th><th>Zdroj a druh</th><th>Příjemce</th><th>Aplikace a připojení</th><th>Pokus</th><th>Výsledek</th><th>Podrobnosti</th></tr></thead>
    <tbody>
    <?php if (!$dhData['rows']): ?><tr><td colspan="7">Zvoleným filtrům neodpovídá žádný záznam.</td></tr><?php endif; ?>
    <?php foreach ($dhData['rows'] as $row):
        $state = in_array($row['stav'],['prijato','prijato_smtp'],true) ? 'ok'
            : (in_array($row['stav'],['starsi_selhani','selhalo','neodeslano','nezjisteno','selhalo_smtp','selhala_obnova'],true) ? 'chyba' : 'info');
        $detail = 'dh-push-'.$row['evidence'].'-'.(int)$row['id'];
        $account = (int)$row['typ_prijemce']===2 ? 'Externí účet' : 'Účet IS';
    ?>
        <tr class="dh_action dh_state_<?= h($state) ?>" data-dh-toggle="<?= h($detail) ?>" tabindex="0" aria-expanded="false" aria-controls="<?= h($detail) ?>">
            <td class="dh_time"><?= h((new DateTimeImmutable($row['cas'],new DateTimeZone('Europe/Prague')))->format('j. n. Y H:i:s')) ?></td>
            <td><?= h($apps[$row['zdroj']] ?? $row['zdroj']) ?><small><?= h($row['druh']) ?></small></td>
            <td><?= h($row['jmeno'] ?: $account) ?><small><?= h($account) ?> · ID <?= (int)$row['prijemce'] ?></small></td>
            <td><?= h($apps[$row['aplikace']] ?? $row['aplikace']) ?><?= $row['zarizeni']?' · '.(int)$row['zarizeni']:'' ?><small><?= $row['odber']?'Odběr '.(int)$row['odber']:'' ?></small></td>
            <td><?= $row['poradi']===null?'–':(int)$row['poradi'] ?></td>
            <td><?= h($labels[$row['stav']] ?? $row['stav']) ?><?= $row['http']?' · HTTP '.(int)$row['http']:'' ?></td>
            <td><button type="button" class="dh_detail_button" aria-expanded="false" aria-controls="<?= h($detail) ?>">Detail</button>
                <?php if ($row['duvod']!==''): ?><small><?= h($row['duvod']) ?></small><?php endif; ?></td>
        </tr>
        <tr id="<?= h($detail) ?>" class="dh_detail_row" hidden><td class="dh_detail_gutter" aria-hidden="true"></td><td colspan="6" class="dh_detail_cell"><div class="dh_detail">
            <?php if ($row['doruceni']): ?>
                <p>Oznámení <?= (int)$row['oznameni'] ?> · platí do <?= h($row['vyprsi']) ?> · <?= h($labels[$row['stav_doruceni']] ?? $row['stav_doruceni']) ?>
                   <?= $row['id_zdroje'] ? ' · zdrojový záznam '.(int)$row['id_zdroje'] : '' ?>
                   <?= $row['dalsi_pokus'] ? ' · další pokus '.h($row['dalsi_pokus']) : '' ?></p>
                <table class="dh_steps"><thead><tr><th>Pokus</th><th>Čas</th><th>Odběr</th><th>Výsledek</th><th>Důvod</th></tr></thead><tbody>
                <?php foreach ($dhData['pokusy'][(int)$row['doruceni']] ?? [] as $attempt): ?>
                    <tr><td><?= (int)$attempt['poradi'] ?></td><td><?= h($attempt['kdy']) ?></td>
                        <td><?= $attempt['odber'] ? (int)$attempt['odber'] : '–' ?></td>
                        <td><?= h($labels[$attempt['stav']] ?? $attempt['stav']) ?><?= $attempt['http']?' · HTTP '.(int)$attempt['http']:'' ?></td>
                        <td><?= h(cb_dohled_text((string)$attempt['duvod'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php else: ?><p>Záznam <?= (int)$row['id'] ?><?= $row['id_zdroje']?' · zdrojový záznam '.(int)$row['id_zdroje']:'' ?>.</p><?php endif; ?>
        </div></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
