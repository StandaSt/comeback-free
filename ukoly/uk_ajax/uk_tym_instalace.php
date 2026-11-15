<?php
declare(strict_types=1);
/* Co-Tým potvrzuje vlastní instalaci a její audit; do registrace IS nezapisuje. */
require_once __DIR__ . '/../uk_lib/uk_tym_auth.php';
require_once __DIR__ . '/../uk_lib/uk_tym_instalace.php';
require_once __DIR__.'/../../common/lib/zarizeni_historie.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) throw new DomainException('Nepovolená metoda.');
    [$db, $actor] = uk_tym_http($method === 'POST');
    if ($method === 'POST') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 512) throw new DomainException('Požadavek je příliš velký.');
        $data = json_decode(file_get_contents('php://input'), true, 4, JSON_THROW_ON_ERROR);
        if (($data['mobilni_aplikace'] ?? null) !== true) throw new DomainException('Chybí potvrzení mobilní aplikace.');
        if(!uk_tym_instalace_potvrzena($actor)){
            cb_zarizeni_udalost($db,'co_tym',(int)$actor['id'],(int)$actor['typ'],null,'aplikace_spustena_z_ikony','Potvrzení samostatné aplikace; registrace IS beze změny.',(int)$actor['id']);
            uk_tym_instalace_potvrdit($actor);
        }
    }
    echo json_encode(['installed' => uk_tym_instalace_potvrzena($actor)], JSON_THROW_ON_ERROR);
} catch (DomainException $error) {
    http_response_code(403);
    echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(500);
    error_log('Co-Tým instalace: ' . $error->getMessage());
    echo '{"error":"Stav instalace se nepodařilo uložit nebo načíst. Zkuste to znovu."}';
}
