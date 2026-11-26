// Budgetberechnung - identisch zu includes/budget_logik.php:budget_berechnen().
// Aenderungen IMMER in beiden Dateien nachziehen.

import { parsen, auswerten, rund, FormelFehler } from './formel.js';

const zahl = (v) => (v === null || v === undefined || v === '' || isNaN(Number(v)) ? 0 : Number(v));

export function berechneBudget(inhalt, belegSummen = {}) {
  const params = {};
  (inhalt.parameter || []).forEach((p) => { params[p.key] = p; });
  const positionen = {};
  const gruppen = {};
  (inhalt.gruppen || []).forEach((g) => {
    gruppen[g.key] = g;
    (g.positionen || []).forEach((p) => { positionen[p.key] = p; });
  });
  const eingefroren = !!inhalt.eingefroren;
  const memo = { budget: {}, ist: {} };
  const laufend = { budget: {}, ist: {} };
  const quellen = { budget: {}, ist: {} };
  const fehler = {};

  function wert(name, spalte) {
    if (name in memo[spalte]) return memo[spalte][name];
    if (laufend[spalte][name]) throw new FormelFehler(`Zirkelbezug bei '${name}'`);
    laufend[spalte][name] = true;
    let r = 0;
    try {
      const formel = (f) => auswerten(parsen(f), (n) => wert(n, spalte));
      if (params[name]) {
        const p = params[name];
        if (p.formel) r = formel(p.formel);
        else if (p.paar) r = zahl(spalte === 'budget' ? p.prov : p.def);
        else r = zahl(p.wert);
      } else if (positionen[name]) {
        const pos = positionen[name];
        const f = (pos.formel || '').trim();
        if (spalte === 'budget') {
          if (eingefroren) { quellen.budget[name] = 'eingefroren'; r = zahl(pos.budget_fix); }
          else if (f && !pos.budget_manuell) {
            quellen.budget[name] = 'formel';
            try { r = formel(f); } catch (e) { if (!(e instanceof FormelFehler)) throw e; fehler[name] = e.message; r = 0; }
          } else { quellen.budget[name] = 'manuell'; r = zahl(pos.budget); }
        } else if (f && pos.formel_ist && !pos.ist_manuell) {
          quellen.ist[name] = 'formel';
          try { r = formel(f); } catch (e) { if (!(e instanceof FormelFehler)) throw e; fehler[name] = e.message; r = 0; }
        } else if (pos.ist !== null && pos.ist !== undefined && pos.ist !== '') {
          quellen.ist[name] = 'manuell'; r = zahl(pos.ist);
        } else {
          quellen.ist[name] = 'belege'; r = zahl(belegSummen[name]);
        }
        r = rund(r, 2);
      } else if (name.startsWith('gruppe_') && gruppen[name.slice(7)]) {
        r = 0;
        for (const p of gruppen[name.slice(7)].positionen || []) r += wert(p.key, spalte);
      } else if (name === 'lagerausgaben' || name === 'ausgaben' || name === 'einnahmen') {
        r = 0;
        for (const g of Object.values(gruppen)) {
          const typ = g.typ || 'ausgaben';
          if (name === 'einnahmen' && typ !== 'einnahmen') continue;
          if (name !== 'einnahmen' && typ !== 'ausgaben') continue;
          if (name === 'lagerausgaben' && g.zuschlag) continue;
          r += wert('gruppe_' + g.key, spalte);
        }
      } else {
        throw new FormelFehler(`Unbekannter Name '${name}'`);
      }
    } finally {
      delete laufend[spalte][name];
    }
    memo[spalte][name] = rund(r, 2);
    return memo[spalte][name];
  }

  const sicher = (n, s) => {
    try { return wert(n, s); } catch (e) { if (!(e instanceof FormelFehler)) throw e; fehler[n] = e.message; return 0; }
  };

  const erg = { parameter: {}, positionen: {}, gruppen: {}, total: {}, fehler };
  for (const k of Object.keys(params)) erg.parameter[k] = { budget: sicher(k, 'budget'), ist: sicher(k, 'ist') };
  for (const k of Object.keys(positionen)) {
    const b = sicher(k, 'budget');
    const i = sicher(k, 'ist');
    erg.positionen[k] = {
      budget: b, ist: i,
      budget_quelle: quellen.budget[k] || 'manuell',
      ist_quelle: quellen.ist[k] || 'manuell',
      belege: zahl(belegSummen[k]),
    };
  }
  for (const k of Object.keys(gruppen)) erg.gruppen[k] = { budget: sicher('gruppe_' + k, 'budget'), ist: sicher('gruppe_' + k, 'ist') };
  for (const s of ['budget', 'ist']) {
    const aus = sicher('ausgaben', s);
    const ein = sicher('einnahmen', s);
    erg.total[s] = { lagerausgaben: sicher('lagerausgaben', s), ausgaben: aus, einnahmen: ein, saldo: rund(ein - aus, 2) };
  }
  return erg;
}

// --------------------------------------------------------------- Formatierung
export function chf(x, mitNull = true) {
  const v = Number(x) || 0;
  if (!mitNull && Math.abs(v) < 0.005) return '–';
  const s = Math.abs(v).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, "'");
  return (v < 0 ? '-' : '') + s;
}

export function zahlText(x) {
  if (x === null || x === undefined || x === '') return '';
  const v = Number(x);
  return Number.isInteger(v) ? String(v) : String(rund(v, 2));
}

/** Eingabe "1'234.50" / "1234,5" -> Zahl oder null */
export function zahlLesen(s) {
  if (s === null || s === undefined) return null;
  const t = String(s).replace(/['’\s]/g, '').replace(',', '.');
  if (t === '') return null;
  const v = Number(t);
  return isNaN(v) ? NaN : v;
}

export function schluessel(label, vorhanden) {
  let base = label.toLowerCase()
    .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
    .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40) || 'position';
  if (/^[0-9]/.test(base)) base = 'p_' + base;
  if (['lagerausgaben', 'ausgaben', 'einnahmen'].includes(base) || base.startsWith('gruppe_')) base = 'p_' + base;
  let k = base;
  let i = 2;
  while (vorhanden.has(k)) k = `${base}_${i++}`;
  return k;
}
