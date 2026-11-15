<?php
declare(strict_types=1);
/* Zpětně kompatibilní rozhraní transportu; nedoručení se pouze loguje, nikdy nepřepisuje registraci ani souhlas s push. */

/** Historický volající nesmí při HTTP 404/410 nic rušit; výsledek už patří do auditu odesílače. */
function cb_push_odber_vyrad_zanikly(mysqli $db, int $user, int $device, string $endpoint, ?int $httpStatus): bool
{
    return false;
}

/** Bez aktivniho zarizeni rozlisime navrat drive registrovaneho telefonu od uplne prvni registrace. */
function cb_push_obnova_drivejsi_registrace(mysqli $db, int $user): bool
{
    $stmt = $db->prepare('SELECT id FROM push_zarizeni WHERE id_user=? AND aktivni=0 LIMIT 1');
    if (!$stmt) throw new RuntimeException('Nelze ověřit předchozí registraci telefonu.');
    $stmt->bind_param('i', $user);
    $stmt->execute();
    $stmt->store_result();
    $found = $stmt->num_rows > 0;
    $stmt->close();
    return $found;
}

/** Navrat do registrace je povolen az po potvrzenem 2FA; neotevira pritom prihlaseny IS. */
function cb_push_obnova_po_schvaleni(mysqli $db, int $user): bool
{
    if (cb_duveryhodne_zarizeni_aktivni_id($db, $user) > 0) return false;
    $_SESSION['cb_auth_ok'] = 1;
    $_SESSION['cb_2fa_obnova_registrace'] = 1;
    unset($_SESSION['cb_2fa_token']);
    return true;
}
