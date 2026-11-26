<?php
declare(strict_types=1);
/* Zjišťuje zobrazovaný název prohlížeče z jeho hlaviček; název nikdy neslouží jako důkaz zařízení ani oprávnění. */

/** Pevné názvy brání uložení libovolného textu hlavičky do historie nebo uživatelské zprávy. */
function cb_prohlizec_nazvy(): array
{
    return ['Samsung Internet','Microsoft Edge','Opera','Firefox','Brave','Google Chrome','Safari','Android WebView'];
}

/** Specifické značky mají přednost před Chrome/Safari, které obsahují také řetězce ostatních prohlížečů. */
function cb_prohlizec_nazev(string $ua,string $hints=''): string
{
    foreach(['SamsungBrowser/'=>'Samsung Internet','Edg(?:e|A|iOS)?/'=>'Microsoft Edge',
        '(?:OPR|OPiOS|Opera)/'=>'Opera','(?:Firefox|FxiOS)/'=>'Firefox','Brave/'=>'Brave'] as $pattern=>$label){
        if(preg_match('~'.$pattern.'~i',$ua)===1)return $label;
    }
    foreach(['Samsung Internet','Samsung Browser','Microsoft Edge','Opera','Firefox','Brave','Google Chrome'] as $brand){
        if(preg_match('~"'.preg_quote($brand,'~').'"\s*;\s*v=~i',$hints)===1)return $brand==='Samsung Browser'?'Samsung Internet':$brand;
    }
    if(preg_match('~(?:;\s*wv\)|\bVersion/4\.0.*Chrome/)~i',$ua)===1)return 'Android WebView';
    if(preg_match('~(?:Chrome|CriOS)/~i',$ua)===1)return 'Google Chrome';
    if(preg_match('~Version/[\d.]+.*Safari/~i',$ua)===1)return 'Safari';
    return '';
}

/** Aktuální požadavek nesmí převzít starou diagnostiku jiné záložky nebo e-mailového prohlížeče. */
function cb_prohlizec_aktualni(): string
{
    return cb_prohlizec_nazev((string)($_SERVER['HTTP_USER_AGENT']??''),(string)($_SERVER['HTTP_SEC_CH_UA']??''));
}
