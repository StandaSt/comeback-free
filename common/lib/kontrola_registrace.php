<?php
// lib/kontrola_registrace.php * Verze: V2 * Aktualizace: 06.03.2026
declare(strict_types=1);

/*
 * Kontrola spárovaného mobilu a konkrétního e-mailem povoleného párování po přihlášení
 * - LOCAL: párování se nevynucuje jen při vypnutém set_system.on_2fa
 * - dokončené přihlášení již ověřil společný session guard; registrace je nesmí znovu blokovat
 * - ostatní prostředí: rozpracované párování bez aktivního zařízení zobrazí modal_registrace.php
 * - uložený, ale dosud nepotvrzený nový telefon nenahrazuje původní registraci
 *
 * Vstup z index.php:
 * - přihlášený uživatel v session
 */

// Provoz tuto kontrolu volá i po plném přihlášení. E-mail je samostatný ověřený vstup,
// nikoli povinnost vytvořit telefon; kontrola platnosti session zůstává na vstupu indexu a modulu.
if (!empty($_SESSION['login_ok']) || empty($_SESSION['cb_auth_ok'])) {
    return;
}

$cbUser = $_SESSION['cb_user'] ?? null;
$idUser = (is_array($cbUser) && isset($cbUser['id_user'])) ? (int)$cbUser['id_user'] : 0;

$maMobil = false;

$prostredi = (string)($GLOBALS['PROSTREDI'] ?? '');
$on2fa = (int)cb_system_setting('on_2fa', 1);

if ($prostredi === 'LOCAL' || $on2fa !== 1) {
    $maMobil = true;
} else {
    if ($idUser > 0) {
        $conn = db();

        $stmt = $conn->prepare('
            SELECT id
            FROM push_zarizeni
            WHERE id_user=? AND aktivni=1 AND overeni_stav=\'potvrzena\'
            LIMIT 1
        ');

        if ($stmt) {
            $stmt->bind_param('i', $idUser);
            $stmt->execute();
            $stmt->store_result();
            $maMobil = ($stmt->num_rows > 0);
            $stmt->close();
        }
    }
}

require_once __DIR__.'/parovani_zarizeni.php';
require_once __DIR__.'/prvni_vstup.php';
$pairUser=$idUser>0 ? cb_prvni_vstup_user(db(),$idUser) : null;
$pairAllowed=is_array($pairUser) && cb_parovani_overeno($pairUser);
// Ověřený e-mail může výslovně otevřít i výměnu dosavadního telefonu.
$pairRequested=$pairAllowed && empty($_SESSION['login_ok']) && !empty($_SESSION['cb_auth_ok']);
if ($maMobil && !$pairRequested) {
    if (empty($_SESSION['login_ok']) && !empty($_SESSION['cb_auth_ok'])) {
        // Pouhá existence aktivního zařízení už není náhradou za schválení přihlášení.
        cb_session_forget_auth();
        $_SESSION['cb_flash']='Použijte schválení na registrovaném zařízení nebo přihlášení e-mailem.';
        header('Location: '.cb_login_url(),true,303);exit;
    }
    return;
}
if ($pairAllowed && cb_parovani_dokoncene(db(),$pairUser) && empty($_SESSION['login_ok'])) {
    cb_prvni_vstup_dokonci_login(db(),$pairUser);
    header('Location: '.(!empty($_SESSION['login_ok'])?cb_login_target_url():cb_login_url()),true,303);exit;
}
echo '<div class="cb-login-fill"></div>';
require_once __DIR__ . '/../modaly/modal_registrace.php';
?>
</div>
</body>
</html>
<?php
exit;
