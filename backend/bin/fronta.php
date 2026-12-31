<?php
declare(strict_types=1);
// Vzdané PDF a oznámenia o leadoch: výpis s dôvodom a vrátenie do fronty.
// Použitie: php backend/bin/fronta.php            (zoznam)
//           php backend/bin/fronta.php znova 12   (kontakt #12 skúsi cron znova do minúty)
// Bez SSH: do shared/ nahrajte fronta.txt s riadkom „zoznam“ alebo „znova 12“, výsledok bude do minúty v shared/fronta.log.
foreach (['Config', 'Cesty', 'Storage', 'Fronta'] as $c) { require __DIR__ . "/../src/$c.php"; }

use Nacenime\{Cesty, Config, Fronta, Storage};

$root = dirname(__DIR__);
$config = Config::nacitaj(Cesty::envSubor($root));
echo (new Fronta(new Storage(Cesty::dbCesta($config, $root))))->prikaz(array_slice($argv, 1));
