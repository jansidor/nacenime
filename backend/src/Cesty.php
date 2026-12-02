<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * Cesty pre nasadenie z Gitu (Hostcreators): kód leží v …/release_<čas>/backend a každé nové nasadenie ho nahradí,
 * preto `.env` a databáza patria do súrodeneckého priečinka …/shared (mimo kódu). Pri bežnom vývoji sa nič nemení.
 *
 * Hosting môže priečinok s kódom nazvať inak alebo z neho urobiť odkaz (symlink) inam. PHP vidí kód cez skutočnú
 * cestu (__DIR__ má odkazy rozbalené), preto sa `shared` hľadá viacerými spôsobmi (pozri kandidati()). Keď kód beží
 * z nasadenia a `shared` sa nenájde, aplikácia odmietne bežať (503, výnimka v CLI) a nič nezapíše.
 */
final class Cesty
{
    /** Názov značky v koreni nasadeného stromu (deploy/zostav-deploy-strom.sh). */
    public const ZNACKA = 'DEPLOY.txt';
    /** Cesta k shared, ktorú si v koreni releasu zapamätá cron (vidí ju cez logickú cestu), aby ju našiel aj web. */
    public const ZAPAMATANE = 'SHARED.txt';

    /**
     * Cron (bin/odosli-pdf.php) zapíše nájdenú cestu k shared do koreňa aktuálneho releasu. Web, ktorý vidí len
     * rozbalenú cestu (release ako odkaz inam), ju odtiaľ prečíta. Nový release ju dostane do minúty (ďalší beh cronu);
     * dovtedy web odpovedá 503 a nič nezapíše.
     */
    public static function zapamataj(string $root, string $shared): void
    {
        $f = dirname(self::skutocna($root)) . '/' . self::ZAPAMATANE;
        if (self::jeNasadenie($root) && @file_get_contents($f) !== $shared . "\n") {
            @file_put_contents($f, $shared . "\n", LOCK_EX);
        }
    }

    /** Skutočná cesta (bez `..` a symlinkov): stub v inom priečinku načíta index.php cez `../backend/public`. */
    private static function skutocna(string $root): string
    {
        return str_replace('\\', '/', realpath($root) ?: $root);
    }

    /** Beží kód z nasadenia? Podľa priečinka …/release_X/backend alebo podľa značky DEPLOY.txt v koreni stromu. */
    public static function jeNasadenie(string $root): bool
    {
        $r = self::skutocna($root);
        return preg_match('#/release_[^/]+/backend$#', $r) === 1 || is_file(dirname($r) . '/' . self::ZNACKA);
    }

    /**
     * Priečinok `shared` pri nasadení, inak null. Poradie:
     * 1. riadok `shared: /absolútna/cesta` v DEPLOY.txt (premenná NACENIME_SHARED_DIR v GitHub Actions),
     * 2. cesta zapamätaná cronom v SHARED.txt (pozri zapamataj()), ak tam je .env,
     *    a súrodenec skutočnej cesty (…/release_X/backend → …/shared),
     * 3. predkovia „logickej“ cesty, ktorou bol skript spustený (cron: …/web/current/backend/bin/x.php,
     *    web: SCRIPT_FILENAME, DOCUMENT_ROOT) a predkovia skutočnej cesty, ak obsahujú shared/.env.
     *    To pokrýva release_X ako odkaz inam bez akejkoľvek konfigurácie.
     * @param list<string>|null $logicke cesty na testy (inak z $_SERVER)
     */
    public static function zdielany(string $root, ?array $logicke = null): ?string
    {
        if (!self::jeNasadenie($root)) {
            return null;
        }
        foreach (self::kandidati($root, $logicke) as [$s, $treba_env]) {
            if (is_dir($s) && (!$treba_env || is_file($s . '/.env'))) {
                return $s;
            }
        }
        return null;
    }

    /** @param list<string>|null $logicke @return list<array{0: string, 1: bool}> [cesta, či musí obsahovať .env] */
    private static function kandidati(string $root, ?array $logicke): array
    {
        $r = self::skutocna($root);
        $k = [];
        $znacka = @file_get_contents(dirname($r) . '/' . self::ZNACKA);
        if (is_string($znacka) && preg_match('/^shared:\s*(\/\S+)\s*$/m', $znacka, $m) === 1) {
            $k[] = [rtrim($m[1], '/'), false];
        }
        $zapamatane = @file_get_contents(dirname($r) . '/' . self::ZAPAMATANE);
        if (is_string($zapamatane) && preg_match('/^(\/\S+)\s*$/', $zapamatane, $m) === 1) {
            $k[] = [rtrim($m[1], '/'), true];
        }
        $k[] = [dirname($r, 2) . '/shared', false];
        $logicke ??= array_values(array_filter([
            $_SERVER['SCRIPT_FILENAME'] ?? null,
            isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== '' ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/x' : null,
            PHP_SAPI === 'cli' ? ($_SERVER['argv'][0] ?? null) : null,
            // cron typu `cd …/web/current/backend && php bin/x.php`: logický priečinok je v PWD (getcwd() je rozbalený)
            PHP_SAPI === 'cli' && is_string($_SERVER['argv'][0] ?? null) && is_string(getenv('PWD')) ? getenv('PWD') . '/' . $_SERVER['argv'][0] : null,
        ], 'is_string'));
        // Predkovia skutočnej cesty (odkaz release_X → napr. …/web/.releases/abc): shared s .env hneď vedľa.
        $logicke[] = $r . '/x';
        foreach ($logicke as $p) {
            $p = str_replace('\\', '/', $p);
            if ($p === '' || $p[0] !== '/') {
                continue; // relatívna cesta (napr. `php bin/x.php`) nič nehovorí o umiestnení
            }
            for ($d = dirname($p), $i = 0; $i < 6 && $d !== '/' && $d !== '.'; $d = dirname($d), $i++) {
                $k[] = [$d . '/shared', true];
            }
        }
        return $k;
    }

    /** Lokálny `.env`, inak `shared/.env` (pri nasadení), inak lokálna cesta (aj keď neexistuje). */
    public static function envSubor(string $root): string
    {
        if (is_file($root . '/.env')) {
            return $root . '/.env';
        }
        $s = self::zdielany($root);
        return $s !== null && is_file($s . '/.env') ? $s . '/.env' : $root . '/.env';
    }

    /**
     * Cesta k databáze. Relatívna cesta sa vzťahuje na `shared` (nasadenie) alebo na backend (vývoj).
     * Pri nasadení bez `shared` vyhodí výnimku: databáza nesmie vzniknúť v nahrádzanom priečinku (ani z cronu).
     */
    public static function dbCesta(Config $c, string $root): string
    {
        $p = $c->get('DB_PATH', 'var/nacenime.sqlite');
        if ($p === ':memory:' || ($p !== '' && $p[0] === '/')) {
            return $p;
        }
        if (($ch = self::chybaNasadenia($root, $c)) !== null) {
            throw new \RuntimeException($ch);
        }
        return (self::zdielany($root) ?? $root) . '/' . $p;
    }

    /** Dôvod, prečo nasadenie nie je pripravené (null = v poriadku). Chráni pred databázou vo verejnom priečinku. */
    public static function chybaNasadenia(string $root, Config $c): ?string
    {
        if (!self::jeNasadenie($root)) {
            return null;
        }
        $p = $c->get('DB_PATH', 'var/nacenime.sqlite');
        $absolutna = $p !== '' && $p[0] === '/';
        if (!$absolutna && self::zdielany($root) === null) {
            return 'Nasadenie z Gitu: nenašiel sa priečinok shared pre .env a databázu (kód beží z ' . self::skutocna($root)
                . ', skúšané: ' . implode(', ', array_column(self::kandidati($root, null), 0)) . '). '
                . 'Bez neho by databáza skončila v nahrádzanom priečinku a ďalšie nasadenie by ju zahodilo.';
        }
        return null;
    }
}
