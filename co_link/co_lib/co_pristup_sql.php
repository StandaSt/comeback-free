<?php
/* Co-Link: sdílí přístup podle členství a HR slotů/funkcí pro jednu osobu i hromadný přehled nepřečtených zpráv. */
declare(strict_types=1);

/** Clenstvi kanalu je soucet vyberu; zmena HR udaju odebere i pristup k historii a priloham. */
function co_pristup_sql(int $user, string $alias = 'k'): string
{
    return co_pristup_podminka_sql((string)max(0,$user),$alias);
}

/** Sdílí pravidla pro konkrétní osobu i nepřečtené ve statistice; přijímá jen interní identifikátory. */
function co_pristup_podminka_sql(string $user,string $alias): string
{
    if (!preg_match('/^(?:[0-9]+|u\.id_user)$/D',$user)||!preg_match('/^[a-z][a-z0-9_]*$/Di',$alias)) {
        throw new InvalidArgumentException('Neplatný interní identifikátor přístupu.');
    }
    return "(EXISTS(SELECT 1 FROM co_clen c WHERE c.konverzace=$alias.id AND c.uzivatel=$user)
      OR ($alias.typ='kanal' AND ($alias.pristup_vsem=1
        OR EXISTS(SELECT 1 FROM co_pristup r JOIN hr_slot s ON s.id_slot=r.hodnota AND s.id_person=$user
          WHERE r.konverzace=$alias.id AND r.druh='slot' AND s.platny=1 AND s.zruseno IS NULL
          AND (s.platnost_od IS NULL OR s.platnost_od<=CURDATE()) AND (s.platnost_do IS NULL OR s.platnost_do>=CURDATE()))
        OR EXISTS(SELECT 1 FROM co_pristup r JOIN hr_funkce f ON f.id_funkce=r.hodnota AND f.id_person=$user
          WHERE r.konverzace=$alias.id AND r.druh='funkce' AND f.platny=1
          AND (f.platnost_od IS NULL OR f.platnost_od<=CURDATE()) AND (f.platnost_do IS NULL OR f.platnost_do>=CURDATE())))))";
}
