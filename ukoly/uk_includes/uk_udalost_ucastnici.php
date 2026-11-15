<?php
/* Kompaktni vyber ucastniku po pracovnich skupinach HR; skryty select zachovava stavajici POST i editor. */
declare(strict_types=1);
$participantPeople=uk_adresar($db,$user,true);
// ID skupin jsou stabilni klice ciselniku; technicka role Admin neprebije platnou funkci HR.
$participantGroups=[2=>'top',3=>'manager',5=>'restaurant',7=>'shift'];
foreach($participantPeople as &$participant){
    $roles=uk_identita($db,(int)$participant['id_user'])['pracovni_role'];
    $participant['skupina']='other';
    foreach($participantGroups as $role=>$group)if(in_array($role,$roles,true)){$participant['skupina']=$group;break;}
}unset($participant);
?>
<fieldset class="uk-participant-picker" data-uk-participant-picker>
<legend>Účastníci</legend>
<div class="uk-participant-filters" role="group" aria-label="Zobrazit pracovní skupiny HR">
<?php foreach(['top'=>'Top','manager'=>'Manažer','restaurant'=>'Rest. man.','shift'=>'Shift man.','all'=>'All'] as $group=>$label): ?>
<label class="uk-check"><input type="checkbox" data-uk-participant-filter="<?= h($group) ?>"<?= $group==='all'?' checked':'' ?>> <?= h($label) ?></label>
<?php endforeach; ?></div>
<div class="uk-participant-count" data-uk-participant-count aria-live="polite">Vybráno: 0</div>
<select name="prijemci[]" multiple hidden aria-hidden="true" tabindex="-1" data-uk-participant-values><?php foreach($participantPeople as $participant): ?><option value="<?= (int)$participant['id_user'] ?>" data-uk-group="<?= h($participant['skupina']) ?>"><?= h($participant['jmeno']) ?></option><?php endforeach; ?></select>
<div class="uk-participant-grid" data-uk-participant-grid role="group" aria-label="Jména účastníků">
<?php foreach($participantPeople as $participant): ?><label class="uk-check uk-participant-person" data-uk-participant-row="<?= (int)$participant['id_user'] ?>"><input type="checkbox" data-uk-participant-person="<?= (int)$participant['id_user'] ?>"> <span><?= h($participant['jmeno']) ?></span></label><?php endforeach; ?>
</div><p class="uk-muted" data-uk-participant-empty hidden>V této skupině nejsou žádní dostupní účastníci.</p>
</fieldset>
