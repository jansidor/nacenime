const norm = t => String(t ?? '').trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
const round1000 = n => Math.max(0, Math.round(n / 1000) * 1000);

// Typy so zúženým rozpätím: pásmo okolo mediánu, od = (q1 + medián) / 2, do = (medián + q3) / 2.
export const TYPY_ZUZENE = ['Dom'];
// Malá a rozptýlená skupina (q3/q1 nad limitom pri menej ako MIN_POCET ponukách) sa pri zúženom type preskočí, ak je v poradí ďalšia.
export const ROZPTYL_SKUPINY = 2.0;
export const MIN_POCET_ROZPTYLENEJ = 15;
// Poistka: ak je pri zúženom type do/od aj tak nad týmto pomerom, výsledok je „málo dát“.
export const MAX_POMER = 1.8;

export function pripravCennik(data) {
  return {
    skupiny: new Map(data.cennik.map(g => [g.kluc, g])),
    lokality: new Map(Object.entries(data.lokality).map(([obec, okres]) => [norm(obec), { obec, okres }])),
    stavy: [...new Set(data.cennik.map(g => g.stav))].filter(s => s !== 'všetky'),
    typy: Object.keys(data.zlavy),
    prahy: data.prahy,
    zlavy: data.zlavy,
    nahradne: data.nahradne_okresy || {}
  };
}

const poradie = stav => {
  const sk = s => [['Predaje', 'obec', s], ['Ponuky', 'obec', s], ['Predaje', 'okres', s], ['Ponuky', 'okres', s]];
  return [...(stav ? sk(stav) : []), ...sk('všetky')];
};

const prazdny = { od: null, do: null, pocet: null, zdroj: null, uroven: null, pouzity_stav: null, veta: null, nadpis: null };
const maloDat = () => ({ stav: 'málo dát', ...prazdny, veta: 'Maklér vám povie cenu po obhliadke.', nadpis: 'Na odhad tu máme málo predajov' });
const rozptylena = g => g.q3 > ROZPTYL_SKUPINY * g.q1 && g.pocet < MIN_POCET_ROZPTYLENEJ;

function vysledok(c, g, typ, zdroj, uroven, s, vymera, urovenVystup, nahradny = null, vlastnyOkres = null) {
  const [zlavaMin, zlavaMax] = c.zlavy[typ];
  const predaj = zdroj === 'Predaje';
  const zuzeny = TYPY_ZUZENE.includes(typ);
  const dolna = zuzeny ? (g.q1 + g.median) / 2 : g.q1;
  const horna = zuzeny ? (g.median + g.q3) / 2 : g.q3;
  const od = round1000(dolna * vymera - (predaj ? 0 : zlavaMax));
  const dok = round1000(horna * vymera - (predaj ? 0 : zlavaMin));
  // Dolná hranica 0 € (malá výmera, lacný typ alebo zľava pri ponukách) by sa ukázala ako „od 0 €“; radšej málo dát.
  if (od <= 0 || (zuzeny && dok > MAX_POMER * od)) return maloDat();
  const veta = (nahradny
    ? [
        predaj ? `Približný odhad podľa ${g.pocet} predajov v susednom okrese ${nahradny}.` : `Približný odhad podľa ${g.pocet} ponúk v susednom okrese ${nahradny}, po odpočítaní bežnej zľavy pri predaji.`,
        s === 'všetky' && 'Bez rozlíšenia stavu.',
        `Pre okres ${vlastnyOkres} zatiaľ nemáme vlastné údaje.`
      ]
    : [
        predaj ? `Podľa ${g.pocet} podobných predajov v okolí.` : `Podľa ${g.pocet} aktuálnych ponúk v okolí, po odpočítaní bežnej zľavy pri predaji.`,
        s === 'všetky' && 'Bez rozlíšenia stavu.',
        uroven === 'okres' && 'Rátané z celého okresu.'
      ]).filter(Boolean).join(' ');
  return { stav: 'ok', od, do: dok, pocet: g.pocet, zdroj, uroven: urovenVystup, pouzity_stav: s, veta, nadpis: null };
}

export function odhad(c, { typ, obec, stav, vymera }, { typyBezRozpatia = [] } = {}) {
  if (typyBezRozpatia.includes(typ)) return { stav: 'maklér', ...prazdny, nadpis: 'Cenu vám povie maklér', veta: 'Pri tomto type nehnuteľnosti rozpätie neukazujeme. Maklér si ju pozrie a povie vám cenu.' };
  const lok = c.lokality.get(norm(obec));
  if (!lok) return { stav: 'mimo regiónu', ...prazdny };
  const lokalita = { obec: lok.obec, okres: 'okres ' + lok.okres };
  const zuzeny = TYPY_ZUZENE.includes(typ);
  let zaloha = null; // prvá preskočená rozptýlená skupina, ak by v poradí nebola iná
  for (const [zdroj, uroven, s] of poradie(stav)) {
    const g = c.skupiny.get([zdroj, typ, lokalita[uroven], s].join('|'));
    if (!g || g.pocet < c.prahy[zdroj.toLowerCase()]) continue;
    if (zuzeny && rozptylena(g)) { zaloha ??= [g, zdroj, uroven, s]; continue; }
    return vysledok(c, g, typ, zdroj, uroven, s, vymera, uroven);
  }
  if (zaloha) return vysledok(c, zaloha[0], typ, zaloha[1], zaloha[2], zaloha[3], vymera, zaloha[2]);
  // Okres bez vlastných dát: približný odhad podľa susedného okresu (cenník: nahradne_okresy). Vlastné dáta majú prednosť.
  const nahrada = c.nahradne[lok.okres];
  const nahradny = nahrada && nahrada.typy.includes(typ) ? nahrada.okres : null; // len typy, pre ktoré je susedný okres prijateľná náhrada
  if (nahradny) {
    let zaloha = null;
    for (const [zdroj, uroven, s] of poradie(stav)) {
      if (uroven !== 'okres') continue;
      const g = c.skupiny.get([zdroj, typ, 'okres ' + nahradny, s].join('|'));
      if (!g || g.pocet < c.prahy[zdroj.toLowerCase()]) continue;
      if (zuzeny && rozptylena(g)) { zaloha ??= [g, zdroj, s]; continue; }
      return vysledok(c, g, typ, zdroj, uroven, s, vymera, 'susedný okres', nahradny, lok.okres);
    }
    if (zaloha) return vysledok(c, zaloha[0], typ, zaloha[1], 'okres', zaloha[2], vymera, 'susedný okres', nahradny, lok.okres);
  }
  return maloDat();
}
