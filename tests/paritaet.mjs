// Paritaetstest Client-Berechnung: node tests/paritaet.mjs  (siehe tests/paritaet.php)
import { readFileSync } from 'node:fs';
import { parsen, auswerten, FormelFehler } from '../js/formel.js';
import { berechneBudget } from '../js/budget.js';

const dir = new URL('.', import.meta.url);
const t = JSON.parse(readFileSync(new URL('testfaelle.json', dir)));
const out = { formeln: [], fehler: [], budget: null, eingefroren: null };
for (const [f, vars, soll] of t.formeln) {
  const ist = auswerten(parsen(f), (n) => vars[n] ?? 0);
  out.formeln.push([f, Math.round(ist * 1e6) / 1e6, Math.abs(ist - soll) < 1e-9]);
}
for (const f of t.fehler) {
  try { parsen(f); out.fehler.push([f, false]); } catch (e) { out.fehler.push([f, e instanceof FormelFehler]); }
}

const inhalt = JSON.parse(readFileSync(new URL('../vorlagen/pbs_lagerbudget.json', dir)));
for (const p of inhalt.parameter) {
  const w = t.budget.parameter[p.key];
  if (w === undefined) continue;
  if (Array.isArray(w)) { p.prov = w[0]; p.def = w[1]; } else p.wert = w;
}
for (const g of inhalt.gruppen) for (const pos of g.positionen) {
  if (t.budget.werte[pos.key]) [pos.budget, pos.ist] = t.budget.werte[pos.key];
}
const r = berechneBudget(inhalt, t.budget.belege);
out.budget = { total: r.total, gruppen: r.gruppen, positionen: r.positionen, parameter: r.parameter, fehler: r.fehler };

// JSON wie PHP (PRESERVE_ZERO_FRACTION): ganze Zahlen mit .0
const text = JSON.stringify(out, null, 4);
console.log(text);
