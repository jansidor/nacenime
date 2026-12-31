<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * Vzdané položky fronty cronu (PDF, ktoré po 5 pokusoch neodišlo; lead, o ktorom sa maklér ani CRM nedozvedeli):
 * výpis s dôvodom a vrátenie do fronty. Výpis je bez celých osobných údajov (e-mail a telefón sú skrátené).
 * Použitie: php bin/fronta.php [znova <id>] alebo cez FTP spúšťač shared/fronta.txt (pozri Spustac).
 */
final class Fronta
{
    public function __construct(private Storage $storage, private int $maxPokusov = 5) {}

    /** @param list<string> $argumenty napr. [] alebo ['znova', '12'] */
    public function prikaz(array $argumenty): string
    {
        $a = array_values(array_filter(array_map('trim', $argumenty), fn($x) => $x !== ''));
        if (($a[0] ?? 'zoznam') === 'zoznam') {
            return $this->zoznam();
        }
        if ($a[0] === 'znova' && isset($a[1]) && ctype_digit($a[1])) {
            return $this->storage->obnovVzdany((int) $a[1], $this->maxPokusov)
                ? "Kontakt #{$a[1]} je späť vo fronte, cron ho skúsi do minúty. Výsledok: znova spustite zoznam.\n"
                : "Kontakt #{$a[1]} medzi vzdanými nie je (už odišiel, neexistuje alebo ešte má pokusy).\n";
        }
        return "Neznámy príkaz. Použite: zoznam | znova <id>\n";
    }

    public function zoznam(): string
    {
        $r = $this->storage->vzdane($this->maxPokusov);
        if ($r === []) {
            return "Vzdané položky: žiadne.\n";
        }
        $t = 'Vzdané položky: ' . count($r) . "\n";
        foreach ($r as $k) {
            $co = [];
            if ($k['druh'] === 'pdf' && (int) $k['odoslane'] === 0 && (int) $k['pokusy'] >= $this->maxPokusov) {
                $co[] = 'PDF klientovi neodišlo (' . $k['pokusy'] . ' pokusov): ' . self::maskuj((string) ($k['chyba_pdf'] ?? 'dôvod nezaznamenaný (zlyhanie spred 5. 12. 2026)'));
            }
            if ((int) $k['oznamene'] === 0 && (int) $k['oznam_pokusy'] >= $this->maxPokusov) {
                $co[] = 'oznámenie maklérovi/CRM neodišlo (' . $k['oznam_pokusy'] . ' pokusov): ' . self::maskuj((string) ($k['chyba_oznamenia'] ?? 'dôvod nezaznamenaný'));
            }
            $t .= sprintf("#%d %s %s%s %s\n  %s\n", $k['id'], $k['vytvorene'], $k['druh'], (int) $k['suhlas'] === 1 ? ' (súhlas)' : '',
                self::maskuj(trim(($k['email'] ?? '') . ' ' . ($k['telefon'] ?? ''))), implode("\n  ", $co));
        }
        return $t . "Vrátiť do fronty: znova <id>\n";
    }

    /** Skráti e-maily (ja***@gmail.com) a telefóny (+421 9** *** 456) v texte. */
    public static function maskuj(string $s): string
    {
        $s = (string) preg_replace_callback('/([A-Za-z0-9._%+-]{1,64})@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', fn($m) => mb_substr($m[1], 0, 2) . '***@' . $m[2], $s);
        return (string) preg_replace_callback('/\+?\d[\d \/-]{7,}\d/', fn($m) => preg_replace('/\d(?=(?:\D*\d){3})/', '*', $m[0]), $s);
    }
}
