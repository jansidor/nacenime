<?php
declare(strict_types=1);
// bin/zluc-db.php: prenesie odhady a kontakty z inej databázy, prečísluje väzby, je idempotentné.
require __DIR__ . '/../src/Storage.php';

use Nacenime\Storage;

$fail = 0;
$check = function (string $n, mixed $ocak, mixed $skut) use (&$fail): void {
    if ($ocak === $skut) { echo "ok   $n\n"; return; }
    $fail++; echo "FAIL $n\n  ocakavane: " . json_encode($ocak, JSON_UNESCAPED_UNICODE) . "\n  skutocne:  " . json_encode($skut, JSON_UNESCAPED_UNICODE) . "\n";
};
$tmp = sys_get_temp_dir() . '/nacenime-zluc-' . bin2hex(random_bytes(4));
mkdir($tmp);
$odhad = fn(string $obec) => ['adresa' => null, 'psc' => null, 'obec' => $obec, 'lat' => null, 'lng' => null, 'bez_adresy' => 0, 'zo_zalohy' => 0,
    'dovod' => null, 'typ' => 'Byt', 'vymera' => 60.0, 'stav' => 'Pôvodný stav', 'balkon' => null, 'predstava_ceny' => null,
    'vysledok' => 'ok', 'cena_od' => 1, 'cena_do' => 2, 'pocet' => 3, 'veta' => null, 'dom_popis' => null];
$ciel = new Storage("$tmp/ciel.sqlite");
foreach (['A', 'B', 'C'] as $o) { $ciel->ulozOdhad($odhad($o)); }
$ciel->ulozKontakt('makler', null, '0900111222', false, 2);
$zdroj = new Storage("$tmp/zdroj.sqlite");
$z1 = $zdroj->ulozOdhad($odhad('Zdroj1'));
$z2 = $zdroj->ulozOdhad($odhad('Zdroj2'));
$zdroj->ulozKontakt('makler', null, '0905333444', false, $z2, meno: 'Klient');
$zdroj->ulozKontakt('pdf', 'a@b.sk', null, true, $z1);
$zdroj->pdo()->exec('UPDATE kontakty SET pokusy = 5, oznam_pokusy = 5'); // zdroj bez SMTP: vzdané pokusy
unset($zdroj);

$spusti = function (string ...$arg) use ($tmp): array {
    $cmd = 'NACENIME_DB_PATH=' . escapeshellarg("$tmp/ciel.sqlite") . ' php ' . escapeshellarg(__DIR__ . '/../bin/zluc-db.php') . ' ' . implode(' ', array_map('escapeshellarg', $arg)) . ' 2>&1';
    exec($cmd, $o, $k);
    return [$k, implode("\n", $o)];
};
[$k, $o] = $spusti("$tmp/zdroj.sqlite");
$check('bez --naostro: nič nezapíše', [0, 3, true], [$k, (int) $ciel->pdo()->query('SELECT COUNT(*) FROM odhady')->fetchColumn(), str_contains($o, 'leady (telefonát alebo PDF so súhlasom): 2')]);
[$k, $o] = $spusti("$tmp/zdroj.sqlite", '--naostro');
$check('naostro: prenesie', [0, 5, 3], [$k, (int) $ciel->pdo()->query('SELECT COUNT(*) FROM odhady')->fetchColumn(), (int) $ciel->pdo()->query('SELECT COUNT(*) FROM kontakty')->fetchColumn()]);
$r = $ciel->pdo()->query("SELECT o.obec, k.meno, k.pokusy, k.oznam_pokusy FROM kontakty k JOIN odhady o ON o.id = k.odhad_id WHERE k.telefon = '0905333444'")->fetch(PDO::FETCH_ASSOC);
$check('väzba na odhad prečíslovaná, pokusy obnovené', ['obec' => 'Zdroj2', 'meno' => 'Klient', 'pokusy' => 0, 'oznam_pokusy' => 0], $r);
$check('pôvodné záznamy cieľa nedotknuté', 'B', $ciel->pdo()->query("SELECT o.obec FROM kontakty k JOIN odhady o ON o.id = k.odhad_id WHERE k.telefon = '0900111222'")->fetchColumn());
[$k, $o] = $spusti("$tmp/zdroj.sqlite", '--naostro');
$check('druhé spustenie: odmietne, nič nepridá', [true, 5], [str_contains($o, 'už bol zlúčený'), (int) $ciel->pdo()->query('SELECT COUNT(*) FROM odhady')->fetchColumn()]);
[$k, $o] = $spusti("$tmp/ciel.sqlite", '--naostro');
$check('zdroj = cieľ: odmietne', true, str_contains($o, 'ten istý súbor'));

array_map('unlink', glob("$tmp/*") ?: []);
rmdir($tmp);
exit($fail > 0 ? 1 : 0);
