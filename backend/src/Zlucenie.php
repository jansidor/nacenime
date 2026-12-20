<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * Jednorazový prenos odhadov a kontaktov (leadov) z inej SQLite databázy do aktuálnej (shared).
 * Zdroj sa otvára len na čítanie, cieľ sa mení v jednej transakcii, väzba kontakt → odhad sa prečísluje.
 * Neodoslané PDF a neoznámené leady dostanú nové pokusy, takže ich cron odošle.
 * To isté zlúčenie sa druhýkrát odmietne (značka s hashom zdroja v tabuľke stav). CRM tabuľky zo zdroja sa neprenášajú.
 *
 * Spúšťač bez SSH a bez ďalšieho cronu: súbor `shared/zlucit.txt` (nahraný cez FTP). Prvý riadok = cesta k zdroju
 * relatívne k priečinku nad `shared` (napr. `release_20261202133142/backend/var/nacenime.sqlite`), druhý riadok
 * `naostro` = skutočný prenos (inak len skúška s počtami). Spracuje ho cron bin/odosli-pdf.php, výsledok zapíše
 * do `shared/zlucit.log` a spúšťač premenuje, takže beží raz.
 */
final class Zlucenie
{
    public const SPUSTAC = 'zlucit.txt';
    public const LOG = 'zlucit.log';

    /** @return array{ok: bool, sprava: string} */
    public static function prenes(Storage $ciel, string $zdroj, bool $naostro): array
    {
        $out = [];
        $koniec = function (bool $ok) use (&$out): array { return ['ok' => $ok, 'sprava' => implode("\n", $out)]; };
        if (!is_file($zdroj)) {
            $out[] = "Zdroj neexistuje: $zdroj";
            return $koniec(false);
        }
        $c = $ciel->pdo();
        $cielSubor = (string) ($c->query('PRAGMA database_list')->fetch(\PDO::FETCH_ASSOC)['file'] ?? '');
        if ($cielSubor !== '' && realpath($cielSubor) === realpath($zdroj)) {
            $out[] = "Zdroj a cieľ sú ten istý súbor: $zdroj";
            return $koniec(false);
        }
        $z = new \PDO('sqlite:' . $zdroj, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
        $tabulky = array_column($z->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_ASSOC), 'name');
        if (!in_array('odhady', $tabulky, true) || !in_array('kontakty', $tabulky, true)) {
            $out[] = 'Zdroj nemá tabuľky odhady a kontakty.';
            return $koniec(false);
        }
        $odhady = $z->query('SELECT * FROM odhady ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $kontakty = $z->query('SELECT * FROM kontakty ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $leady = array_filter($kontakty, fn($k) => $k['druh'] === 'makler' || ($k['druh'] === 'pdf' && (int) $k['suhlas'] === 1));
        $out[] = "Zdroj: $zdroj";
        $out[] = 'Odhady: ' . count($odhady) . ($odhady ? ' (' . $odhady[0]['vytvorene'] . ' až ' . end($odhady)['vytvorene'] . ')' : '');
        $out[] = 'Kontakty: ' . count($kontakty) . ', z toho leady (telefonát alebo PDF so súhlasom): ' . count($leady);
        foreach (['crm_pouzivatelia', 'crm_poznamky', 'crm_historia'] as $t) {
            if (in_array($t, $tabulky, true) && ($n = (int) $z->query("SELECT COUNT(*) FROM $t")->fetchColumn()) > 0) {
                $out[] = "Pozor: zdroj má $n riadkov v $t (neprenášajú sa).";
            }
        }
        $znacka = 'zlucene:' . hash_file('sha256', $zdroj);
        if (($bolo = $ciel->stav($znacka)) !== null) {
            $out[] = "Tento zdroj už bol zlúčený ($bolo). Nič sa nezmenilo.";
            return $koniec(true);
        }
        if (!$naostro) {
            $out[] = 'Skúška: nič sa nezapísalo.';
            return $koniec(true);
        }
        $stlpce = fn(\PDO $db, string $t): array => array_column($db->query("PRAGMA table_info($t)")->fetchAll(\PDO::FETCH_ASSOC), 'name');
        $spolocne = fn(string $t) => array_values(array_diff(array_intersect($stlpce($z, $t), $stlpce($c, $t)), ['id']));
        $vloz = function (string $t, array $riadok, array $s) use ($c): int {
            $c->prepare("INSERT INTO $t (" . implode(', ', $s) . ') VALUES (' . implode(', ', array_map(fn($x) => ":$x", $s)) . ')')
                ->execute(array_intersect_key($riadok, array_flip($s)));
            return (int) $c->lastInsertId();
        };
        $c->beginTransaction();
        try {
            $mapa = [];
            $so = $spolocne('odhady');
            foreach ($odhady as $o) {
                $mapa[(int) $o['id']] = $vloz('odhady', $o, $so);
            }
            $sk = $spolocne('kontakty');
            foreach ($kontakty as $k) {
                $k['odhad_id'] = $k['odhad_id'] === null ? null : ($mapa[(int) $k['odhad_id']] ?? null);
                if ((int) ($k['odoslane'] ?? 0) === 0) { $k['pokusy'] = 0; }
                if ((int) ($k['oznamene'] ?? 0) === 0) { $k['oznam_pokusy'] = 0; }
                $vloz('kontakty', $k, $sk);
            }
            $ciel->nastavStav($znacka, gmdate('c') . ', odhadov ' . count($odhady) . ', kontaktov ' . count($kontakty));
            $c->commit();
        } catch (\Throwable $e) {
            $c->rollBack();
            $out[] = 'Zlúčenie zlyhalo, nič sa nezapísalo: ' . $e->getMessage();
            return $koniec(false);
        }
        $out[] = 'Hotovo: prenesené ' . count($odhady) . ' odhadov a ' . count($kontakty) . ' kontaktov.';
        return $koniec(true);
    }

    /** Spracuje spúšťač `shared/zlucit.txt`, ak existuje. Vráti text pre výstup cronu alebo null, ak spúšťač nie je. */
    public static function zoSpustaca(Storage $ciel, string $shared): ?string
    {
        $subor = $shared . '/' . self::SPUSTAC;
        if (!is_file($subor)) {
            return null;
        }
        $bezi = $subor . '.bezi';
        if (!@rename($subor, $bezi)) {
            return null; // spracúva ho súbežný beh cronu
        }
        $riadky = array_values(array_filter(array_map('trim', file($bezi, FILE_IGNORE_NEW_LINES) ?: []), fn($r) => $r !== ''));
        $cesta = ltrim(str_replace('\\', '/', $riadky[0] ?? ''), '/');
        $naostro = strtolower($riadky[1] ?? '') === 'naostro';
        if ($cesta === '' || str_contains($cesta, '..') || !str_ends_with($cesta, '.sqlite')) {
            $r = ['ok' => false, 'sprava' => 'Neplatný spúšťač: prvý riadok musí byť cesta k .sqlite relatívne k priečinku nad shared, bez „..“.'];
        } else {
            try {
                $r = self::prenes($ciel, dirname($shared) . '/' . $cesta, $naostro);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'sprava' => 'Zlúčenie zlyhalo: ' . $e->getMessage()];
            }
        }
        $cas = gmdate('Ymd-His');
        $text = '[' . gmdate('c') . '] ' . ($naostro ? 'NAOSTRO' : 'SKÚŠKA') . ($r['ok'] ? '' : ' CHYBA') . "\n" . $r['sprava'] . "\n\n";
        file_put_contents($shared . '/' . self::LOG, $text, FILE_APPEND);
        @rename($bezi, $subor . '.hotovo-' . $cas);
        return $text;
    }
}
