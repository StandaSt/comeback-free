<?php
// Transakcni zapis pobockovych verzi receptur od budouciho dne; zavozovy kalendar ma vlastni editor.
declare(strict_types=1);
require_once __DIR__ . '/../lib/pr_sp_receptury.php';
require_once __DIR__ . '/../lib/pr_sp_pristup.php';

/** Volá se jen po explicitním uložení editorem s právem 224; prohlížení tuto funkci nespouští. */
function pr_sp_receptury_uloz(mysqli $db, int $branch, array $change, string $expected): void
{
    pr_sp_over_editaci($db,$branch);
    $db->begin_transaction();
    try {
        // Zámek výrobku serializuje i založení dosud chybějících řádků receptury.
        $stmt=$db->prepare('SELECT id_vyrobek FROM pr_sp_vyrobky WHERE id_vyrobek=? FOR UPDATE');
        $stmt->bind_param('i',$change['product']); $stmt->execute(); $stmt->close();
        $stmt=$db->prepare('SELECT * FROM pr_sp_receptury WHERE id_pob=? ORDER BY platnost_od,id_receptura FOR UPDATE');
        $stmt->bind_param('i',$branch); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (!hash_equals(pr_sp_otisk($rows),$expected)) { throw new RuntimeException('Receptury mezitím změnil jiný uživatel. Obnovte stránku.',409); }
        foreach (pr_sp_plan_verzi($rows,$change) as $operation) {
            if ($operation['type']==='close') {
                $stmt=$db->prepare('UPDATE pr_sp_receptury SET platnost_do=? WHERE id_receptura=? AND id_pob=?');
                $stmt->bind_param('sii',$operation['end'],$operation['id'],$branch); $stmt->execute(); $stmt->close(); continue;
            }
            $resource=$operation['resource'];$amount=$operation['amount'];$end=$operation['end'];
            $author=(int)($_SESSION['cb_user']['id_user']??0);
            if ($operation['type']==='update') {
                $stmt=$db->prepare('UPDATE pr_sp_receptury SET mnozstvi=?,zmenil=?,zmeneno=NOW() WHERE id_receptura=? AND id_pob=?');
                $stmt->bind_param('diii',$amount,$author,$operation['id'],$branch);
            } else {
                $stmt=$db->prepare('INSERT INTO pr_sp_receptury(id_pob,id_vyrobek,id_surovina,mnozstvi,platnost_od,platnost_do,zmenil) VALUES(?,?,?,?,?,?,?)');
                $stmt->bind_param('iiidssi',$branch,$change['product'],$resource,$amount,$change['date'],$end,$author);
            }
            $stmt->execute(); $stmt->close();
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}
