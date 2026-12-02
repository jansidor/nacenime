<?php
declare(strict_types=1);
// Jednorazové zlúčenie: prenesie odhady a kontakty (leady) z inej SQLite databázy do aktuálnej (shared).
// Použitie: php bin/zluc-db.php <zdrojová.sqlite>            len výpis, čo by sa prenieslo (nič nezapíše)
//           php bin/zluc-db.php <zdrojová.sqlite> --naostro  prenesie v jednej transakcii
// Zdroj sa otvára len na čítanie. Nové ID dostanú záznamy v cieli, väzba kontakt → odhad sa prečísluje.
// Neodoslané PDF a neoznámené leady dostanú nové pokusy, takže ich cron odošle (zdroj bežal bez SMTP a oznámení).
// To isté zlúčenie sa druhýkrát odmietne (značka v tabuľke stav). CRM tabuľky zo zdroja sa neprenášajú, len vypíšu.
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/Cesty.php';
require __DIR__ . '/../src/Storage.php';

use Nacenime\{Cesty, Config, Storage};

$zdroj = $argv[1] ?? '';
$naostro = in_array('--naostro', $argv, true);
$zdroj !== '' && is_file($zdroj) || exit("Zadajte existujúcu zdrojovú databázu.\n");
$root = dirname(__DIR__);
$config = Config::nacitaj(Cesty::envSubor($root));
$ciel = Cesty::dbCesta($config, $root);
realpath($zdroj) !== realpath($ciel) || exit("Zdroj a cieľ sú ten istý súbor: $ciel\n");

$z = new PDO('sqlite:' . $zdroj, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
$st = new Storage($ciel); // doplní schému cieľa, ak treba
$c = $st->pdo();
$znacka = 'zlucene:' . hash_file('sha256', $zdroj);
$stlpce = function (PDO $db, string $t): array {
    return array_column($db->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
};
$tabulky = array_column($z->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_ASSOC), 'name');
in_array('odhady', $tabulky, true) && in_array('kontakty', $tabulky, true) || exit("Zdroj nemá tabuľky odhady a kontakty.\n");

$odhady = $z->query('SELECT * FROM odhady ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$kontakty = $z->query('SELECT * FROM kontakty ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$leady = array_filter($kontakty, fn($k) => $k['druh'] === 'makler' || ($k['druh'] === 'pdf' && (int) $k['suhlas'] === 1));
echo "Zdroj:  $zdroj\nCieľ:   $ciel\n";
echo 'Odhady: ' . count($odhady) . ($odhady ? ' (' . $odhady[0]['vytvorene'] . ' až ' . end($odhady)['vytvorene'] . ')' : '') . "\n";
echo 'Kontakty: ' . count($kontakty) . ', z toho leady (telefonát alebo PDF so súhlasom): ' . count($leady) . "\n";
foreach (['crm_pouzivatelia', 'crm_poznamky', 'crm_historia'] as $t) {
    if (in_array($t, $tabulky, true) && ($n = (int) $z->query("SELECT COUNT(*) FROM $t")->fetchColumn()) > 0) {
        echo "Pozor: zdroj má $n riadkov v $t (neprenášajú sa).\n";
    }
}
if ($st->stav($znacka) !== null) {
    exit("Tento zdroj už bol zlúčený (" . $st->stav($znacka) . "). Nič sa nezmenilo.\n");
}
if (!$naostro) {
    exit("\nNič sa nezapísalo. Na prenesenie pridajte --naostro.\n");
}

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
    $st->nastavStav($znacka, gmdate('c') . ', odhadov ' . count($odhady) . ', kontaktov ' . count($kontakty));
    $c->commit();
} catch (Throwable $e) {
    $c->rollBack();
    fwrite(STDERR, 'Zlúčenie zlyhalo, nič sa nezapísalo: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "\nHotovo: prenesené " . count($odhady) . ' odhadov a ' . count($kontakty) . " kontaktov.\n";
