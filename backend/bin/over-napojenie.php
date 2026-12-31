<?php
declare(strict_types=1);
// Overí napojenie nacenime → CRM rozia.sk (webhook o leadoch) bez zápisu do CRM: adresa, tajomstvo, dostupnosť, zhoda podpisu.
// Použitie: php backend/bin/over-napojenie.php                    (len sondy, nič sa neuloží)
//           php backend/bin/over-napojenie.php --testovaci-lead   (navyše pošle skúšobný lead „TEST nacenime – zmazať“ do CRM)
// Bez SSH: do shared/ nahrajte overit-napojenie.txt (prázdny, alebo s riadkom „testovaci-lead“), výsledok bude do minúty
// v shared/overit-napojenie.log. Databázy nacenime sa nedotkne.
foreach (['Config', 'Cesty', 'WebhookPodpis', 'OverenieNapojenia'] as $c) { require __DIR__ . "/../src/$c.php"; }

use Nacenime\{Cesty, Config, OverenieNapojenia};

$root = dirname(__DIR__);
$v = (new OverenieNapojenia(Config::nacitaj(Cesty::envSubor($root))))->spusti(in_array('--testovaci-lead', $argv, true));
echo OverenieNapojenia::text($v);
exit(OverenieNapojenia::ok($v) ? 0 : 1);
