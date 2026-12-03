<?php
declare(strict_types=1);

/* Docasny prubeh online importu Restie pro loader. Uchovava pouze nazvy pobocek,
 * jejich stav a skutecne doby behu; evidence objednavek zustava v existujici DB.
 * Cteni a zapis sdileji zamek souboru, selhani teto pomocne evidence nesmi zastavit import. */
final class CbRestiaPrubeh
{
    private array $stav;
    private ?int $zacatek = null;
    private ?int $aktivni = null;
    private string $cesta;

    /** Jeden sdileny soubor patri aktualnimu behu; id_akce zabranuje zobrazeni stareho seznamu. */
    public function __construct(int $idAkce, ?string $cesta = null)
    {
        $this->cesta = $cesta ?? self::cesta();
        $this->stav = ['id_akce' => $idAkce, 'finished' => false, 'branches' => []];
        $this->ulozit();
    }

    /** Prubeh je obnovitelny provozni stav, proto patri do spolecneho tmp IS. */
    private static function cesta(): string
    {
        return __DIR__ . '/../../common/tmp/restia_online_prubeh.json';
    }

    /** Monotonni hodiny meri celou pobocku vcetne cekani na HTTP, retry a vice provoznich dni. */
    public function zacitPobocku(int $idPob, string $nazev): void
    {
        $this->zacatek = hrtime(true);
        $this->aktivni = count($this->stav['branches']);
        $this->stav['branches'][] = ['id_pob' => $idPob, 'name' => $nazev, 'status' => 'running', 'elapsed_ms' => null];
        $this->ulozit();
    }

    /** Hotovy radek zustane v seznamu a cas se jiz dale nezvysuje. */
    public function dokoncitPobocku(bool $uspech): void
    {
        if ($this->aktivni === null || $this->zacatek === null) return;
        $this->stav['branches'][$this->aktivni]['status'] = $uspech ? 'done' : 'error';
        $this->stav['branches'][$this->aktivni]['elapsed_ms'] = round((hrtime(true) - $this->zacatek) / 1000000, 3);
        $this->aktivni = null;
        $this->zacatek = null;
        $this->ulozit();
    }

    /** Pri vyjimce oznaci rozpracovanou pobocku jako chybnou, nikoli jako uspesne aktualizovanou. */
    public function dokoncit(bool $uspech): void
    {
        $this->dokoncitPobocku($uspech);
        $this->stav['finished'] = true;
        $this->ulozit();
    }

    /** Zapis pod zamkem neumozni soubeznemu cteni ziskat jen cast JSONu. */
    private function ulozit(): void
    {
        if ((int)$this->stav['id_akce'] <= 0) return;
        $json = json_encode($this->stav, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $soubor = @fopen($this->cesta, 'c+b');
        if ($soubor === false) { error_log('Restia: nelze ulozit docasny prubeh.'); return; }
        try {
            if (!flock($soubor, LOCK_EX)) return;
            ftruncate($soubor, 0);
            rewind($soubor);
            fwrite($soubor, $json);
            fflush($soubor);
            flock($soubor, LOCK_UN);
        } finally {
            fclose($soubor);
        }
    }

    /** Vrati jen prubeh pozadovaneho behu. Chybejici nebo poskozeny soubor nema vliv na import. */
    public static function nacist(int $idAkce, ?string $cesta = null): array
    {
        if ($idAkce <= 0) return [];
        $soubor = @fopen($cesta ?? self::cesta(), 'rb');
        if ($soubor === false) return [];
        try {
            if (!flock($soubor, LOCK_SH)) return [];
            $json = stream_get_contents($soubor, 65536);
            flock($soubor, LOCK_UN);
        } finally {
            fclose($soubor);
        }
        $stav = json_decode($json ?: '', true);
        return is_array($stav) && (int)($stav['id_akce'] ?? 0) === $idAkce ? $stav : [];
    }
}
