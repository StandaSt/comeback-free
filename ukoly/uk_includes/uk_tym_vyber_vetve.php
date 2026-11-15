<?php
/* Co-Tym: formular vybira jen viditelne reseni; server volbu vzdy znovu autorizuje. */
declare(strict_types=1);
$choices=$manager?$visible:$own;
?>
<?php if(count($choices)>1||($manager&&$choices)): ?><label>Komunikace<select name="prideleni"><?php if($manager): ?><option value="0">Společné zadání</option><?php endif; ?><?php foreach($choices as $choice): ?><option value="<?= (int)$choice['id'] ?>"><?= h(uk_tym_prideleni_popis($choice,$c['ucastnici'],$names)) ?></option><?php endforeach; ?></select></label><?php else: ?><input type="hidden" name="prideleni" value="<?= $choices?(int)$choices[0]['id']:0 ?>"><?php endif; ?>
