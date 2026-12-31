<?php
declare(strict_types=1);
foreach (['Config', 'Odhad', 'Validator', 'Dom', 'Storage', 'Adresy', 'Api', 'Leady'] as $c) { require __DIR__ . "/../src/$c.php"; }

use Nacenime\{Adresy, Api, Config, Leady, Odhad, Storage};

$odhad = Odhad::zo_suboru(__DIR__ . '/../../design_handoff_nacenime/data/nacenime-cennik.json');
$fail = 0;
$check = function (string $n, mixed $ocak, mixed $skut) use (&$fail): void {
    if ($ocak === $skut) { echo "ok   $n\n"; return; }
    $fail++; echo "FAIL $n\n  ocakavane: " . json_encode($ocak, JSON_UNESCAPED_UNICODE) . "\n  skutocne:  " . json_encode($skut, JSON_UNESCAPED_UNICODE) . "\n";
};
$nova = function (array $cfg = [], ?callable $http = null) use ($odhad): array {
    $config = new Config($cfg);
    $st = new Storage(':memory:');
    return [new Api($odhad, $config, $st, new Adresy($odhad, $config, $http)), $st];
};
$valid = ['typ' => 'Byt', 'obec' => 'Ružomberok', 'stav' => 'Kompletná rekonštrukcia', 'vymera' => '66'];

[$api, $st] = $nova();
[$k, $r] = $api->handle('POST', '/api/odhad', $valid);
$check('odhad 200', [200, 'ok', 131000, 145000, 1], [$k, $r['stav'], $r['od'], $r['do'], $r['odhad_id']]);
$check('odhad poznámka', 'Vyššiu cenu dosahujú byty po rekonštrukcii a s dobrou prípravou predaja.', $r['poznamka']);
$check('desatinná čiarka', 200, $api->handle('POST', '/api/odhad', ['vymera' => '66,5'] + $valid)[0]);
foreach (['9', '2001', 'abc', '', '1e3'] as $v) {
    $check("výmera '$v' je neplatná", [422, 'Zadajte výmeru od 10 do 2000 m².'], [($x = $api->handle('POST', '/api/odhad', ['vymera' => $v] + $valid))[0], $x[1]['chyby']['vymera'] ?? null]);
}
// predstava ceny a súradnice: nezmyselné hodnoty sa neukladajú
foreach ([['99999999999999999999', null], [-5, null], ['0', null], ['abc', null], ['150 000', 150000], [100000000, 100000000]] as [$vst, $oc]) {
    [$a2, $s2] = $nova();
    $a2->handle('POST', '/api/odhad', ['predstava_ceny' => $vst, 'adresa' => ['lat' => 999, 'lng' => 19.3]] + $valid);
    $check('predstava ceny ' . json_encode($vst), [$oc, null, null], [($z = $s2->pdo()->query('SELECT predstava_ceny, lat, lng FROM odhady WHERE id = 1')->fetch(PDO::FETCH_NUM))[0] === null ? null : (int) $z[0], $z[1], $z[2]]);
}
// hodinový strop kontaktov na IP
[$a3] = $nova(['NACENIME_KONTAKT_LIMIT' => '3', 'NACENIME_RATE_LIMIT' => '0']);
$kody = [];
for ($i = 0; $i < 5; $i++) { $kody[] = $a3->handle('POST', '/api/kontakt/mimo-regionu', ['email' => "a$i@x.sk"], [], '1.2.3.4')[0]; }
$check('kontakt: po 3 odoslaniach za hodinu 429', [200, 200, 200, 429, 429], $kody);
$check('kontakt: iná IP prejde, odhad nie je obmedzený', [200, 200], [$a3->handle('POST', '/api/kontakt/mimo-regionu', ['email' => 'b@x.sk'], [], '5.6.7.8')[0], $a3->handle('POST', '/api/odhad', $valid, [], '1.2.3.4')[0]]);
$check('neznámy typ', 422, $api->handle('POST', '/api/odhad', ['typ' => 'Hrad'] + $valid)[0]);
$check('pozemok bez stavu', 200, $api->handle('POST', '/api/odhad', ['typ' => 'Pozemok', 'obec' => 'Martin', 'vymera' => 800])[0]);
$check('mimo regiónu sa neukladá', [200, 'mimo regiónu', false], [($x = $api->handle('POST', '/api/odhad', ['obec' => 'Žilina'] + $valid))[0], $x[1]['stav'], isset($x[1]['odhad_id'])]);
$check('GET na odhad = 405', 405, $api->handle('GET', '/api/odhad')[0]);
$check('neznáma cesta = 404', 404, $api->handle('GET', '/api/nic')[0]);

// kontakty
$check('pdf bez e-mailu', [422, 'Zadajte e-mail.'], [($x = $api->handle('POST', '/api/kontakt/pdf', ['email' => 'zle']))[0], $x[1]['chyby']['email']]);
$check('pdf ok, súhlas predvolene nie', [200, 0], [$api->handle('POST', '/api/kontakt/pdf', ['email' => 'a@b.sk', 'odhad_id' => 1, 'odhad_kluc' => $r['odhad_kluc']])[0], $st->kontakty('pdf')[0]['suhlas']]);
$check('cudzí odhad bez kľúča: 422', 422, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'utocnik@x.sk', 'odhad_id' => 1])[0]);
$check('cudzí odhad so zlým kľúčom: 422', 422, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'utocnik@x.sk', 'odhad_id' => 1, 'odhad_kluc' => str_repeat('0', 32)])[0]);
$check('kľúč nie je text: 422', 422, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'utocnik@x.sk', 'odhad_id' => 1, 'odhad_kluc' => ['x']])[0]);
$check('kľúč je náhodný a v DB len hash', [true, false], [(bool) preg_match('/^[0-9a-f]{32}$/', $r['odhad_kluc']), $st->pdo()->query('SELECT kluc FROM odhady WHERE id = 1')->fetchColumn() === $r['odhad_kluc']]);
$api->handle('POST', '/api/kontakt/pdf', ['email' => 'c@d.sk', 'suhlas' => true]);
$check('pdf súhlas true', 1, $st->kontakty('pdf')[1]['suhlas']);
$check('pdf súhlas "true" (string) neplatí', 0, ($api->handle('POST', '/api/kontakt/pdf', ['email' => 'e@f.sk', 'suhlas' => 'true'])) ? $st->kontakty('pdf')[2]['suhlas'] : -1);
$check('neznámy odhad_id', 422, $api->handle('POST', '/api/kontakt/pdf', ['email' => 'a@b.sk', 'odhad_id' => 999])[0]);
$check('telefón < 9 číslic', 422, $api->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 12'])[0]);
$check('telefón s písmenami', 422, $api->handle('POST', '/api/kontakt/makler', ['telefon' => '0900abc1234'])[0]);
$check('telefón ok', [200, 'Ďakujeme, ozveme sa vám.'], [($x = $api->handle('POST', '/api/kontakt/makler', ['telefon' => '+421 900 123 456', 'odhad_id' => 1, 'odhad_kluc' => $r['odhad_kluc']]))[0], $x[1]['sprava']]);
$check('mimo regiónu e-mail', [200, 'Ďakujeme, dáme vám vedieť.'], [($x = $api->handle('POST', '/api/kontakt/mimo-regionu', ['email' => 'x@y.sk']))[0], $x[1]['sprava']]);
$check('honeypot: úspech, ale neuloží', [200, 0], [$api->handle('POST', '/api/kontakt/makler', ['telefon' => '0900123456', 'web' => 'spam'])[0], count($st->kontakty('mimo_regionu')) - 1]);
$check('honeypot makler neuložený', 1, count($st->kontakty('makler')));
$check('telefonát s cudzím odhadom bez kľúča: uloží sa bez odhadu', [200, null], [$api->handle('POST', '/api/kontakt/makler', ['telefon' => '0944 555 666', 'odhad_id' => 1])[0], array_slice($st->kontakty('makler'), -1)[0]['odhad_id']]);

// SQL injection v texte sa uloží ako text
$api->handle('POST', '/api/odhad', ['obec' => "Martin'); DROP TABLE odhady;--"] + $valid);
$check('injection: tabuľka žije', 200, $api->handle('POST', '/api/odhad', $valid)[0]);

// rate limit
[$api2] = $nova(['NACENIME_RATE_LIMIT' => '3']);
$kody = [];
for ($i = 0; $i < 5; $i++) { $kody[] = $api2->handle('GET', '/api/obec', [], ['obec' => 'Martin'], '1.2.3.4')[0]; }
$check('rate limit: 4. požiadavka = 429', [200, 200, 200, 429, 429], $kody);
$check('rate limit: iná IP prejde', 200, $api2->handle('GET', '/api/obec', [], ['obec' => 'Martin'], '5.6.7.8')[0]);

// obec / adresa
$check('obec v regióne', [200, true, 'Ružomberok'], [($x = $api->handle('GET', '/api/obec', [], ['obec' => 'ruzomberok']))[0], $x[1]['v_regione'], $x[1]['obec']]);
$check('obec mimo', false, $api->handle('GET', '/api/obec', [], ['obec' => 'Žilina'])[1]['v_regione']);
$check('adresa < 3 znaky = bez hľadania', [200, []], [($x = $api->handle('GET', '/api/adresa', [], ['q' => 'By']))[0], $x[1]['navrhy']]);
$check('bez kľúča = záloha', true, $api->handle('GET', '/api/adresa', [], ['q' => 'Bystrická'])[1]['zaloha']);
$volania = [];
[$g] = $nova(['NACENIME_GOOGLE_API_KEY' => 'tajny'], function ($m, $u, $h, $b) use (&$volania) {
    $volania[] = [$m, $u, $h, $b];
    return [200, str_contains($u, 'autocomplete')
        ? json_encode(['suggestions' => [['placePrediction' => ['placeId' => 'ChIJabcdefghijk', 'structuredFormat' => ['mainText' => ['text' => 'Bystrická cesta 12'], 'secondaryText' => ['text' => 'Ružomberok']]]]]])
        : json_encode(['formattedAddress' => 'x', 'location' => ['latitude' => 49.07, 'longitude' => 19.3], 'addressComponents' => [['longText' => 'Žilina', 'types' => ['locality']]]])];
});
$x = $g->handle('GET', '/api/adresa', [], ['q' => 'Bystrická', 'token' => 'abcdefgh1234'])[1];
$body = json_decode($volania[0][3], true);
$check('návrhy z Google', 'Bystrická cesta 12', $x['navrhy'][0]['hlavny']);
$check('Google dostal parametre', ['sk', 'sk', 'abcdefgh1234', 'tajny'], [$body['regionCode'], $body['languageCode'], $body['sessionToken'], $volania[0][2]['X-Goog-Api-Key']]);
$check('kľúč nie je v odpovedi', false, str_contains(json_encode($x), 'tajny'));
$d = $g->handle('GET', '/api/adresa/detail', [], ['id' => 'ChIJabcdefghijk'])[1];
$check('detail: obec mimo regiónu', [false, 49.07], [$d['v_regione'], $d['lat']]);
$check('detail: neplatné id', 422, $g->handle('GET', '/api/adresa/detail', [], ['id' => '../x'])[0]);

// regresie z fuzz testu
$check('?obec[]=x nespôsobí chybu', 422, $api->handle('GET', '/api/obec', [], ['obec' => ['x']])[0]);
$check('?q[]=x je prázdne hľadanie', [200, []], [($x = $api->handle('GET', '/api/adresa', [], ['q' => ['x']]))[0], $x[1]['navrhy']]);
[$gz] = $nova(['NACENIME_GOOGLE_API_KEY' => 'k'], fn() => [200, '{"suggestions":"x"}']);
$check('Google vráti nezmysel = bez výnimky', [200, []], [($x = $gz->handle('GET', '/api/adresa', [], ['q' => 'Bystrická']))[0], $x[1]['navrhy']]);
[$gz2] = $nova(['NACENIME_GOOGLE_API_KEY' => 'k'], fn() => [200, '{"location":{"latitude":"a","longitude":null},"addressComponents":"x"}']);
$check('detail s nezmyslom = záloha', true, $gz2->handle('GET', '/api/adresa/detail', [], ['id' => 'ChIJabcdefghijk'])[1]['zaloha'] ?? false);

// denný strop volaní na Google
$volaniaG = 0;
$configG = new Config(['NACENIME_GOOGLE_API_KEY' => 'k', 'NACENIME_GOOGLE_DENNY_LIMIT' => '3', 'NACENIME_RATE_LIMIT' => '0']);
$stG = new Storage(':memory:');
$apiG = new Api($odhad, $configG, $stG);
$apiG2 = new Api($odhad, $configG, $stG, new Adresy($odhad, $configG, function () use (&$volaniaG) { $volaniaG++; return [200, '{"suggestions":[]}']; }, $stG));
$kodyG = [];
for ($i = 0; $i < 6; $i++) { $kodyG[] = $apiG2->handle('GET', '/api/adresa', [], ['q' => 'Bystrická'])[1]['zaloha'] ?? false; }
$check('Google sa zavolá najviac 3× za deň', 3, $volaniaG);
$check('po vyčerpaní stropu je záloha', [false, false, false, true, true, true], $kodyG);
$check('počítadlo sa nuluje novým dňom', [1, 1, 2], [$stG->zvysDenne('x', '2026-01-01'), $stG->zvysDenne('x', '2026-01-02'), $stG->zvysDenne('x', '2026-01-02')]);
$check('stará počítadlá (nad 7 dní) sa mažú', 1, (function () use ($stG) { $stG->zvysDenne('stary', '2026-01-01'); return $stG->zvysDenne('stary', '2026-02-01'); })());
$vol0 = 0;
$cfgBez = new Config(['NACENIME_GOOGLE_API_KEY' => 'k', 'NACENIME_GOOGLE_DENNY_LIMIT' => '0']);
$stBez = new Storage(':memory:');
$apiBez = new Api($odhad, $cfgBez, $stBez, new Adresy($odhad, $cfgBez, function () use (&$vol0) { $vol0++; return [200, '{"suggestions":[]}']; }, $stBez));
for ($i = 0; $i < 10; $i++) { $apiBez->handle('GET', '/api/adresa', [], ['q' => 'Bystrická'], ''); }
$check('limit 0 = bez stropu', 10, $vol0);

// health
$check('health ok', [200, ['stav' => 'ok']], $api->handle('GET', '/api/health'));
$check('health POST = 405', 405, $api->handle('POST', '/api/health')[0]);
[$apiL] = $nova(['NACENIME_RATE_LIMIT' => '1']);
$apiL->handle('GET', '/api/obec', [], ['obec' => 'Martin'], '9.9.9.9');
$apiL->handle('GET', '/api/obec', [], ['obec' => 'Martin'], '9.9.9.9');
$check('health nie je limitovaný', 200, $apiL->handle('GET', '/api/health', [], [], '9.9.9.9')[0]);

// leady a CSV
[$gl, $sl] = $nova();
$kgl = $gl->handle('POST', '/api/odhad', ['obec' => 'Martin', 'stav' => 'Pôvodný'] + $valid)[1]['odhad_kluc'];
$gl->handle('POST', '/api/kontakt/makler', ['telefon' => '+421 900 123 456', 'odhad_id' => 1, 'odhad_kluc' => $kgl]);
$gl->handle('POST', '/api/kontakt/pdf', ['email' => 'bez@suhlasu.sk', 'odhad_id' => 1, 'odhad_kluc' => $kgl]);
$gl->handle('POST', '/api/kontakt/pdf', ['email' => '=HYPERLINK("http://zle")@x.sk', 'suhlas' => true]); // neplatný e-mail
$gl->handle('POST', '/api/kontakt/pdf', ['email' => 'so@suhlasom.sk', 'suhlas' => true, 'odhad_id' => 1, 'odhad_kluc' => $kgl]);
$check('leady: makler + pdf so súhlasom', ['makler', 'pdf'], array_column($sl->leady(), 'druh'));
$check('leady od dátumu v budúcnosti', [], $sl->leady('2999-01-01'));
$check('CSV neutralizuje vzorce', ["'=SUM(A1)", "'+421900", "'-1", "'@x", 'bežný', ''], array_map([Leady::class, 'bezpecne'], ['=SUM(A1)', '+421900', '-1', '@x', 'bežný', '']));
$csv = Leady::csv($sl->leady());
$check('CSV má BOM, hlavičku a 2 riadky', [true, 3], [str_starts_with($csv, "\xEF\xBB\xBFid;vytvorene"), count(array_filter(explode("\n", $csv)))]);
$check('CSV obsahuje telefón ako text', true, str_contains($csv, "'+421 900 123 456"));

// duplicity
[$gd, $sd] = $nova();
$kgd = $gd->handle('POST', '/api/odhad', $valid)[1]['odhad_kluc'];
for ($i = 0; $i < 3; $i++) { $gd->handle('POST', '/api/kontakt/pdf', ['email' => 'Jozo@Example.SK', 'odhad_id' => 1, 'odhad_kluc' => $kgd]); }
$check('3× to isté PDF = 1 záznam', 1, count($sd->kontakty('pdf')));
$gd->handle('POST', '/api/kontakt/pdf', ['email' => 'jozo@example.sk', 'odhad_id' => 1, 'odhad_kluc' => $kgd, 'suhlas' => true]);
$check('opakovanie so súhlasom doplní súhlas, nie nový záznam', [1, 1], [count($sd->kontakty('pdf')), $sd->kontakty('pdf')[0]['suhlas']]);
$gd->handle('POST', '/api/kontakt/pdf', ['email' => 'jozo@example.sk', 'odhad_id' => 1, 'odhad_kluc' => $kgd]);
$check('opakovanie bez súhlasu súhlas nezruší', 1, $sd->kontakty('pdf')[0]['suhlas']);
$gd->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 123 456', 'odhad_id' => 1, 'odhad_kluc' => $kgd]);
$gd->handle('POST', '/api/kontakt/makler', ['telefon' => '0900123456', 'odhad_id' => 1, 'odhad_kluc' => $kgd]);
$gd->handle('POST', '/api/kontakt/makler', ['telefon' => '0900-123-456', 'odhad_id' => 1, 'odhad_kluc' => $kgd]);
$check('telefón v rôznom zápise = 1 záznam', 1, count($sd->kontakty('makler')));
$gd->handle('POST', '/api/kontakt/makler', ['telefon' => '0911 222 333', 'odhad_id' => 1, 'odhad_kluc' => $kgd]);
$check('iný telefón = nový záznam', 2, count($sd->kontakty('makler')));
$id1 = $sd->ulozKontakt('mimo_regionu', 'x@y.sk', null, false, null, 600, 1000);
$check('po uplynutí okna sa uloží znova', true, $id1 !== $sd->ulozKontakt('mimo_regionu', 'x@y.sk', null, false, null, 600, 1000 + 601));
$check('v okne sa neuloží', true, ($id2 = $sd->ulozKontakt('mimo_regionu', 'z@y.sk', null, false, null, 600, 5000)) === $sd->ulozKontakt('mimo_regionu', 'z@y.sk', null, false, null, 600, 5100));
$check('rovnaký e-mail pre iný odhad = nový záznam', true, $sd->ulozKontakt('pdf', 'jozo@example.sk', null, false, null) !== $sd->kontakty('pdf')[0]['id']);

// strop PDF na jeden e-mail za 24 h
[$gs, $ss] = $nova(['NACENIME_PDF_NA_EMAIL' => '2']);
for ($i = 0; $i < 4; $i++) {
    $o = $gs->handle('POST', '/api/odhad', $valid)[1];
    $kody[$i] = $gs->handle('POST', '/api/kontakt/pdf', ['email' => $i % 2 ? 'Obet@Example.sk' : 'obet@example.sk', 'odhad_id' => $o['odhad_id'], 'odhad_kluc' => $o['odhad_kluc']])[0];
}
$check('strop PDF na e-mail: odpoveď vždy 200, uložia sa 2', [[200, 200, 200, 200], 2], [array_slice($kody, 0, 4), count($ss->kontakty('pdf'))]);
$o = $gs->handle('POST', '/api/odhad', $valid)[1];
$gs->handle('POST', '/api/kontakt/pdf', ['email' => 'iny@example.sk', 'odhad_id' => $o['odhad_id'], 'odhad_kluc' => $o['odhad_kluc']]);
$check('strop PDF: iný e-mail prejde', 3, count($ss->kontakty('pdf')));

// GDPR
[$g2, $s2] = $nova();
$kg2 = $g2->handle('POST', '/api/odhad', $valid)[1]['odhad_kluc'];
$g2->handle('POST', '/api/kontakt/pdf', ['email' => 'jozo@example.sk', 'odhad_id' => 1, 'odhad_kluc' => $kg2]);
$g2->handle('POST', '/api/kontakt/makler', ['telefon' => '0900123456', 'odhad_id' => 1, 'odhad_kluc' => $kg2]);
$check('export podľa e-mailu', ['jozo@example.sk'], array_column($s2->najdiKontakty('jozo@example.sk'), 'email'));
$check('zmazanie e-mailu', 1, $s2->zmazKontakty('jozo@example.sk'));
$check('telefón ostal (odhad ešte potrebný)', 1, count($s2->najdiKontakty('0900123456')));
$check('zmazanie telefónu', 1, $s2->zmazKontakty('0900123456'));
$check('odhad zmazaného kontaktu je preč', false, $s2->odhadExistuje(1));
$g2->handle('POST', '/api/odhad', $valid); // cudzí odhad bez kontaktu
$check('cudzí odhad ostáva', true, $s2->odhadExistuje(2));
$check('po zmazaní nič', [], $s2->najdiKontakty('0900123456'));
$g2->handle('POST', '/api/kontakt/mimo-regionu', ['email' => 'stary@example.sk']);
$check('retencia: čerstvé ostáva', ['kontakty' => 0, 'odhady' => 0], $s2->zmazStarsie(24));
$check('retencia: staré ide preč', 1, $s2->zmazStarsie(24, strtotime('+30 months'))['kontakty']);

// nepovinné meno pri žiadosti o telefonát
$sm = new Storage(':memory:'); $am = new Api($odhad, new Config(['NACENIME_RATE_LIMIT' => '0']), $sm);
$om = ($omR = $am->handle('POST', '/api/odhad', ['typ' => 'Byt', 'obec' => 'Martin', 'stav' => 'Pôvodný', 'vymera' => 60]))[1]['odhad_id'];
$am->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 111 222', 'meno' => "  Jana \t Nováková\u{0000} ", 'odhad_id' => $om, 'odhad_kluc' => $omR[1]['odhad_kluc']]);
$check('meno sa uloží očistené', 'Jana Nováková', $sm->kontakty('makler')[0]['meno'] ?? null);
$am->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 333 444', 'meno' => '   ', 'odhad_id' => $om, 'odhad_kluc' => $omR[1]['odhad_kluc']]);
$k2 = $sm->kontakty('makler')[1] ?? [];
$check('prázdne meno = null', [true, null], [array_key_exists('meno', $k2), $k2['meno'] ?? null]);
$check('meno dlhšie ako 80 znakov: 422', [422, 'meno'], [($x = $am->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 555 666', 'meno' => str_repeat('a', 81), 'odhad_id' => $om, 'odhad_kluc' => $omR[1]['odhad_kluc']]))[0], array_key_first($x[1]['chyby'] ?? [])]);
$check('meno nie je text: ignoruje sa', 200, $am->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 777 888', 'meno' => ['x'], 'odhad_id' => $om, 'odhad_kluc' => $omR[1]['odhad_kluc']])[0]);
$am->handle('POST', '/api/kontakt/makler', ['telefon' => '0900 111 222', 'odhad_id' => $om, 'odhad_kluc' => $omR[1]['odhad_kluc']]);
$check('opakovaná žiadosť bez mena meno nezmaže', 'Jana Nováková', $sm->kontakty('makler')[0]['meno']);

// monitoring cronu: /api/health/fronta
$sf = new Storage(':memory:'); $af = new Api($odhad, new Config(['NACENIME_RATE_LIMIT' => '0']), $sf);
$t0 = strtotime('2026-11-16 10:00:00 UTC');
$check('cron ešte nebežal: 503', [503, 'cron nebeží'], [($x = $af->healthFronta($t0))[0], $x[1]['stav']]);
$sf->nastavStav('cron_posledny', (string) ($t0 - 60));
$check('cron beží, prázdna fronta: 200', [200, 'ok', 1, 0], [($x = $af->healthFronta($t0))[0], $x[1]['stav'], $x[1]['cron_pred_minutami'], $x[1]['cakajuce']]);
$of = ($ofR = $af->handle('POST', '/api/odhad', ['typ' => 'Byt', 'obec' => 'Martin', 'stav' => 'Pôvodný', 'vymera' => 60]))[1]['odhad_id'];
$sf->ulozKontakt('pdf', 'a@b.sk', null, false, $of, 600, $t0 - 120);
$check('PDF čaká 2 minúty: ešte ok', [200, 1], [($x = $af->healthFronta($t0))[0], $x[1]['cakajuce']]);
$sf->nastavStav('cron_posledny', (string) ($t0 + 17 * 60)); // cron beží, ale PDF neodchádza (napr. zlé SMTP)
$check('PDF čaká 20 minút: 503 fronta stojí', [503, 'fronta stojí', 20], [($x = $af->healthFronta($t0 + 18 * 60))[0], $x[1]['stav'], $x[1]['najdlhsie_caka_minut']]);
$check('cron 20 minút nebežal: 503', [503, 'cron nebeží'], [($x = $af->healthFronta($t0 + 38 * 60))[0], $x[1]['stav']]);
$check('telefonát bez nastavených oznámení frontu nezdrží', 0, (function () use ($sf, $of, $t0) { $sf->ulozKontakt('makler', null, '0900 111 222', false, $of, 600, $t0); return $sf->fronta(false)['pocet'] - 1; })());
$check('s nastaveným NACENIME_LEAD_EMAIL sa ráta aj oznámenie', 2, $sf->fronta(true)['pocet']);
$check('cez HTTP cestu aj mimo limitu požiadaviek', 503, (new Api($odhad, new Config(['NACENIME_RATE_LIMIT' => '1']), new Storage(':memory:')))->handle('GET', '/api/health/fronta', [], [], '1.2.3.4')[0]);

exit($fail > 0 ? 1 : 0);
