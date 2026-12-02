<?php
declare(strict_types=1);
// Jednorazové zlúčenie: prenesie odhady a kontakty (leady) z inej SQLite databázy do aktuálnej (shared).
// Použitie: php bin/zluc-db.php <zdrojová.sqlite>            len výpis, čo by sa prenieslo (nič nezapíše)
//           php bin/zluc-db.php <zdrojová.sqlite> --naostro  prenesie v jednej transakcii
// Bez SSH: spúšťač shared/zlucit.txt spracuje cron bin/odosli-pdf.php (pozri src/Zlucenie.php).
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/Cesty.php';
require __DIR__ . '/../src/Storage.php';
require __DIR__ . '/../src/Zlucenie.php';

use Nacenime\{Cesty, Config, Storage, Zlucenie};

$zdroj = $argv[1] ?? '';
$zdroj !== '' && $zdroj[0] !== '-' || exit("Zadajte zdrojovú databázu.\n");
$root = dirname(__DIR__);
$config = Config::nacitaj(Cesty::envSubor($root));
$r = Zlucenie::prenes(new Storage(Cesty::dbCesta($config, $root)), $zdroj, in_array('--naostro', $argv, true));
echo $r['sprava'], "\n";
exit($r['ok'] ? 0 : 1);
