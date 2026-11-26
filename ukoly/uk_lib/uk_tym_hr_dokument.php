<?php
declare(strict_types=1);
/* Účel: Předá autorizovaný originál HR jako běžnou přílohu nového úkolu. */
require_once __DIR__.'/../../common/db/db_prava.php';
require_once __DIR__.'/../../hr/hr_db/dokumenty_uchazecu.php';

/** Přílohu lze převzít jen z vlastní ověřené relace IS a z dostupné karty HR. */
function uk_tym_hr_dokument(mysqli $db, array $actor, int $id, int $version): array
{
    $user = (int)($actor['id'] ?? 0);
    if ((int)($actor['typ'] ?? 0) !== 1 || empty($_SESSION['login_ok'])
        || $user !== (int)($_SESSION['cb_user']['id_user'] ?? 0)) {
        throw new DomainException('Dokument HR lze přiložit pouze z přihlášeného IS.');
    }
    cb_db_prava_nacti_do_session($db, $user);
    if (!cb_pravo_ma(301)) throw new DomainException('Nemáte přístup k dokumentům HR.');
    $document = hr_dokument_original($db, $user, $id, $version);
    if (!$document) throw new DomainException('Dokument HR již není dostupný nebo k němu nemáte přístup.');
    if ((int)$document['velikost'] > 20*1024*1024) throw new DomainException('Dokument překračuje limit přílohy úkolu 20 MB.');
    return $document;
}

/** Soubor se čte až při uložení úkolu, po nové kontrole přístupu a stavu dokumentu. */
function uk_tym_hr_priloha(mysqli $db, array $actor, int $id, int $version): array
{
    return ['prilohy'=>static function() use ($db, $actor, $id, $version): iterable {
        $document = uk_tym_hr_dokument($db, $actor, $id, $version);
        $bytes = file_get_contents($document['path'], false, null, 0, 20*1024*1024+1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 20*1024*1024) {
            throw new DomainException('Přílohu úkolu se nepodařilo přečíst nebo překračuje 20 MB.');
        }
        yield ['nazev'=>$document['download_name'], 'obsah'=>$bytes];
    }];
}
