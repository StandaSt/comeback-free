<?php
/* Co-Tym: male vykreslovaci pomucky sdilene mobilnim vstupem a vnorenym modulem IS. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_auth.php';
require_once __DIR__.'/uk_stavy.php';

/** Kazdy formular nese vlastni CSRF a optimistickou verzi zadani. */
function uk_tym_form(string $action,?array $task=null,bool $upload=false): void
{
    echo '<form method="post" class="uk-tym-form" action="'.h(cb_root_url('ukoly/uk_ajax/uk_tym_akce.php')).'"'.($upload?' enctype="multipart/form-data"':'').'>';
    echo '<input type="hidden" name="cb_crf" value="'.h(cb_crf_token()).'"><input type="hidden" name="akce" value="'.h($action).'">';
    if(uk_tym_v_is())echo '<input type="hidden" name="uk_obal" value="is">';
    if($task)echo '<input type="hidden" name="id" value="'.(int)$task['id'].'"><input type="hidden" name="verze" value="'.(int)$task['verze'].'">';
}

/** U casu nezverejnuje interní format databaze a neplatnou hodnotu nezamaskuje dnesnim datem. */
function uk_tym_cas(?string $value): string { return $value?(new DateTimeImmutable($value))->format('d. m. Y H:i'):'Bez termínu'; }

/** Ve formulari ukaze lidi misto technickeho cisla vetve. */
function uk_tym_prideleni_popis(array $assignment,array $members,array $names): string
{
    $labels=[];foreach($members as $m)if((int)$m['prideleni']===(int)$assignment['id']&&$m['odebran']===null)$labels[]=$names[$m['uzivatel_typ'].':'.$m['uzivatel']]??'Účastník';
    return $labels?implode(', ',array_unique($labels)):'Dřívější řešení';
}

/** Moznosti adresare maji ciselny typ a ID; cely klic se znovu validuje pri zapisu. */
function uk_tym_vyber_lidi(array $people,bool $multiple=true,array $selected=[]): void
{
    echo '<label data-uk-people-native>Řešitel'.($multiple?'é':'').'<select name="prijemci[]"'.($multiple?' multiple size="5"':'').' required>';
    if (!$multiple) echo '<option value="" disabled'.(!$selected?' selected':'').'>Vyberte řešitele</option>';
    foreach($people as $p){$key=uk_tym_klic($p);echo '<option value="'.h($key).'"'.(in_array($key,$selected,true)?' selected':'').'>'.h($p['jmeno']).($p['typ']===2?' · externista':'').'</option>';}
    echo '</select></label>';
}

/** Prehledove karty pouzivaji shodny kompaktní format na PC i na telefonu. */
function uk_tym_karta(array $t): void
{
    $pct=(int)($t['procenta_rucne']??$t['procenta']);
    echo '<a class="uk-tym-card" href="'.h(uk_tym_url(['id'=>(int)$t['id']])).'"><div class="uk-tym-card-top"><span>'.($t['typ']==='projekt'?'Projekt':'Úkol').' #'.(int)$t['id'].'</span><b>'.$pct.' %</b></div><h3>'.h($t['nazev']).'</h3><progress max="100" value="'.$pct.'">'.$pct.' %</progress><div class="uk-tym-card-bottom"><span>'.h(uk_stavy()[$t['stav']]??$t['stav']).'</span><time>'.h(uk_tym_cas($t['termin'])).'</time></div></a>';
}
