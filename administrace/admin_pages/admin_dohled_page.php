<?php
declare(strict_types=1);
/* Chrání dohled právem 108 a směruje kategorii Notifikace na jednotlivé pokusy. */
require_once __DIR__.'/../admin_lib/admin_dohled.php';
if (!cb_dohled_povolen()) {
    http_response_code(403);
    echo '<p>Nemáte právo zobrazit dohled událostí (108).</p>';
    return;
}
require_once __DIR__.'/../admin_db/admin_dohled_db.php';
require_once __DIR__.'/../admin_db/admin_dohled_notifikace_db.php';
try {
    $dhFilters=cb_dohled_filtry($_GET);
    $dhData=$dhFilters['typ']==='notifikace' ? cb_dohled_notifikace_nacist(db(),$dhFilters) : cb_dohled_nacist(db(),$dhFilters);
    require __DIR__.'/../admin_includes/admin_dohled_prehled.php';
} catch (InvalidArgumentException $error) {
    echo '<p class="txt_cervena">'.h($error->getMessage()).'</p><a href="'.h(cb_root_url('index.php?m=administrace&page=dohled_problemu')).'">Obnovit filtry</a>';
} catch (Throwable $error) {
    echo '<p class="txt_cervena">'.h(cb_admin_chyba_text($error,'Čtení dohledu problémů')).'</p>';
}
