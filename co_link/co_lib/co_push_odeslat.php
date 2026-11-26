<?php
/* Předá doručení zprávy ze stávající fronty Co-Linku do společné služby. */
declare(strict_types=1);
require_once __DIR__ . '/co_push_obsah.php';
require_once __DIR__ . '/co_push_opakovat.php';
require_once __DIR__ . '/../co_db/co_push_pokus_dokoncit.php';
require_once __DIR__.'/../../common/notifikace/notifikace.php';

/** Stejný klíč chrání před duplicitou, i když starou položku nelze uzavřít hned po převzetí. */
function co_push_odeslat(string $baseUrl, array $r): void
{
    $id = (int)$r['id'];
    try {
        $request = ['zdroj'=>'co_link','druh'=>'nova_zprava','aplikace'=>'co_link','prijemce'=>(int)$r['uzivatel'],
            'klic'=>'zprava:'.$r['zprava'],'vazba'=>(int)$r['zprava'],'vyprsi'=>strtotime($r['vytvoreno'])+3600];
        $payload = co_push_obsah($baseUrl,$r);
        $payload['url'] = cb_notifikace_detail('co_link',['konverzace'=>(int)$r['konverzace']]);
        cb_notifikace_odeslat(db(), $request, (int)$r['zarizeni'], $payload);
        co_push_pokus_dokoncit($id);
    } catch(Throwable $e) {
        error_log('Co-Link push: '.get_class($e)); co_push_opakovat($id,(int)$r['pokusy']);
    }
}
