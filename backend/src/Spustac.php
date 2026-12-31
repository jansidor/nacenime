<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * FTP spúšťače bez SSH: súbor <názov>.txt v shared/ spracuje cron (bin/odosli-pdf.php) raz, výsledok pripíše do <názov>.log
 * a spúšťač premenuje na <názov>.txt.hotovo-<čas>. Riadky súboru sú argumenty príkazu.
 */
final class Spustac
{
    /** @param callable(list<string>): string $prikaz */
    public static function spracuj(string $shared, string $nazov, callable $prikaz): ?string
    {
        $subor = "$shared/$nazov.txt";
        if (!is_file($subor)) {
            return null;
        }
        $bezi = $subor . '.bezi';
        if (!@rename($subor, $bezi)) {
            return null; // spracúva ho súbežný beh cronu
        }
        $riadky = array_values(array_filter(array_map('trim', file($bezi, FILE_IGNORE_NEW_LINES) ?: []), fn($r) => $r !== ''));
        try {
            $vystup = $prikaz($riadky);
        } catch (\Throwable $e) {
            $vystup = 'CHYBA: ' . $e->getMessage() . "\n";
        }
        $text = '[' . gmdate('c') . "] $nazov " . implode(' ', $riadky) . "\n" . $vystup . "\n";
        file_put_contents("$shared/$nazov.log", $text, FILE_APPEND);
        @rename($bezi, $subor . '.hotovo-' . gmdate('Ymd-His'));
        return $text;
    }
}
