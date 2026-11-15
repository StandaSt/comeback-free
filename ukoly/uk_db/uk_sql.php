<?php
/* Parametrizovane interni DB operace; pri nacteni souboru se nic neprovadi. */
declare(strict_types=1);

// SQL smi pochazet pouze z kodu; uzivatelske hodnoty jsou vzdy parametry.
function uk_sql(mysqli $db, string $sql, array $params=[]): mysqli_stmt
{
    $stmt=$db->prepare($sql);
    if ($params) { $types=''; foreach($params as $value) $types.=is_int($value)?'i':'s'; $stmt->bind_param($types,...$params); }
    $stmt->execute(); return $stmt;
}
