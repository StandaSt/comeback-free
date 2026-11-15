<?php
declare(strict_types=1);

/* Změnu existujícího telefonu předává jen výslovný účel spotřebovaného e-mailu, nikoli běžné přihlášení.
 * Ucel souboru: Dokonci prihlaseni e-mailovym odkazem. GET pouze ulozi token
 * do session a odstrani jej z URL. Az POST s CRF tokenem ho jednorazove spotrebuje;
 * běžný náhled odkazu jej nezneplatní. Odmítnutí rozlišuje skutečné vypršení, použití, zrušení a změnu identity.
 * Ověřený e-mail může samostatně povolit párování, nikoli předstírat telefon.
 * Na mobilu po ověření registrace pokračuje přímo průvodcem na témže telefonu, bez dalšího skenování QR.
 */
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/app.php';
require_once __DIR__ . '/system.php';
require_once __DIR__ . '/../config/secrets.php';
require_once __DIR__ . '/ochrana_crf.php';
require_once __DIR__ . '/login_email.php';
require_once __DIR__ . '/prvni_vstup.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$nonce = base64_encode(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

try {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'GET' && isset($_GET['t'])) {
        $token = is_string($_GET['t']) ? $_GET['t'] : '';
        if (!cb_login_email_format($token)) {
            throw new CbUserVisibleException('Přihlašovací odkaz je neplatný. Vyžádejte si nový.');
        }
        $_SESSION['cb_login_email_odkaz'] = $token;
        header('Location: ' . cb_root_url('common/lib/login_email_vstup.php'), true, 303);
        exit;
    }
    if ($method === 'POST') {
        if (!cb_crf_platny()) {
            throw new CbUserVisibleException('Platnost stránky vypršela. Otevřete přihlašovací odkaz znovu.');
        }
        $token = (string)($_SESSION['cb_login_email_odkaz'] ?? '');
        unset($_SESSION['cb_login_email_odkaz']);
        $vstup = cb_login_email_spotrebuj(db(), $token, $emailReason);
        if ($vstup === null) {
            throw new CbUserVisibleException(cb_login_email_chyba((string)$emailReason));
        }
        // Vsechny cesty pouzivaji stejne prava, evidenci loginu a obnovu session ID.
        cb_session_forget_auth();
        unset($_SESSION['cb_prvni_vstup_user_id'], $_SESSION['cb_obnoveni_hesla_user_id']);
        $_SESSION['cb_login_target_module'] = $vstup['module'];
        $_SESSION['cb_login_metoda']='email_'.(string)$vstup['ucel'];
        if (in_array($vstup['ucel'] ?? '', ['parovani','zmena_telefonu'], true)) {
            // Párování povoluje pouze registrační účel spotřebovaného odkazu; běžný login toto oprávnění nevydává.
            $_SESSION['cb_parovani_overeno'] = ['user'=>(int)$vstup['user']['id_user'],
                'identita'=>cb_login_email_identita($vstup['user']), 'do'=>time()+1800,
                'zmena_telefonu'=>($vstup['ucel'] ?? '') === 'zmena_telefonu'];
            $_SESSION['cb_auth_ok'] = 1;
            $_SESSION['cb_local_login_user_id'] = (int)$vstup['user']['id_user'];
            $_SESSION['cb_user'] = ['id_user'=>(int)$vstup['user']['id_user']];
            // Na telefonu už nezobrazujeme vlastní QR ke skenování; oprávnění právě prokázal spotřebovaný e-mail.
            $ua=(string)($_SERVER['HTTP_USER_AGENT']??'');
            if (preg_match('/Android|iPhone|iPad|iPod/i',$ua)===1 || ($_SERVER['HTTP_SEC_CH_UA_MOBILE']??'')==='?1') {
                require_once __DIR__.'/parovani_zarizeni.php';
                $pair=cb_parovani_priprav(db(),$vstup['user']);
                header('Location: '.cb_public_url('mobil/mobil_registrace.php?t='.rawurlencode($pair['token'])),true,303);
            } else { header('Location: ' . cb_login_url(), true, 303); }
            exit;
        }
        cb_prvni_vstup_dokonci_login(db(), $vstup['user']);
        header('Location: ' . cb_login_target_url(), true, 303);
        exit;
    }
    if ($method !== 'GET' || empty($_SESSION['cb_login_email_odkaz'])) {
        throw new CbUserVisibleException('Chybí přihlašovací odkaz. Použijte odkaz ze svého e-mailu.');
    }
} catch (Throwable $e) {
    unset($_SESSION['cb_login_email_odkaz']);
    // Pri selhani dokonceni nesmi zustat castecnymi kroky pripravena identita.
    if (isset($vstup) && is_array($vstup)) {
        cb_session_forget_auth();
    }
    $_SESSION['cb_flash'] = cb_chyba_uzivatel($e, ['module' => 'LOGIN', 'action' => 'Přihlášení e-mailem']);
    header('Location: ' . cb_login_url(), true, 303);
    exit;
}
?>
<!doctype html>
<html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Přihlášení do IS Comeback</title></head>
<body><p>Přihlašuji do IS Comeback…</p>
<form method="post" action="<?= h(cb_root_url('common/lib/login_email_vstup.php')) ?>" id="emailLogin">
  <input type="hidden" name="cb_crf" value="<?= h(cb_crf_token()) ?>">
  <button type="submit">Vstoupit do IS Comeback</button>
</form>
<script nonce="<?= h($nonce) ?>">
/* Prohlizec dokonci vstup automaticky; bez JavaScriptu zustava funkcni tlacitko. */
document.getElementById('emailLogin').requestSubmit();
</script></body></html>
