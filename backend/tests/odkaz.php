<?php
declare(strict_types=1);
// Rozloženie ako na Hostcreators od 2. 12. 2026: web/current → web/release_X → odkaz na priečinok mimo web,
// shared vedľa (web/shared) a žiadna konfigurácia cesty. Overuje web aj cron a prenos leadov cez spúšťač zlucit.txt.
require __DIR__ . '/../src/Storage.php';

use Nacenime\Storage;

$fail = 0;
$check = function (string $n, mixed $ocak, mixed $skut) use (&$fail): void {
    if ($ocak === $skut) { echo "ok   $n\n"; return; }
    $fail++; echo "FAIL $n\n  ocakavane: " . json_encode($ocak, JSON_UNESCAPED_UNICODE) . "\n  skutocne:  " . json_encode($skut, JSON_UNESCAPED_UNICODE) . "\n";
};
$koren = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/nacenime-odkaz-' . bin2hex(random_bytes(4));
$web = "$tmp/domena/web";
$ciel = "$tmp/ulozisko/xyz789"; // skutočný priečinok releasu mimo web
mkdir($web, 0777, true);
mkdir(dirname($ciel), 0777, true);
exec('bash ' . escapeshellarg("$koren/deploy/zostav-deploy-strom.sh") . ' ' . escapeshellarg($ciel) . ' --bez-vendor 2>&1', $o, $k);
$check('strom sa zostaví', 0, $k);
if (is_dir("$koren/backend/vendor")) { symlink("$koren/backend/vendor", "$ciel/backend/vendor"); }
symlink($ciel, "$web/release_20261202133142");
symlink("$web/release_20261202133142", "$web/current");
mkdir("$web/shared/var", 0777, true);
file_put_contents("$web/shared/.env", "NACENIME_DB_PATH=var/nacenime.sqlite\nNACENIME_MAKLER_NAME=Meno Zo Shared\nNACENIME_RATE_LIMIT=0\n");

if (!is_dir("$koren/backend/vendor")) {
    echo "preskočené: web a cron cez odkaz (chýba backend/vendor, spusti composer install)\n";
    exit($fail > 0 ? 1 : 0);
}
$cron = fn() => (function () use ($web) { exec('php ' . escapeshellarg("$web/current/backend/bin/odosli-pdf.php") . ' 2>&1', $o, $k); return implode("\n", $o); })();
// Cron vidí logickú cestu (…/web/current/backend/bin), nájde shared a zapamätá si ho pre web (SHARED.txt v releasi).
$cron();
$check('cron cez odkaz: zapamätá shared v koreni releasu', "$web/shared\n", (string) @file_get_contents("$ciel/SHARED.txt"));
$port = random_int(20000, 40000);
$docroot = "$web/current/design_handoff_nacenime";
$proc = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $docroot, "$docroot/api.php"],
    [1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/err.log", 'w']], $pipes, null, ['PATH' => (string) getenv('PATH')]);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    if (!getenv("NECHAJ")) { exec("rm -rf " . escapeshellarg($tmp)); }
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$ch = curl_init("http://127.0.0.1:$port/api/odhad");
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['typ' => 'Byt', 'obec' => 'Ružomberok', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => 66])]);
$j = json_decode((string) curl_exec($ch), true);
$kod = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$check('web cez odkaz (rozbalená cesta): .env zo shared (maklér)', [200, 'Meno Zo Shared'], [$kod, $j['makler'] ?? null]);
$check('web cez odkaz: databáza v web/shared/var, nie v releasi', [true, false], [is_file("$web/shared/var/nacenime.sqlite"), is_file("$ciel/backend/var/nacenime.sqlite")]);

// Bez shared/.env a bez shared: web odmietne (503) a nič nezapíše do releasu.
rename("$web/shared", "$web/shared-preč");
curl_setopt($ch, CURLOPT_URL, "http://127.0.0.1:$port/api/health");
curl_setopt($ch, CURLOPT_HTTPGET, true);
curl_exec($ch);
$check('bez shared: 503 a žiadna DB v releasi', [503, false], [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_file("$ciel/backend/var/nacenime.sqlite")]);
rename("$web/shared-preč", "$web/shared");
curl_close($ch);

// Stará „release“ databáza s dnešnými leadmi (ako na serveri).
$stara = new Storage("$tmp/ulozisko/stara.sqlite");
$id = $stara->ulozOdhad(['adresa' => null, 'psc' => null, 'obec' => 'Liptovský Mikuláš', 'lat' => null, 'lng' => null, 'bez_adresy' => 0, 'zo_zalohy' => 0,
    'dovod' => null, 'typ' => 'Byt', 'vymera' => 50.0, 'stav' => 'Pôvodný stav', 'balkon' => null, 'predstava_ceny' => null,
    'vysledok' => 'ok', 'cena_od' => 1, 'cena_do' => 2, 'pocet' => 3, 'veta' => null, 'dom_popis' => null]);
$stara->ulozKontakt('makler', null, '0905999888', false, $id, meno: 'Dnešný klient');
unset($stara);
mkdir("$ciel/backend/var/stara", 0777, true);
rename("$tmp/ulozisko/stara.sqlite", "$ciel/backend/var/stara/nacenime.sqlite");
$pocet = fn() => (int) (new PDO("sqlite:$web/shared/var/nacenime.sqlite"))->query("SELECT COUNT(*) FROM kontakty WHERE telefon = '0905999888'")->fetchColumn();

$out = $cron();
$check('cron cez odkaz: beží zo shared, bez spúšťača nič nezlučuje', [false, 0], [str_contains($out, 'SKÚŠKA') || str_contains($out, 'NAOSTRO'), $pocet()]);
file_put_contents("$web/shared/zlucit.txt", "release_20261202133142/backend/var/stara/nacenime.sqlite\n");
$out = $cron();
$check('spúšťač skúška: počty v logu, nič nezapíše, spúšťač spotrebovaný', [true, 0, false],
    [str_contains((string) @file_get_contents("$web/shared/zlucit.log"), 'leady (telefonát alebo PDF so súhlasom): 1'), $pocet(), is_file("$web/shared/zlucit.txt")]);
file_put_contents("$web/shared/zlucit.txt", "release_20261202133142/backend/var/stara/nacenime.sqlite\nnaostro\n");
$cron();
$check('spúšťač naostro: lead prenesený', [1, true], [$pocet(), str_contains((string) file_get_contents("$web/shared/zlucit.log"), 'Hotovo: prenesené 1 odhadov a 1 kontaktov')]);
file_put_contents("$web/shared/zlucit.txt", "release_20261202133142/backend/var/stara/nacenime.sqlite\nnaostro\n");
$cron();
$check('druhý spúšťač naostro: odmietne, nič nepridá', [1, true], [$pocet(), str_contains((string) file_get_contents("$web/shared/zlucit.log"), 'už bol zlúčený')]);
file_put_contents("$web/shared/zlucit.txt", "../../etc/passwd.sqlite\nnaostro\n");
$cron();
$check('spúšťač s „..“: odmietne', true, str_contains((string) file_get_contents("$web/shared/zlucit.log"), 'Neplatný spúšťač'));
$check('žiadna databáza v releasi', false, is_file("$ciel/backend/var/nacenime.sqlite"));
// Súbežný beh cronu: kým drží zámok predošlý beh, nový nič neposiela (inak by klient dostal PDF dvakrát).
$zamok = fopen("$web/shared/var/odosli-pdf.lock", 'c');
flock($zamok, LOCK_EX);
$check('súbežný beh cronu sa preskočí', true, str_contains($cron(), 'Predošlý beh ešte beží'));
flock($zamok, LOCK_UN);
$check('po skončení predošlého behu cron beží', true, str_contains($cron(), 'Odoslané:'));
exit($fail > 0 ? 1 : 0);
