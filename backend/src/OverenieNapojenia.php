<?php
declare(strict_types=1);

namespace Nacenime;

require_once __DIR__ . '/WebhookPodpis.php';

/**
 * Overenie napojenia nacenime → CRM (rozia.sk, /api/inbound/nacenime/) bez zápisu čohokoľvek do CRM.
 *
 * 1. Konfigurácia: NACENIME_LEAD_WEBHOOK (https, pri rozia s lomkou na konci), NACENIME_LEAD_WEBHOOK_SECRET (min. 32 znakov).
 * 2. Nepodpísaná sonda: prijímač ju musí odmietnuť 401. 503 = prijímač nemá tajomstvo alebo databázu, 3xx = chýba lomka, 404 = zlá adresa.
 * 3. Podpísaná sonda s ID udalosti, ktoré nie je lead (nacenime-overenie): rozia najprv overí podpis a až potom ID,
 *    takže 400 invalid_event_id = tajomstvá na oboch stranách sú rovnaké; 401 = tajomstvá sa líšia. Nič sa neuloží.
 * 4. Voliteľne skúšobný lead (len na výslovný pokyn): podpísaný lead s ID 900000000000+ a menom „TEST nacenime“, ktorý sa
 *    v CRM objaví v Oceneniach. Databázy nacenime sa nedotkne. ID je mimo rozsahu skutočných leadov, takže ich nikdy nezablokuje.
 */
final class OverenieNapojenia
{
    public const ID_SONDY = 'nacenime-overenie';
    public const TEST_ID_OD = 900_000_000_000;

    /** @var callable(string, list<string>, string): array{0: int, 1: string, 2: string} */
    private $http;

    /** @param (callable(string, list<string>, string): array{0: int, 1: string, 2: string})|null $http (url, hlavičky, telo) → [kód, telo, presmerovanie] */
    public function __construct(private Config $config, ?callable $http = null)
    {
        $this->http = $http ?? self::curl(...);
    }

    /**
     * @return list<array{0: string, 1: string}> riadky [OK|VAROVANIE|CHYBA|INFO, text]; bez osobných údajov a bez tajomstva
     */
    public function spusti(bool $testovaciLead = false, ?int $teraz = null): array
    {
        $teraz ??= time();
        $v = [];
        $url = $this->config->get('LEAD_WEBHOOK');
        $tajomstvo = $this->config->get('LEAD_WEBHOOK_SECRET');
        if ($url === '') {
            return [['CHYBA', 'NACENIME_LEAD_WEBHOOK nie je nastavené: leady do CRM nejdú vôbec']];
        }
        if (!str_starts_with($url, 'https://')) {
            return [['CHYBA', 'NACENIME_LEAD_WEBHOOK musí začínať https://']];
        }
        $v[] = ['INFO', 'adresa prijímača: ' . self::bezDotazu($url)];
        if (str_contains($url, '/api/inbound/') && !str_ends_with((string) parse_url($url, PHP_URL_PATH), '/')) {
            $v[] = ['CHYBA', 'adresa musí končiť lomkou (…/api/inbound/nacenime/), inak rozia vráti presmerovanie 308 a doručenie zlyhá'];
        }
        if (strlen($tajomstvo) < WebhookPodpis::MIN_DLZKA_TAJOMSTVA) {
            $v[] = ['CHYBA', $tajomstvo === '' ? 'NACENIME_LEAD_WEBHOOK_SECRET nie je nastavené: rozia nepodpísaný lead odmietne (401)' : 'NACENIME_LEAD_WEBHOOK_SECRET je kratšie ako 32 znakov'];
            $tajomstvo = '';
        } else {
            $v[] = ['OK', 'tajomstvo je nastavené (' . strlen($tajomstvo) . ' znakov)'];
        }

        // Sonda 1: bez podpisu
        try {
            [$kod, $telo, $kam] = ($this->http)($url, ['Content-Type: application/json', 'X-Nacenime-Event-Id: ' . self::ID_SONDY], '{}');
            $v[] = match (true) {
                $kod === 401 => ['OK', 'prijímač je dostupný a nepodpísanú požiadavku odmietol (401)'],
                $kod === 503 => ['CHYBA', 'prijímač vrátil 503: na strane CRM chýba NACENIME_WEBHOOK_SECRET (aspoň 32 znakov) alebo prístup do databázy'],
                $kod >= 300 && $kod < 400 => ['CHYBA', "prijímač presmeroval ($kod" . ($kam !== '' ? ' na ' . self::bezDotazu($kam) : '') . '); webhook presmerovanie nenasleduje, oprav adresu'],
                $kod === 404 || $kod === 405 => ['CHYBA', "prijímač na tejto adrese neexistuje ($kod)"],
                $kod >= 200 && $kod < 300 => ['VAROVANIE', "prijímač prijal nepodpísanú požiadavku ($kod): nekontroluje podpis?"],
                $kod === 0 => ['CHYBA', 'prijímač je nedostupný: ' . ($telo !== '' ? $telo : 'bez odpovede')],
                default => ['CHYBA', "nečakaná odpoveď prijímača ($kod)"],
            };
        } catch (\Throwable $e) {
            $v[] = ['CHYBA', 'sonda bez podpisu zlyhala: ' . $e->getMessage()];
        }

        if ($tajomstvo === '') {
            return $v;
        }
        // Sonda 2: podpísaná, ID udalosti nie je lead → rozia po overení podpisu odpovie 400 invalid_event_id a nič neuloží
        $telo = '{"zdroj":"nacenime.sk","overenie":true}';
        try {
            [$kod, $odpoved] = ($this->http)($url, WebhookPodpis::hlavicky($telo, $tajomstvo, self::ID_SONDY, $teraz), $telo);
            $v[] = match (true) {
                $kod === 400 && str_contains($odpoved, 'invalid_event_id') => ['OK', 'podpis sedí: tajomstvá v nacenime a v CRM sú rovnaké'],
                $kod === 401 => ['CHYBA', 'podpis nesedí: NACENIME_LEAD_WEBHOOK_SECRET (nacenime) a NACENIME_WEBHOOK_SECRET (CRM) sa líšia, alebo nesedia hodiny servera'],
                $kod >= 200 && $kod < 300 => ['VAROVANIE', "prijímač prijal sondu ($kod), hoci nie je lead"],
                default => ['CHYBA', "podpísaná sonda: nečakaná odpoveď ($kod)"],
            };
        } catch (\Throwable $e) {
            $v[] = ['CHYBA', 'podpísaná sonda zlyhala: ' . $e->getMessage()];
        }

        if ($testovaciLead) {
            $v[] = $this->testovaciLead($url, $tajomstvo, $teraz);
        }
        return $v;
    }

    /** Dáta skúšobného leadu v rovnakom tvare ako Oznamovac::data(). @return array<string, mixed> */
    public static function dataTestu(int $teraz): array
    {
        return [
            'zdroj' => 'nacenime.sk', 'id' => self::TEST_ID_OD + ($teraz % 100_000_000), 'vytvorene' => gmdate('c', $teraz),
            'odhad_id' => null,
            'ziadost' => 'telefonat', 'meno' => 'TEST nacenime – zmazať', 'telefon' => '+421 900 000 000', 'email' => null,
            'typ' => 'Byt', 'vymera' => 66, 'stav' => 'Pôvodný', 'adresa' => 'Skúšobná 1', 'psc' => '034 01', 'obec' => 'Ružomberok',
            'cena_od' => 100000, 'cena_do' => 110000, 'vysledok' => 'ok', 'dovod' => 'Len zisťujem', 'predstava_ceny' => null, 'dom_popis' => null,
        ];
    }

    /** @return array{0: string, 1: string} */
    private function testovaciLead(string $url, string $tajomstvo, int $teraz): array
    {
        $d = self::dataTestu($teraz);
        $telo = (string) json_encode($d, JSON_UNESCAPED_UNICODE);
        try {
            [$kod, $odpoved] = ($this->http)($url, WebhookPodpis::hlavicky($telo, $tajomstvo, WebhookPodpis::idUdalosti((int) $d['id']), $teraz), $telo);
        } catch (\Throwable $e) {
            return ['CHYBA', 'skúšobný lead sa nepodarilo odoslať: ' . $e->getMessage()];
        }
        $stav = json_decode($odpoved, true)['status'] ?? '';
        if ($kod >= 200 && $kod < 300 && $stav === 'processed') {
            return ['OK', "skúšobný lead #{$d['id']} je v CRM (Ocenenia, meno „{$d['meno']}“); po kontrole ho tam zmažte"];
        }
        if ($kod >= 200 && $kod < 300) {
            return ['CHYBA', "CRM lead prijalo, ale spracovanie skončilo stavom „{$stav}“ (inbound_events.error v CRM)"];
        }
        return ['CHYBA', "skúšobný lead: CRM vrátilo $kod"];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private static function curl(string $url, array $hlavicky, string $telo): array
    {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $telo, CURLOPT_HTTPHEADER => $hlavicky,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $odpoved = curl_exec($c);
        $kod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $kam = (string) curl_getinfo($c, CURLINFO_REDIRECT_URL);
        $chyba = curl_error($c);
        curl_close($c);
        return [$kod, $odpoved === false ? $chyba : mb_substr((string) $odpoved, 0, 2000), $kam];
    }

    private static function bezDotazu(string $url): string
    {
        return preg_replace('/[?#].*$/', '', $url) ?? $url;
    }

    /** @param list<array{0: string, 1: string}> $v */
    public static function text(array $v): string
    {
        return implode('', array_map(fn($r) => str_pad($r[0], 10) . $r[1] . "\n", $v));
    }

    /** @param list<array{0: string, 1: string}> $v */
    public static function ok(array $v): bool
    {
        return !in_array('CHYBA', array_column($v, 0), true);
    }
}
