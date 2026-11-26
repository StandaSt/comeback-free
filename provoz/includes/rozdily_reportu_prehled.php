<?php
// Uzky prehled s vazenym make time, tooltipem chybejicich reportu IS a spolecnymi pridavanymi poznamkami; filtry obnovuji pouze PP.
declare(strict_types=1);
if (!isset($rrData)) { return; }
$rrFilters=$rrData['filters'];
$rrMonths=[1=>'Leden',2=>'Únor',3=>'Březen',4=>'Duben',5=>'Květen',6=>'Červen',7=>'Červenec',8=>'Srpen',9=>'Září',10=>'Říjen',11=>'Listopad',12=>'Prosinec'];
$_SESSION['rr_note_token']??=bin2hex(random_bytes(24));
$rrNotes=$rrData['notes']??['ready'=>false,'items'=>[]];
$rrOnly=$rrFilters['only']==='differences';
// Kazdy radek tooltipu ukazuje konkretni provozni den a pobocku z aktualniho vyberu.
$rrMissingIsLines=[];
foreach ($rrData['missing_is_reports'] as $rrMissing) {
    $rrMissingIsLines[]=cb_format('d',$rrMissing['date']).' — '.($rrData['branches'][$rrMissing['branch']]??('Pobočka '.$rrMissing['branch']));
}
$rrMissingIsTooltip=$rrMissingIsLines===[]?'V aktuálním výběru nechybí žádný report v IS.':implode("\n",$rrMissingIsLines);

/** Souhrn procent a prumernych casu je oznaceny prumer ulozenych dennich hodnot, nikoli jejich soucet. */
$rrTotal=static function (array $row,string $side): ?float {
    if ($row['aggregate']==='none' || ($side==='google' && !$row['google'])) { return null; }
    if($row['aggregate']==='weighted'){
        return $row[$side.'_weight_count']>0?$row[$side.'_weight_sum']/$row[$side.'_weight_count']:null;
    }
    $n=$row[$side.'_n'];
    if ($n===0) { return $row['source']==='presence'?0.0:null; }
    return $row[$side.'_sum']/($row['aggregate']==='avg'?$n:1);
};
/** Hodnoty zobrazujeme se zachovanim haleru; tooltip obsahuje presny ulozeny podil. */
$rrFormat=static function (mixed $value,string $format): string {
    if ($value===null) { return '—'; }
    if ($format==='text') { return (string)$value; }
    if ($format==='time') { return cb_format('t',$value); }
    if ($format==='hours') { return cb_format('n',$value).' h'; }
    return cb_format($format,$value);
};
/** Procentni rozdil je rozdil podilu vyjadreny v procentnich bodech. */
$rrDiff=static function (mixed $a,mixed $b,string $format) use ($rrFormat): string {
    if (!is_numeric($a) || !is_numeric($b) || in_array($format,['text','time'],true)) { return '—'; }
    $delta=(float)$a-(float)$b;
    if ($format==='pr') { return cb_format('n',$delta*100).' p. b.'; }
    return $rrFormat($delta,$format);
};
$rrAsset=static fn(string $path):string=>cb_module_asset_url($path,'provoz').'?v='.filemtime(__DIR__.'/../'.$path);
?>
<link rel="stylesheet" href="<?= h($rrAsset('style/rozdily_reportu.css')) ?>">
<section class="rr-page" data-rr-page data-rr-notes-url="<?= h(cb_module_asset_url('api/rozdily_reportu_poznamky.php','provoz')) ?>" data-rr-editor-url="<?= h(cb_root_url('email/editor.js')) ?>" data-rr-note-token="<?= h($_SESSION['rr_note_token']) ?>">
  <form class="rr-filters" method="get" action="<?= h(cb_root_url('index.php')) ?>" autocomplete="off" data-cb-max-form="1">
    <input type="hidden" name="m" value="provoz"><input type="hidden" name="page" value="rozdily_reportu">
    <select class="provoz_objednavky_filter" name="rr_month" aria-label="Porovnávaný měsíc">
      <?php foreach ($rrMonths as $rrMonth=>$rrLabel): ?><option value="<?= $rrMonth ?>"<?= $rrFilters['month']===$rrMonth?' selected':'' ?>><?= h($rrLabel) ?> 2026</option><?php endforeach; ?>
    </select>
    <select class="provoz_objednavky_filter" name="rr_branch" aria-label="Pobočka">
      <option value="0">Všechny pobočky</option>
      <?php foreach ($rrData['branches'] as $rrId=>$rrLabel): ?><option value="<?= $rrId ?>"<?= $rrFilters['branch']===$rrId?' selected':'' ?>><?= h($rrLabel) ?></option><?php endforeach; ?>
    </select>
    <select class="provoz_objednavky_filter" name="rr_only" aria-label="Zobrazené položky"><option value="all">Všechny položky</option><option value="differences"<?= $rrOnly?' selected':'' ?>>Jen s rozdíly</option></select>
    <input type="hidden" name="rr_pairs" value="0">
    <label class="rr-pairs"><input type="checkbox" name="rr_pairs" value="1"<?= $rrFilters['pairs']?' checked':'' ?>> Pouze páry</label>
    <noscript><button type="submit">Zobrazit</button></noscript>
    <span class="rr-meta">Reporty IS <b><?= cb_format('i',$rrData['stats']['is']) ?></b> · Google <b><?= cb_format('i',$rrData['stats']['google']) ?></b> · páry <b><?= cb_format('i',$rrData['stats']['paired']) ?></b></span>
  </form>
  <?php if ($rrData['stats']['missing_is']+$rrData['stats']['missing_google']>0): ?>
    <p class="rr-warning rr-missing-warning"><span>Chybějící reporty: IS <?= cb_format('i',$rrData['stats']['missing_is']) ?>, Google <?= cb_format('i',$rrData['stats']['missing_google']) ?>. <?= $rrFilters['pairs']?'Nespárované reporty jsou ze součtů a detailů vynechané.':'Součty obsahují i dostupné hodnoty z nespárovaných reportů.' ?></span> <span class="rr-missing-list" tabindex="0" data-cb-tooltip-multiline="1" title="<?= h($rrMissingIsTooltip) ?>">Seznam chybějících reportů v IS</span></p>
  <?php endif; ?>
  <?php if ($rrData['duplicates']>0): ?><p class="rr-warning">Nalezeno <?= cb_format('i',$rrData['duplicates']) ?> dalších platných verzí reportů. Za každý den a pobočku je použita pouze verze s nejvyšším ID.</p><?php endif; ?>
  <div class="rr-table-wrap">
    <div class="rr-table">
      <div class="rr-columns rr-heading" aria-hidden="true"><span></span><span>Položka</span><span>Počet rozdílů</span><span>Suma IS / ø</span><span>Suma Google / ø</span><span>Rozdíl</span><span>Původ IS</span></div>
        <?php if ($rrData['stats']['included']===0): ?>
          <p class="rr-empty"><?= $rrFilters['pairs']?'Pro zvolený měsíc a pobočku nejsou žádné páry reportů.':'Pro zvolený měsíc a pobočku nejsou uložené žádné reporty.' ?></p>
        <?php else: ?>
          <?php $rrVisible=0; foreach ($rrData['rows'] as $rrKey=>$rrRow): ?>
            <?php
            if ($rrOnly && $rrRow['count']===0) { continue; }
            $rrVisible++;
            $rrA=$rrTotal($rrRow,'is'); $rrB=$rrTotal($rrRow,'google');
            $rrDetailId='rr-detail-'.$rrKey; $rrFormulaId='rr-formula-'.$rrKey;
            $rrAvg=in_array($rrRow['aggregate'],['avg','weighted'],true);
            // Plne slovo misto zkratky zaroven respektuje ceske sklonovani maleho poctu.
            $rrCountUnit=$rrRow['source']==='people'
                ? ($rrRow['count']===1?'směna':($rrRow['count']>=2 && $rrRow['count']<=4?'směny':'směn'))
                : ($rrRow['count']===1?'report':($rrRow['count']>=2 && $rrRow['count']<=4?'reporty':'reportů'));
            $rrCountHint='Počet '.($rrRow['source']==='people'?'jednotlivých směn':'reportů pobočky a dne').' s rozdílem v položce '.$rrRow['label'].'.';
            if ($rrKey==='poznamka') { $rrCountHint.=' Porovnání rozlišuje i prázdný text a nezadanou hodnotu NULL.'; }
            if ($rrRow['missing']>0) { $rrCountHint.=' Z toho '.cb_format('i',$rrRow['missing']).' případů s chybějícím reportem, směnou, částí reportu nebo neurčenou hodnotou.'; }
            ?>
            <div class="rr-entry">
            <details class="rr-item<?= $rrRow['count']>0?' rr-has-diff':'' ?>" data-rr-item="<?= h($rrKey) ?>">
              <summary class="rr-columns rr-summary">
                <span><button type="button" class="rr-note-toggle<?= isset($rrNotes['items'][$rrKey])?' rr-note-present':'' ?>" data-rr-note-toggle="<?= h($rrKey) ?>" aria-label="Poznámky: <?= h($rrRow['label']) ?>" aria-expanded="false" aria-controls="rr-note-<?= h($rrKey) ?>" title="Poznámky k položce">✎</button></span>
                <span class="rr-item-label"><span class="rr-arrow" aria-hidden="true">▸</span><?= h($rrRow['label']) ?></span>
                <span aria-label="Počet rozdílů" title="<?= h($rrCountHint) ?>"><?= $rrRow['google']?cb_format('i',$rrRow['count']).' '.$rrCountUnit:'—' ?></span>
                <span aria-label="Souhrn IS" title="<?= h($rrA===null?'':(string)$rrA) ?>"><?= $rrAvg?'ø ':'' ?><?= h($rrFormat($rrA,$rrRow['format'])) ?></span>
                <span aria-label="Souhrn Google" title="<?= h($rrB===null?'':(string)$rrB) ?>"><?= !$rrRow['google']?'<span class="rr-muted">Google neukládá</span>':($rrAvg?'ø ':'').h($rrFormat($rrB,$rrRow['format'])) ?></span>
                <span aria-label="Rozdíl IS minus Google"><?= h($rrDiff($rrA,$rrB,$rrRow['format'])) ?></span>
                <span><?php if ($rrRow['formula']!==''): ?><button type="button" class="rr-calculation" popovertarget="<?= h($rrFormulaId) ?>">Výpočet</button><?php else: ?><span class="rr-muted">uživatel</span><?php endif; ?></span>
              </summary>
              <div class="rr-expansion" id="<?= h($rrDetailId) ?>">
                <?php if ($rrRow['details']===[]): ?><p class="rr-empty">Bez rozdílů.</p><?php endif; ?>
            <?php if ($rrRow['formula']!==''): ?>
                <div popover id="<?= h($rrFormulaId) ?>" class="rr-formula" aria-label="Výpočet: <?= h($rrRow['label']) ?>"><button type="button" class="rr-close" popovertarget="<?= h($rrFormulaId) ?>" popovertargetaction="hide" aria-label="Zavřít výpočet">×</button><b><?= h($rrRow['label']) ?>:</b> <?= h($rrRow['formula']) ?><p>Popis současného ukládání v IS. Přehled čte historicky uložené hodnoty; změny výpočtu zpětně neuplatňuje.<?= $rrRow['aggregate']==='weighted'?' Souhrn MT je vážený skutečným počtem zahrnutých objednávek.':($rrAvg?' Souhrn ø je prostý průměr dostupných uložených hodnot, nikoli přepočet měsíčního ukazatele.':'') ?></p></div>
            <?php endif; ?>
            <?php if ($rrRow['details']!==[]): ?>
                  <?php if ($rrKey==='poznamka'): ?><p class="rr-detail-hint">Počet označuje reporty s rozdílnou poznámkou, včetně prázdného textu proti NULL. Uvozovky označují doslovný text.</p><?php endif; ?>
                  <div class="rr-detail-scroll"><table class="rr-detail-table<?= $rrKey==='poznamka'?' rr-notes-table':'' ?>"><colgroup><col class="rr-date-col"><col><?php if ($rrKey==='poznamka'): ?><col><col><?php else: ?><col><col><col><?php endif; ?></colgroup><thead><tr><th>Datum</th><th>Pobočka<?= $rrRow['source']==='people'?' / osoba / směna':'' ?></th><th><?= $rrKey==='poznamka'?'Poznámka IS':'IS' ?></th><th><?= $rrKey==='poznamka'?'Poznámka Google':'Google' ?></th><?php if ($rrKey!=='poznamka'): ?><th>Rozdíl</th><?php endif; ?></tr></thead><tbody>
                    <?php foreach ($rrRow['details'] as $rrDetail): ?>
                      <tr><td><?= h(cb_format('d',$rrDetail['date'])) ?></td><td><?= h($rrData['branches'][$rrDetail['branch']]??('ID '.$rrDetail['branch'])) ?><?php if ($rrKey!=='poznamka'): ?><?php foreach (['is'=>'IS','google'=>'Google'] as $rrNoteSide=>$rrNoteLabel): ?><?php if ($rrDetail['notes'][$rrNoteSide]!==''): ?><span class="rr-note">Pozn. <?= h($rrNoteLabel) ?>: „<?= h($rrDetail['notes'][$rrNoteSide]) ?>“</span><?php endif; ?><?php endforeach; ?><?php endif; ?><?php if ($rrDetail['person']!==''): ?><span class="rr-person"><?= h($rrDetail['person']) ?></span><?php endif; ?></td>
                        <?php foreach (['is','google'] as $rrSide): $rrValue=$rrDetail[$rrSide]; ?>
                          <?php
                          // Ciselne vypadajici poznamka zustava doslovnym textem; prazdny text a NULL zobrazi svuj skutecny stav.
                          $rrDisplay=$rrValue['status']!==''?$rrValue['status']:($rrValue['display']??$rrFormat($rrValue['value'],$rrRow['format']));
                          if ($rrKey==='poznamka') { $rrDisplay=$rrValue['status']==='Neurčeno'?'Nezadáno (NULL)':($rrValue['status']!==''?$rrValue['status']:($rrValue['value']===''?'Prázdný text':'„'.$rrValue['value'].'“')); }
                          ?>
                          <td class="<?= $rrValue['status']!==''?'rr-missing':'' ?>" title="<?= h($rrValue['value']===null?'':(string)$rrValue['value']) ?>"><?= h($rrDisplay) ?></td>
                        <?php endforeach; ?>
                        <?php if ($rrKey!=='poznamka'): ?><td><?= h($rrDiff($rrDetail['is']['value'],$rrDetail['google']['value'],$rrRow['format'])) ?></td><?php endif; ?>
                      </tr>
                    <?php endforeach; ?>
                  </tbody></table></div>
            <?php endif; ?>
              </div>
            </details>
            <section class="rr-note-panel" id="rr-note-<?= h($rrKey) ?>" data-rr-note-panel="<?= h($rrKey) ?>" hidden>
              <div class="rr-note-history" aria-live="polite"></div>
              <div class="rr-note-compose"><div class="rr-note-editor" data-label="Nová poznámka: <?= h($rrRow['label']) ?>"></div><button type="button" class="rr-note-save">Uložit poznámku</button></div>
              <p class="rr-note-status" role="status"></p>
            </section>
            </div>
          <?php endforeach; ?>
          <?php if ($rrVisible===0): ?><p class="rr-empty">V tomto výběru nejsou žádné rozdíly.</p><?php endif; ?>
        <?php endif; ?>
      <p class="rr-caption">Počty označují reporty nebo jednotlivé směny s rozdílem · ø = průměr uložených hodnot · rozdíl IS − Google</p>
    </div>
  </div>
</section>
