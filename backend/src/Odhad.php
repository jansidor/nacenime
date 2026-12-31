<?php
declare(strict_types=1);

namespace Nacenime;

/**
 * Výpočet odhadu ceny. Port z design_handoff_nacenime/reference/odhad.js,
 * výsledky musia byť rovnaké (pozri backend/tests).
 */
final class Odhad
{
    /**
     * Typy so zúženým rozpätím: pásmo okolo mediánu, od = (q1 + medián) / 2, do = (medián + q3) / 2.
     * Pri domoch sú v cenníku len ponuky a cena za m² sa medzi nimi veľmi líši, celé q1–q3 je príliš široké.
     */
    public const TYPY_ZUZENE = ['Dom'];
    /** Malá a rozptýlená skupina (q3/q1 nad limitom pri menej ako MIN_POCET ponukách) sa pri zúženom type preskočí, ak je v poradí ďalšia. */
    public const ROZPTYL_SKUPINY = 2.0;
    public const MIN_POCET_ROZPTYLENEJ = 15;
    /** Poistka: ak je pri zúženom type do/od aj tak nad týmto pomerom, výsledok je „málo dát“. */
    public const MAX_POMER = 1.8;

    /** @var array<string, array<string, mixed>> */
    private array $skupiny = [];
    /** @var array<string, array{obec: string, okres: string}> */
    private array $lokality = [];
    /** @var array<string, int|float> */
    private array $prahy;
    /** @var array<string, array{0: int|float, 1: int|float}> */
    private array $zlavy;
    /** @var array<string, array{okres: string, typy: list<string>}> okres bez vlastných dát => susedný okres a typy, pre ktoré sa približný odhad smie počítať */
    private array $nahradne;

    /** @param array<string, mixed> $data obsah nacenime-cennik.json */
    public function __construct(array $data)
    {
        foreach ($data['cennik'] as $g) {
            $this->skupiny[$g['kluc']] = $g;
        }
        foreach ($data['lokality'] as $obec => $okres) {
            $this->lokality[self::norm((string) $obec)] = ['obec' => (string) $obec, 'okres' => (string) $okres];
        }
        $this->prahy = $data['prahy'];
        $this->zlavy = $data['zlavy'];
        $this->nahradne = $data['nahradne_okresy'] ?? [];
    }

    public static function zo_suboru(string $cesta): self
    {
        $json = file_get_contents($cesta);
        if ($json === false) {
            throw new \RuntimeException("Cenník sa nedá načítať: $cesta");
        }
        return new self(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    /** Nájde obec bez ohľadu na diakritiku a veľkosť písmen. @return array{obec: string, okres: string}|null */
    public function najdiObec(string $obec): ?array
    {
        return $this->lokality[self::norm($obec)] ?? null;
    }

    /** @return list<string> */
    public function typy(): array
    {
        return array_keys($this->zlavy);
    }

    /** Stavy bez zástupného „všetky“. @return list<string> */
    public function stavy(): array
    {
        $s = array_unique(array_column($this->skupiny, 'stav'));
        return array_values(array_filter($s, fn($x) => $x !== 'všetky'));
    }

    /** Malé písmená bez diakritiky a okrajových medzier. */
    public static function norm(?string $t): string
    {
        static $mapa = [
            'á' => 'a', 'ä' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i',
            'ĺ' => 'l', 'ľ' => 'l', 'ň' => 'n', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ŕ' => 'r',
            'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u', 'ý' => 'y', 'ž' => 'z',
        ];
        $t = mb_strtolower(trim($t ?? ''), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $t = \Normalizer::normalize($t, \Normalizer::FORM_D) ?: $t;
        }
        // Rozložené znaky (základ + kombinujúci znak) aj bez intl; potom zloženia podľa tabuľky.
        return strtr(preg_replace('/\p{Mn}/u', '', $t) ?? $t, $mapa);
    }

    /** Zaokrúhlenie na tisíce, nie pod nulu (rovnako ako Math.round v JS). */
    private static function round1000(float $n): int
    {
        return (int) max(0, floor($n / 1000 + 0.5) * 1000);
    }

    /**
     * @param array{typ: string, obec: string, stav?: ?string, vymera: int|float} $v
     * @param list<string> $typyBezRozpatia
     * @return array<string, mixed>
     */
    public function odhad(array $v, array $typyBezRozpatia = []): array
    {
        $typ = $v['typ'];
        $stav = $v['stav'] ?? null;
        $vymera = $v['vymera'];
        $prazdny = ['od' => null, 'do' => null, 'pocet' => null, 'zdroj' => null, 'uroven' => null,
            'pouzity_stav' => null, 'veta' => null, 'nadpis' => null];

        if (in_array($typ, $typyBezRozpatia, true)) {
            return ['stav' => 'maklér'] + array_merge($prazdny, [
                'nadpis' => 'Cenu vám povie maklér',
                'veta' => 'Pri tomto type nehnuteľnosti rozpätie neukazujeme. Maklér si ju pozrie a povie vám cenu.',
            ]);
        }
        $lok = $this->lokality[self::norm($v['obec'])] ?? null;
        if ($lok === null || !isset($this->zlavy[$typ])) {
            return ['stav' => 'mimo regiónu'] + $prazdny;
        }
        $lokalita = ['obec' => $lok['obec'], 'okres' => 'okres ' . $lok['okres']];

        $zuzeny = in_array($typ, self::TYPY_ZUZENE, true);
        $zaloha = null; // prvá preskočená rozptýlená skupina, ak by v poradí nebola iná
        foreach ($this->poradie($stav) as [$zdroj, $uroven, $s]) {
            $g = $this->skupiny[implode('|', [$zdroj, $typ, $lokalita[$uroven], $s])] ?? null;
            if ($g === null || $g['pocet'] < $this->prahy[strtolower($zdroj)]) {
                continue;
            }
            if ($zuzeny && self::rozptylena($g)) {
                $zaloha ??= [$g, $zdroj, $uroven, $s];
                continue;
            }
            return $this->vysledok($g, $typ, $zdroj, $uroven, $s, $vymera, $uroven);
        }
        if ($zaloha !== null) {
            return $this->vysledok($zaloha[0], $typ, $zaloha[1], $zaloha[2], $zaloha[3], $vymera, $zaloha[2]);
        }
        // Okres bez vlastných dát: približný odhad podľa susedného okresu (cenník: nahradne_okresy). Vlastné dáta majú prednosť.
        $nahrada = $this->nahradne[$lok['okres']] ?? null;
        $nahradny = $nahrada !== null && in_array($typ, $nahrada['typy'], true) ? $nahrada['okres'] : null; // len typy, pre ktoré je susedný okres prijateľná náhrada
        if ($nahradny !== null) {
            $zaloha = null;
            foreach ($this->poradie($stav) as [$zdroj, $uroven, $s]) {
                if ($uroven !== 'okres') {
                    continue;
                }
                $g = $this->skupiny[implode('|', [$zdroj, $typ, 'okres ' . $nahradny, $s])] ?? null;
                if ($g === null || $g['pocet'] < $this->prahy[strtolower($zdroj)]) {
                    continue;
                }
                if ($zuzeny && self::rozptylena($g)) {
                    $zaloha ??= [$g, $zdroj, $s];
                    continue;
                }
                return $this->vysledok($g, $typ, $zdroj, $uroven, $s, $vymera, 'susedný okres', $nahradny, $lok['okres']);
            }
            if ($zaloha !== null) {
                return $this->vysledok($zaloha[0], $typ, $zaloha[1], 'okres', $zaloha[2], $vymera, 'susedný okres', $nahradny, $lok['okres']);
            }
        }
        return self::maloDat();
    }

    private static function maloDat(): array
    {
        $prazdny = ['od' => null, 'do' => null, 'pocet' => null, 'zdroj' => null, 'uroven' => null,
            'pouzity_stav' => null, 'veta' => null, 'nadpis' => null];
        return ['stav' => 'málo dát'] + array_merge($prazdny, [
            'veta' => 'Maklér vám povie cenu po obhliadke.',
            'nadpis' => 'Na odhad tu máme málo predajov',
        ]);
    }

    /** @param array<string, mixed> $g */
    private static function rozptylena(array $g): bool
    {
        return $g['q3'] > self::ROZPTYL_SKUPINY * $g['q1'] && $g['pocet'] < self::MIN_POCET_ROZPTYLENEJ;
    }

    /**
     * Rozpätie zo skupiny cenníka. $nahradny/$vlastnyOkres sú vyplnené len pri odhade podľa susedného okresu.
     * @param array<string, mixed> $g
     * @return array<string, mixed>
     */
    private function vysledok(array $g, string $typ, string $zdroj, string $uroven, string $s, int|float $vymera,
        string $urovenVystup, ?string $nahradny = null, ?string $vlastnyOkres = null): array
    {
        [$zlavaMin, $zlavaMax] = $this->zlavy[$typ];
        $predaj = $zdroj === 'Predaje';
        $zuzeny = in_array($typ, self::TYPY_ZUZENE, true);
        $dolna = $zuzeny ? ($g['q1'] + $g['median']) / 2 : $g['q1'];
        $horna = $zuzeny ? ($g['median'] + $g['q3']) / 2 : $g['q3'];
        $od = self::round1000($dolna * $vymera - ($predaj ? 0 : $zlavaMax));
        $do = self::round1000($horna * $vymera - ($predaj ? 0 : $zlavaMin));
        // Dolná hranica 0 € (malá výmera, lacný typ alebo zľava pri ponukách) by sa ukázala ako „od 0 €“; radšej málo dát.
        if ($od <= 0 || ($zuzeny && $do > self::MAX_POMER * $od)) {
            return self::maloDat();
        }
        if ($nahradny !== null) {
            $veta = implode(' ', array_filter([
                $predaj
                    ? "Približný odhad podľa {$g['pocet']} predajov v susednom okrese {$nahradny}."
                    : "Približný odhad podľa {$g['pocet']} ponúk v susednom okrese {$nahradny}, po odpočítaní bežnej zľavy pri predaji.",
                $s === 'všetky' ? 'Bez rozlíšenia stavu.' : null,
                "Pre okres {$vlastnyOkres} zatiaľ nemáme vlastné údaje.",
            ]));
        } else {
            $veta = implode(' ', array_filter([
                $predaj
                    ? "Podľa {$g['pocet']} podobných predajov v okolí."
                    : "Podľa {$g['pocet']} aktuálnych ponúk v okolí, po odpočítaní bežnej zľavy pri predaji.",
                $s === 'všetky' ? 'Bez rozlíšenia stavu.' : null,
                $uroven === 'okres' ? 'Rátané z celého okresu.' : null,
            ]));
        }
        return [
            'stav' => 'ok', 'od' => $od, 'do' => $do,
            'pocet' => $g['pocet'], 'zdroj' => $zdroj, 'uroven' => $urovenVystup,
            'pouzity_stav' => $s, 'veta' => $veta, 'nadpis' => null,
        ];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function poradie(?string $stav): array
    {
        $sk = fn(string $s): array => [['Predaje', 'obec', $s], ['Ponuky', 'obec', $s], ['Predaje', 'okres', $s], ['Ponuky', 'okres', $s]];
        return [...($stav !== null && $stav !== '' ? $sk($stav) : []), ...$sk('všetky')];
    }
}
