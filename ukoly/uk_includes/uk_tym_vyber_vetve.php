<?php
/* Co-Tym: formular vybira jen viditelne reseni; server volbu vzdy znovu autorizuje. */
declare(strict_types=1);
$choices=$branchChoices??($manager?$visible:$own);
$previous=!empty($restore)?(int)$draft['prideleni']:0;
unset($branchChoices);
?>
<?php if(count($choices)>1||($manager&&$choices)): ?><label>Komunikace<select name="prideleni"><?php if($manager): ?><option value="0">Společné zadání</option><?php endif; ?><?php foreach($choices as $choice): ?><option value="<?= (int)$choice['id'] ?>"<?= $previous===(int)$choice['id']?' selected':'' ?>><?= h(uk_tym_prideleni_popis($choice,$choice['clenove'],$names)) ?></option><?php endforeach; ?></select></label><?php else: ?><input type="hidden" name="prideleni" value="<?= $choices?(int)reset($choices)['id']:0 ?>"><?php endif; ?>
