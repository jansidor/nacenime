<?php
declare(strict_types=1);
// Odošle čakajúce e-maily s PDF a oznámenia o nových leadoch. Pusti z cronu každú minútu: * * * * * php backend/bin/odosli-pdf.php
require __DIR__ . '/../vendor/autoload.php';
foreach (['Config', 'Cesty', 'Storage', 'Api', 'Pdf', 'Posta', 'OdosielacPdf', 'WebhookPodpis', 'Oznamovac', 'CrmStorage', 'Crm', 'Zlucenie', 'Spustac', 'Fronta', 'OverenieNapojenia'] as $c) { require __DIR__ . "/../src/$c.php"; }

use Nacenime\{Cesty, Config, Crm, CrmStorage, Fronta, OdosielacPdf, OverenieNapojenia, Oznamovac, Pdf, Posta, Spustac, Storage, Zlucenie};

$root = dirname(__DIR__);
$config = Config::nacitaj(Cesty::envSubor($root));
$posta = new Posta($config);
$dbCesta = Cesty::dbCesta($config, $root);
$storage = new Storage($dbCesta);
$storage->nastavStav('cron_posledny', (string) time()); // pre monitoring /api/health/fronta
// Len jeden beh naraz: ak predošlý beh ešte posiela (pomalé SMTP), súbežný by vybral tie isté PDF a klient by dostal e-mail dvakrát.
// Zámok uvoľní systém aj pri páde procesu. Zaseknutý beh odhalí /api/health/fronta („fronta stojí“).
$zamok = fopen(dirname($dbCesta) . '/odosli-pdf.lock', 'c');
if ($zamok === false || !flock($zamok, LOCK_EX | LOCK_NB)) {
    echo "Predošlý beh ešte beží, tento sa preskakuje.\n";
    exit(0);
}
// Jednorazové zlúčenie databáz, ak je v shared spúšťač zlucit.txt (nahraný cez FTP, bez SSH). Pred odosielaním,
// aby prenesené leady a PDF odišli hneď v tomto behu. Pozri src/Zlucenie.php.
if (($shared = Cesty::zdielany($root)) !== null) {
    Cesty::zapamataj($root, $shared); // aby shared našiel aj web, keď je release odkaz inam
    if (($t = Zlucenie::zoSpustaca($storage, $shared)) !== null) {
        echo $t;
    }
    // FTP spúšťače (výsledok v shared/<názov>.log): fronta.txt („zoznam“ | „znova <id>“), overit-napojenie.txt (prázdny | „testovaci-lead“).
    echo Spustac::spracuj($shared, 'fronta', fn(array $a) => (new Fronta($storage))->prikaz($a)) ?? '';
    echo Spustac::spracuj($shared, 'overit-napojenie', fn(array $a) => OverenieNapojenia::text((new OverenieNapojenia($config))->spusti(in_array('testovaci-lead', $a, true)))) ?? '';
}
$r = (new OdosielacPdf($storage, new Pdf($config->get('KONTAKT_TELEFON', '+421 951 161 561'), $config->get('KONTAKT_EMAIL', 'info@nacenime.sk')), $posta->posli(...)))->spusti($config->get('MAKLER_NAME'));
echo "Odoslané: {$r['odoslane']}, zlyhalo: {$r['zlyhalo']}, preskočené: {$r['preskocene']}\n";

// Oznámenia o leadoch: e-mail na NACENIME_LEAD_EMAIL (čiarkou oddelené), voliteľne webhook NACENIME_LEAD_WEBHOOK (n8n, CRM),
// podpísaný tajomstvom NACENIME_LEAD_WEBHOOK_SECRET (HMAC-SHA256, viď docs/WEBHOOK.md).
$url = $config->get('LEAD_WEBHOOK');
$o = (new Oznamovac($storage, $posta->posliText(...), $config->zoznam('LEAD_EMAIL'), $url !== '' ? Oznamovac::webhook($url, $config->get('LEAD_WEBHOOK_SECRET')) : null, 5, $config->get('CRM_URL')))->spusti();
echo "Leady oznámené: {$o['oznamene']}, zlyhalo: {$o['zlyhalo']}\n";

// CRM: pripomienky ďalších krokov, ktorých čas nastal.
$p = (new Crm(new CrmStorage($storage), $storage, $config, $posta->posliText(...)))->pripomienky();
echo "Pripomienky: {$p['odoslane']}, zlyhalo: {$p['zlyhalo']}\n";
exit($r['zlyhalo'] + $o['zlyhalo'] + $p['zlyhalo'] > 0 ? 1 : 0);
