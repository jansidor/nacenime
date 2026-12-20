<?php
declare(strict_types=1);
// Napojenie nacenime → CRM rozia.sk: celý tok leadu (API → databáza → cron → podpísaný webhook → prijímač) proti prijímaču, ktorý sa
// správa ako rozia.sk lib/inbound.ts (poradie kontrol, kódy odpovedí, idempotencia), overenie bin/over-napojenie.php,
// vzdané položky fronty (bin/fronta.php) a FTP spúšťače. Nič neposiela mimo 127.0.0.1.
foreach (['Config', 'Odhad', 'Validator', 'Storage', 'Adresy', 'Api', 'WebhookPodpis', 'Oznamovac', 'Cesty', 'Pdf', 'OdosielacPdf', 'OverenieNapojenia', 'Fronta', 'Spustac'] as $c) { require __DIR__ . "/../src/$c.php"; }
require __DIR__ . '/../vendor/autoload.php';

use Nacenime\{Api, Config, Fronta, Odhad, OdosielacPdf, OverenieNapojenia, Oznamovac, Pdf, Spustac, Storage};

$fail = 0;
$check = function (string $n, mixed $ocak, mixed $skut) use (&$fail): void {
    if ($ocak === $skut) { echo "ok   $n\n"; return; }
    $fail++; echo "FAIL $n\n  ocakavane: " . json_encode($ocak, JSON_UNESCAPED_UNICODE) . "\n  skutocne:  " . json_encode($skut, JSON_UNESCAPED_UNICODE) . "\n";
};

$root = realpath(__DIR__ . '/..');
$tmp = sys_get_temp_dir() . '/nacenime-napojenie-' . bin2hex(random_bytes(4));
mkdir($tmp);
$tajomstvo = str_repeat('f00dcafe', 8);

// Prijímač ako rozia.sk (app/api/inbound/nacenime/route.ts + lib/inbound.ts + ingest_nacenime_event): trailingSlash (308 bez lomky),
// 503 bez tajomstva, 401 zlý podpis, 400 zlé ID udalosti / telo, 200 {status} po uložení, opakovanie = duplicate.
$prijimac = <<<'PHP'
<?php
require getenv('SRC') . '/WebhookPodpis.php';
$cesta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$json = function (array $d, int $kod) { http_response_code($kod); header('Content-Type: application/json'); echo json_encode($d); exit; };
if (!str_ends_with($cesta, '/')) { http_response_code(308); header('Location: ' . $cesta . '/'); exit; }
if (!str_starts_with($cesta, '/api/inbound/nacenime/')) { http_response_code(404); exit; }
$tajomstvo = str_contains($cesta, '/bez-tajomstva/') ? '' : (str_contains($cesta, '/ine-tajomstvo/') ? str_repeat('0', 64) : getenv('SECRET'));
if (strlen($tajomstvo) < 32) $json(['error' => 'not_configured'], 503);
$telo = file_get_contents('php://input');
$sig = $_SERVER['HTTP_X_NACENIME_SIGNATURE'] ?? '';
if ($sig === '' || Nacenime\WebhookPodpis::over($sig, $telo, $tajomstvo) !== null) $json(['error' => 'unauthorized'], 401);
$event = $_SERVER['HTTP_X_NACENIME_EVENT_ID'] ?? '';
if (!preg_match('/^nacenime-lead-(\d{1,12})$/', $event, $m)) $json(['error' => 'invalid_event_id'], 400);
$d = json_decode($telo, true);
if (!is_array($d)) $json(['error' => 'invalid_json'], 400);
if ((string) ($d['id'] ?? '') !== $m[1]) $json(['error' => 'event_id_mismatch'], 400);
$db = getenv('DB');
$ulozene = is_file($db) ? json_decode(file_get_contents($db), true) : [];
if (isset($ulozene[$event])) $json(['status' => 'duplicate'], 200);
// process_inbound_event: kontakt je povinný; bez telefónu len so súhlasom (pdf_suhlas)
$tel = trim((string) ($d['telefon'] ?? '')); $mail = trim((string) ($d['email'] ?? ''));
$stav = ($tel === '' && $mail === '') || ($tel === '' && ($d['ziadost'] ?? '') !== 'pdf_suhlas') ? 'error' : 'processed';
$ulozene[$event] = ['stav' => $stav, 'telo' => $d];
file_put_contents($db, json_encode($ulozene, JSON_UNESCAPED_UNICODE));
$json(['status' => $stav], 200);
PHP;
file_put_contents("$tmp/prijimac.php", $prijimac);
$port = random_int(20000, 40000);
$proc = proc_open(['php', '-S', "127.0.0.1:$port", "$tmp/prijimac.php"],
    [1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/err.log", 'w']], $pipes, null,
    ['PATH' => (string) getenv('PATH'), 'SRC' => "$root/src", 'DB' => "$tmp/crm.json", 'SECRET' => $tajomstvo]);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    foreach (glob("$tmp/{,*/}*", GLOB_BRACE) ?: [] as $f) { if (is_file($f)) unlink($f); }
    foreach (glob("$tmp/*", GLOB_ONLYDIR) ?: [] as $d) { @rmdir($d); }
    @rmdir($tmp);
});
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }
$base = "http://127.0.0.1:$port/api/inbound/nacenime/";
$crm = fn(): array => is_file("$tmp/crm.json") ? json_decode(file_get_contents("$tmp/crm.json"), true) : [];

// Testy idú cez http://127.0.0.1, overenie inak vyžaduje https: http volanie obalíme a URL v konfigurácii nechávame https.
$http = function (string $url, array $h, string $telo) use ($port): array {
    $c = curl_init(preg_replace('#^https://rozia\.test/#', "http://127.0.0.1:$port/", $url));
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $telo, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5]);
    $o = curl_exec($c); $kod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE); $kam = (string) curl_getinfo($c, CURLINFO_REDIRECT_URL);
    curl_close($c);
    return [$kod, (string) $o, $kam];
};
$over = function (string $url, string $sec, bool $lead = false) use ($http): array {
    return (new OverenieNapojenia(new Config(array_filter(['NACENIME_LEAD_WEBHOOK' => $url, 'NACENIME_LEAD_WEBHOOK_SECRET' => $sec])), $http))->spusti($lead);
};
$urovne = fn(array $v): array => array_column($v, 0);
$obsahuje = fn(array $v, string $t): bool => (bool) array_filter($v, fn($r) => str_contains($r[1], $t));

// ── 1. overenie napojenia (bin/over-napojenie.php) ──
$v = $over('https://rozia.test/api/inbound/nacenime/', $tajomstvo);
$check('overenie: správne nastavenie = bez chýb', true, OverenieNapojenia::ok($v));
$check('overenie: nepodpísaná sonda 401, podpísaná sedí', true, $obsahuje($v, 'odmietol (401)') && $obsahuje($v, 'podpis sedí'));
$check('overenie: sondy sa v CRM neuložia', [], $crm());
$check('overenie: výstup neobsahuje tajomstvo', false, str_contains(OverenieNapojenia::text($v), $tajomstvo));

$v = $over('https://rozia.test/api/inbound/nacenime/ine-tajomstvo/', $tajomstvo);
$check('overenie: rôzne tajomstvá = chyba „podpis nesedí“', [false, true], [OverenieNapojenia::ok($v), $obsahuje($v, 'podpis nesedí')]);
$v = $over('https://rozia.test/api/inbound/nacenime/bez-tajomstva/', $tajomstvo);
$check('overenie: CRM bez tajomstva = 503 a chyba', [false, true], [OverenieNapojenia::ok($v), $obsahuje($v, '503')]);
$v = $over('https://rozia.test/api/inbound/nacenime', $tajomstvo);
$check('overenie: adresa bez lomky = chyba a hlásené presmerovanie 308', [false, true, true], [OverenieNapojenia::ok($v), $obsahuje($v, 'lomkou'), $obsahuje($v, '308')]);
$v = $over('https://rozia.test/api/inbound/zle/', $tajomstvo);
$check('overenie: zlá adresa = 404', true, $obsahuje($v, '(404)'));
$v = $over('https://rozia.test/api/inbound/nacenime/', '');
$check('overenie: bez tajomstva v nacenime = chyba, podpísaná sonda sa nepošle', [false, true, false], [OverenieNapojenia::ok($v), $obsahuje($v, 'SECRET nie je nastavené'), $obsahuje($v, 'podpis')]);
$v = $over('', '');
$check('overenie: bez webhooku = chyba', ['CHYBA'], $urovne($v));
$v = $over('http://rozia.test/api/inbound/nacenime/', $tajomstvo);
$check('overenie: http namiesto https = chyba', ['CHYBA'], $urovne($v));
$check('overenie: nedostupný prijímač = chyba', true, $obsahuje((new OverenieNapojenia(new Config(['NACENIME_LEAD_WEBHOOK' => 'https://rozia.test/api/inbound/nacenime/', 'NACENIME_LEAD_WEBHOOK_SECRET' => $tajomstvo]), fn() => [0, 'Could not resolve host', '']))->spusti(), 'nedostupný'));

$v = $over('https://rozia.test/api/inbound/nacenime/', $tajomstvo, true);
$ulozene = $crm();
$test = array_values($ulozene)[0] ?? [];
$check('skúšobný lead: v CRM spracovaný (processed)', [true, 1, 'processed'], [OverenieNapojenia::ok($v), count($ulozene), $test['stav'] ?? null]);
$check('skúšobný lead: ID mimo rozsahu skutočných leadov a meno TEST', [true, true], [($test['telo']['id'] ?? 0) >= OverenieNapojenia::TEST_ID_OD, str_starts_with((string) ($test['telo']['meno'] ?? ''), 'TEST')]);
$check('skúšobný lead má rovnaké polia ako skutočný (Oznamovac::data)', array_keys(Oznamovac::data(array_fill_keys(['id', 'vytvorene', 'druh', 'meno', 'telefon', 'email', 'typ', 'vymera', 'stav', 'adresa', 'psc', 'obec', 'cena_od', 'cena_do', 'vysledok', 'dovod', 'predstava_ceny', 'dom_popis'], null))), array_keys(OverenieNapojenia::dataTestu(time())));
@unlink("$tmp/crm.json");

// ── 2. celý tok skutočného leadu: API → databáza → cron (Oznamovac) → podpísaný webhook → CRM ──
$odhad = Odhad::zo_suboru(__DIR__ . '/../../design_handoff_nacenime/data/nacenime-cennik.json');
$st = new Storage("$tmp/n.sqlite");
$api = new Api($odhad, new Config([]), $st);
$o1 = ($o1R = $api->handle('POST', '/api/odhad', ['typ' => 'Byt', 'obec' => 'Ružomberok', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => 66, 'dovod' => 'Predaj', 'adresa' => ['ulica' => 'Podhora 48', 'psc' => '034 01']]))[1]['odhad_id'];
$check('tok: žiadosť o telefonát prijatá', 200, $api->handle('POST', '/api/kontakt/makler', ['telefon' => '0905 123 456', 'meno' => 'Jana Nováková', 'odhad_id' => $o1, 'odhad_kluc' => $o1R[1]['odhad_kluc']])[0]);
$o2 = ($o2R = $api->handle('POST', '/api/odhad', ['typ' => 'Dom', 'obec' => 'Martin', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => 120]))[1]['odhad_id'];
$check('tok: PDF so súhlasom prijaté', 200, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'peter@example.sk', 'suhlas' => true, 'odhad_id' => $o2, 'odhad_kluc' => $o2R[1]['odhad_kluc']])[0]);
$o3 = ($o3R = $api->handle('POST', '/api/odhad', ['typ' => 'Byt', 'obec' => 'Martin', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => 50]))[1]['odhad_id'];
$check('tok: PDF bez súhlasu prijaté', 200, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'bez@example.sk', 'suhlas' => false, 'odhad_id' => $o3, 'odhad_kluc' => $o3R[1]['odhad_kluc']])[0]);
$maily = [];
$wh = Oznamovac::webhook($base, $tajomstvo);
$r = (new Oznamovac($st, function (string $komu, string $p) use (&$maily) { $maily[] = $p; }, ['makler@nacenime.sk'], $wh))->spusti();
$check('tok: cron oznámil 2 leady (telefonát, PDF so súhlasom), PDF bez súhlasu nie', ['oznamene' => 2, 'zlyhalo' => 0], $r);
$ulozene = $crm();
$check('tok: v CRM sú 2 spracované leady', [['nacenime-lead-1', 'processed'], ['nacenime-lead-2', 'processed']], array_map(fn($k, $x) => [$k, $x['stav']], array_keys($ulozene), $ulozene));
$t1 = $ulozene['nacenime-lead-1']['telo'] ?? [];
$check('tok: telefonát nesie meno, telefón, obec a rozpätie', ['telefonat', 'Jana Nováková', '0905 123 456', 'Ružomberok', true], [$t1['ziadost'] ?? null, $t1['meno'] ?? null, $t1['telefon'] ?? null, $t1['obec'] ?? null, is_int($t1['cena_od'] ?? null)]);
$check('tok: PDF so súhlasom ide ako pdf_suhlas s e-mailom', ['pdf_suhlas', 'peter@example.sk'], [$ulozene['nacenime-lead-2']['telo']['ziadost'] ?? null, $ulozene['nacenime-lead-2']['telo']['email'] ?? null]);
$check('tok: maklér dostal 2 e-maily', 2, count($maily));
$check('tok: ďalší beh cronu už nič neposiela', ['oznamene' => 0, 'zlyhalo' => 0], (new Oznamovac($st, fn() => null, ['makler@nacenime.sk'], $wh))->spusti());
// opakované doručenie toho istého leadu (napr. po výpadku odpovede) CRM nezdvojí
$wh($t1);
$check('tok: opakované doručenie CRM nezdvojí', 2, count($crm()));

// ── 3. vzdané položky: dôvod sa uloží, health ich hlási, fronta.php ich vypíše a vráti do fronty ──
$pdf = new Pdf('+421 900 000 000', 'info@nacenime.sk');
$zlyhaj = function () { throw new \RuntimeException('SMTP Error: The following recipients failed: peter@example.sk'); };
for ($i = 0; $i < 6; $i++) { (new OdosielacPdf($st, $pdf, $zlyhaj))->spusti(); }
$whZle = Oznamovac::webhook("http://127.0.0.1:$port/api/inbound/nacenime/ine-tajomstvo/", $tajomstvo);
$o4 = ($o4R = $api->handle('POST', '/api/odhad', ['typ' => 'Byt', 'obec' => 'Martin', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => 70]))[1]['odhad_id'];
$api->handle('POST', '/api/kontakt/makler', ['telefon' => '0911 222 333', 'odhad_id' => $o4, 'odhad_kluc' => $o4R[1]['odhad_kluc']]);
for ($i = 0; $i < 6; $i++) { (new Oznamovac($st, fn() => null, [], $whZle))->spusti(time() + $i * 86400); }
$f = $st->fronta(true);
$check('vzdané: 2 PDF a 1 oznámenie', [2, 1], [$f['vzdane'], $f['vzdane_oznamenia']]);
$st->nastavStav('cron_posledny', (string) time());
[$kod, $h] = (new Api($odhad, new Config(['NACENIME_LEAD_WEBHOOK' => $base]), $st))->healthFronta();
$check('health/fronta hlási vzdane_pdf aj vzdane_oznamenia', [2, 1], [$h['vzdane_pdf'] ?? null, $h['vzdane_oznamenia'] ?? null]);
$z = (new Fronta($st))->zoznam();
$check('fronta: zoznam ukazuje dôvod (SMTP, 401)', [true, true], [str_contains($z, 'SMTP Error'), str_contains($z, 'Webhook vrátil 401')]);
$check('fronta: e-mail a telefón sú skrátené', [false, false, true], [str_contains($z, 'peter@example.sk'), str_contains($z, '0911 222 333'), str_contains($z, 'pe***@example.sk')]);
$idPdf = (int) $st->vzdane(5)[0]['id'];
$check('fronta: znova vráti PDF do fronty', true, str_contains((new Fronta($st))->prikaz(['znova', (string) $idPdf]), 'späť vo fronte'));
$check('fronta: znova pri nevzdanom kontakte nič nemení', true, str_contains((new Fronta($st))->prikaz(['znova', (string) $idPdf]), 'nie je'));
$r = (new OdosielacPdf($st, $pdf, fn() => null))->spusti();
$check('fronta: po znova PDF odíde a vzdaných ubudne', [1, 1], [$r['odoslane'], $st->fronta(true)['vzdane']]);
$check('fronta: neznámy príkaz', true, str_contains((new Fronta($st))->prikaz(['zmaz', '1']), 'Neznámy'));

// ── 4. FTP spúšťač (cron): fronta.txt → fronta.log, spúšťač sa spracuje raz ──
$shared = "$tmp/shared";
mkdir($shared);
$check('spúšťač: bez súboru nič', null, Spustac::spracuj($shared, 'fronta', fn() => 'x'));
file_put_contents("$shared/fronta.txt", "zoznam\n");
$out = Spustac::spracuj($shared, 'fronta', fn(array $a) => (new Fronta($st))->prikaz($a));
$check('spúšťač: výsledok v logu a spúšťač premenovaný', [true, true, false, 1], [str_contains((string) $out, 'Vzdané položky'), str_contains((string) file_get_contents("$shared/fronta.log"), 'Vzdané položky'), is_file("$shared/fronta.txt"), count(glob("$shared/fronta.txt.hotovo-*") ?: [])]);
file_put_contents("$shared/overit-napojenie.txt", '');
$out = Spustac::spracuj($shared, 'overit-napojenie', fn(array $a) => OverenieNapojenia::text((new OverenieNapojenia(new Config(['NACENIME_LEAD_WEBHOOK' => 'https://rozia.test/api/inbound/nacenime/', 'NACENIME_LEAD_WEBHOOK_SECRET' => $tajomstvo]), $http))->spusti(in_array('testovaci-lead', $a, true))));
$check('spúšťač overit-napojenie: sondy prejdú, bez skúšobného leadu', [true, 2], [str_contains((string) $out, 'podpis sedí'), count($crm())]);

exit($fail > 0 ? 1 : 0);
