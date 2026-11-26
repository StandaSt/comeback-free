<?php
declare(strict_types=1);
/* Připravuje obsah směn pro společné doručování; výsledek odesílání je oddělený od rozpisu. */
require_once __DIR__.'/../../common/notifikace/notifikace.php';

/** Předá oznámení aktuálním zařízením zaměstnance, opakování řídí společná fronta. */
function cb_smeny_push_odeslat(array $notice): string
{
    $user=(int)($notice['id_user']??0);
    if($user<=0)return 'bez_zarizeni';
    $id=(int)$notice['id_smeny_oznameni'];
    $request=['zdroj'=>'smeny','druh'=>(string)$notice['typ'],'aplikace'=>'is','prijemce'=>$user,
        'klic'=>'smeny:'.$id,'vazba'=>$id,'vyprsi'=>time()+86400];
    $devices=cb_push_load_devices($user);
    if (!$devices) {
        cb_notifikace_bez_pokusu(db(),$request,'Není uložen použitelný odběr oznámení.');
        return 'bez_zarizeni';
    }
    $content=json_decode($notice['obsah'],true,512,JSON_THROW_ON_ERROR);
    $text=cb_smeny_oznameni_push_text($notice['typ'],$content);
    // Absolutní odkaz vede na konkrétní oznámení; modál ověří přihlášeného příjemce.
    $payload=['type'=>'SMENY','title'=>$text['title'],'body'=>$text['body'],
        'tag'=>'cb-smeny-'.$id,'url'=>cb_notifikace_detail('smeny',['m'=>'smeny','page'=>'me_smeny','oznameni'=>$id])];
    $failed=false;$delivered=false;
    foreach($devices as $device) {
        $result=cb_notifikace_odeslat(db(),$request,(int)$device['id'],$payload);
        $delivered=$delivered || $result['stav']==='prijato';
        $failed=$failed || $result['stav']!=='prijato';
    }
    return $delivered?'odeslano':($failed?'ceka':'bez_zarizeni');
}
