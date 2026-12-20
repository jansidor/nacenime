<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * Odošle čakajúce PDF hneď po odpovedi na žiadosť, nech klient nečaká na cron (raz za minútu).
 * Používa ten istý zámok ako bin/odosli-pdf.php, takže PDF nikdy neodíde dvakrát: ak práve beží cron
 * (alebo iná žiadosť), toto sa preskočí a PDF odošle on. Cron ostáva zálohou pri akejkoľvek chybe.
 */
final class RychleOdoslanie
{
    /**
     * @param callable(string, string, string, string, string): void $posli (komu, predmet, telo, pdf, nazov)
     * @return array{odoslane: int, zlyhalo: int, preskocene: int}|null null, ak zámok drží iný beh
     */
    public static function spusti(string $dbCesta, Storage $storage, Pdf $pdf, callable $posli, string $makler = ''): ?array
    {
        $zamok = @fopen(dirname($dbCesta) . '/odosli-pdf.lock', 'c');
        if ($zamok === false || !flock($zamok, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            return (new OdosielacPdf($storage, $pdf, $posli))->spusti($makler);
        } finally {
            flock($zamok, LOCK_UN);
            fclose($zamok);
        }
    }
}
