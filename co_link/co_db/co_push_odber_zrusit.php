<?php
/* Co-Link: historické rozhraní nesmí při nedoručení smazat odběr ani registraci; výsledek loguje odesílač. */
declare(strict_types=1);

/** Jedina DB operace; samotne nacteni souboru ji nespousti. */
function co_push_odber_zrusit(int $device, string $endpoint): void
{
    // Záměrně žádný zápis: HTTP 404/410 není uživatelské odvolání odběru.
}
