<?php
/* Co-Tym: navigace v IS i samostatne aplikaci a pevne absolutni odkazy pro emaily. */
declare(strict_types=1);
require_once __DIR__.'/../../common/lib/app.php';

/** Vnorene odkazy zustanou v IS; pozvanky a externi ucty pouzivaji samostatny vstup. */
function uk_tym_v_is(): bool
{
    return (defined('CB_EMBEDDED_MODULE')&&CB_EMBEDDED_MODULE==='ukoly')||(defined('UK_TYM_V_IS')&&UK_TYM_V_IS===true);
}

/** Relativni cesta neprebira Host hlavicku a povoluje jen parametry vlastni aplikace. */
function uk_tym_url(array $params=[],bool $standalone=false): string
{
    $root=uk_tym_koren();
    if(!$standalone&&uk_tym_v_is())return $root.'/index.php?'.http_build_query(['m'=>'ukoly']+$params);
    return $root.'/ukoly/index.php'.($params?'?'.http_build_query($params):'');
}

/** Vnorene endpointy uk_ajax nesmeji zuzit koren aplikace na svuj vlastni adresar. */
function uk_tym_koren(): string
{
    $script=str_replace('\\','/',(string)($_SERVER['SCRIPT_NAME']??''));$module=strrpos($script,'/ukoly/');
    return $module!==false?substr($script,0,$module):rtrim(cb_root_url(''),'/');
}

/** Produkcni adresu sdili se stavajicim prihlasovacim emailem IS, nikoli s hlavickou pozadavku. */
function uk_tym_url_abs(array $params=[]): string
{
    $query=$params?'?'.http_build_query($params):'';
    return ($GLOBALS['PROSTREDI']??'')==='SERVER'?'https://comebacks.cz/ukoly/index.php'.$query:'http://localhost'.uk_tym_url($params,true);
}
