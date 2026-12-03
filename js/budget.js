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

// ------------------------------------------------------- Personenkategorien
// Identisch zu includes/budget_logik.php:personen_normalisieren() / personen_pruefen().
// Rollen: person (Kategorie, tn fix), js (J+S, nicht im Total), total, beitrag (fuer=Kategorie), beitraege.
export function personenNormalisieren(inhalt) {
  let params = [...(inhalt.parameter || [])].map((p) => ({ ...p }));
  const gruppen = inhalt.gruppen || [];
  const hatRollen = params.some((p) => p.rolle);

  if (!hatRollen) {
    const altKeys = new Set(params.map((p) => p.key || ''));
    for (const p of params) {
      const k = p.key || '';
      let m;
      if (k === 'tn' || k === 'leitung') { p.rolle = 'person'; p.label = String(p.label ?? k).replace(/^Anzahl +/, ''); }
      else if (k === 'js') p.rolle = 'js';
      else if (k === 'personen') p.rolle = 'total';
      else if ((m = /^beitrag_(tn|leitung)$/.exec(k))) { p.rolle = 'beitrag'; p.fuer = m[1]; }
    }
    for (const p of params) if (p.rolle === 'person' && !altKeys.has('beitrag_' + p.key)) p.kein_beitrag = true;
  }
  // Bisherige Standardformel der Lagerbeitraege spaeter durch das neue Total ersetzen
  const ersetzen = [];
  if (!hatRollen) {
    const alt = ['beitrag_tn*tn+beitrag_leitung*leitung', 'beitrag_tn*tn'];
    for (const g of gruppen) {
      for (const pos of g.positionen || []) {
        if (alt.includes(String(pos.formel ?? '').replace(/\s+/g, ''))) ersetzen.push(pos);
      }
    }
  }

  const belegt = new Set(params.map((p) => p.key || ''));
  gruppen.forEach((g) => (g.positionen || []).forEach((pos) => belegt.add(pos.key || '')));
  const frei = (basis) => {
    let k = basis;
    for (let i = 2; belegt.has(k); i++) k = `${basis}_${i}`;
    belegt.add(k);
    return k;
  };

  let personen = [];
  let js = null;
  let total = null;
  let beitraegeTotal = null;
  const beitrag = {};
  const uebrige = [];
  for (const p of params) {
    let rolle = p.key === 'tn' ? 'person' : String(p.rolle ?? '');
    if (rolle === 'js' && js !== null) rolle = 'person';
    if (rolle === 'person') personen.push(p);
    else if (rolle === 'js') js = p;
    else if (rolle === 'total' && total === null) total = p;
    else if (rolle === 'beitraege' && beitraegeTotal === null) beitraegeTotal = p;
    else if (rolle === 'beitrag') { const f = String(p.fuer ?? ''); if (!(f in beitrag)) beitrag[f] = p; }
    else if (rolle === '') uebrige.push(p);
  }
  if (!personen.some((p) => p.key === 'tn')) {
    belegt.add('tn');
    personen = [{ key: 'tn', label: 'Teilnehmende (TN)' }, ...personen];
  }
  js ??= { key: frei('js'), label: 'J+S-angemeldete Personen' };
  total ??= { key: frei('personen'), label: 'Total Personen' };
  beitraegeTotal ??= { key: frei('beitraege'), label: 'Total Lagerbeiträge' };

  const paar = (p, rolle) => {
    const n = { key: p.key, label: p.label ?? p.key, paar: true, prov: p.prov ?? null, def: p.def ?? null, rolle };
    if (rolle === 'person' && p.kein_beitrag) n.kein_beitrag = true;
    return n;
  };
  const outPersonen = [];
  const outBeitrag = [];
  const summe = [];
  const produkte = [];
  for (const p of personen) {
    const n = paar(p, 'person');
    outPersonen.push(n);
    summe.push(n.key);
    if (n.kein_beitrag) continue;
    const b = beitrag[n.key] ?? { key: frei('beitrag_' + n.key), wert: null };
    outBeitrag.push({ key: b.key, label: 'Lagerbeitrag ' + n.label, einheit: 'CHF', wert: b.wert ?? null, rolle: 'beitrag', fuer: n.key });
    produkte.push(`${b.key} * ${n.key}`);
  }
  const outTotal = { key: total.key, label: total.label ?? 'Total Personen', paar: true, formel: summe.join(' + '), rolle: 'total' };
  const outBeitraege = { key: beitraegeTotal.key, label: beitraegeTotal.label ?? 'Total Lagerbeiträge', einheit: 'CHF', paar: true, formel: produkte.length ? produkte.join(' + ') : '0', rolle: 'beitraege' };

  for (const pos of ersetzen) pos.formel = outBeitraege.key;
  inhalt.parameter = [...outPersonen, outTotal, paar(js, 'js'), ...outBeitrag, outBeitraege, ...uebrige];
  inhalt.gruppen = gruppen;
  return inhalt;
}

/** J+S darf nicht groesser als Total Personen sein. Liefert { prov?: text, def?: text }. */
export function personenPruefen(inhalt) {
  const summe = { prov: 0, def: 0 };
  const js = { prov: 0, def: 0 };
  for (const p of inhalt.parameter || []) {
    if (p.rolle !== 'person' && p.rolle !== 'js') continue;
    for (const s of ['prov', 'def']) {
      if (p.rolle === 'person') summe[s] += zahl(p[s]); else js[s] += zahl(p[s]);
    }
  }
  const fehler = {};
  for (const [s, titel] of [['prov', 'provisorisch'], ['def', 'definitiv']]) {
    if (js[s] > summe[s] + 1e-9) {
      fehler[s] = `J+S-angemeldete Personen (${titel}: ${zahlText(js[s])}) dürfen nicht mehr sein als Total Personen (${zahlText(summe[s])})`;
    }
  }
  return fehler;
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
