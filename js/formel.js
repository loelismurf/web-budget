// Formelsprache fuer Budgetpositionen - identisch zu includes/formel.php.
// Aenderungen IMMER in beiden Dateien nachziehen (tests/ vergleichen beide).

export class FormelFehler extends Error {}

const FUNKTIONEN = ['mround', 'round', 'min', 'max', 'sum', 'abs', 'ceil', 'floor'];

function tokens(q) {
  const t = [];
  let i = 0;
  while (i < q.length) {
    const c = q[i];
    if (/\s/.test(c)) { i++; continue; }
    if (/[0-9]/.test(c) || (c === '.' && /[0-9]/.test(q[i + 1] || ''))) {
      let j = i;
      while (j < q.length && /[0-9.]/.test(q[j])) j++;
      t.push(['zahl', parseFloat(q.slice(i, j))]);
      i = j;
      continue;
    }
    if (/[A-Za-z_]/.test(c)) {
      let j = i;
      while (j < q.length && /[A-Za-z0-9_]/.test(q[j])) j++;
      t.push(['name', q.slice(i, j).toLowerCase()]);
      i = j;
      continue;
    }
    if ('+-*/(),'.includes(c)) { t.push(['op', c]); i++; continue; }
    throw new FormelFehler(`Unerwartetes Zeichen '${c}'`);
  }
  return t;
}

const cache = new Map();

export function parsen(q) {
  if (cache.has(q)) return cache.get(q);
  const t = tokens(q);
  const p = { i: 0 };
  const ast = ausdruck(t, p);
  if (p.i < t.length) throw new FormelFehler('Unerwartetes Ende der Formel');
  cache.set(q, ast);
  return ast;
}

const istOp = (t, p, op) => t[p.i] && t[p.i][0] === 'op' && t[p.i][1] === op;

function ausdruck(t, p) {
  let l = term(t, p);
  while (istOp(t, p, '+') || istOp(t, p, '-')) { const op = t[p.i++][1]; l = ['bin', op, l, term(t, p)]; }
  return l;
}
function term(t, p) {
  let l = faktor(t, p);
  while (istOp(t, p, '*') || istOp(t, p, '/')) { const op = t[p.i++][1]; l = ['bin', op, l, faktor(t, p)]; }
  return l;
}
function faktor(t, p) {
  const x = t[p.i];
  if (!x) throw new FormelFehler('Formel unvollständig');
  if (x[0] === 'op' && (x[1] === '-' || x[1] === '+')) { p.i++; const inner = faktor(t, p); return x[1] === '-' ? ['neg', inner] : inner; }
  if (x[0] === 'zahl') { p.i++; return ['zahl', x[1]]; }
  if (x[0] === 'op' && x[1] === '(') {
    p.i++;
    const inner = ausdruck(t, p);
    if (!istOp(t, p, ')')) throw new FormelFehler("')' fehlt");
    p.i++;
    return inner;
  }
  if (x[0] === 'name') {
    p.i++;
    if (istOp(t, p, '(')) {
      p.i++;
      const args = [];
      if (!istOp(t, p, ')')) {
        args.push(ausdruck(t, p));
        while (istOp(t, p, ',')) { p.i++; args.push(ausdruck(t, p)); }
      }
      if (!istOp(t, p, ')')) throw new FormelFehler("')' fehlt nach Funktionsargumenten");
      p.i++;
      if (!FUNKTIONEN.includes(x[1])) throw new FormelFehler(`Unbekannte Funktion '${x[1]}'`);
      return ['fn', x[1], args];
    }
    return ['var', x[1]];
  }
  throw new FormelFehler(`Unerwartetes Zeichen '${x[1]}'`);
}

export function rund(x, stellen = 2) {
  const f = 10 ** stellen;
  const s = x < 0 ? -1 : 1;
  return s * Math.floor(Math.abs(x) * f + 0.5 + 1e-9) / f;
}

export function mround(x, schritt) {
  if (schritt === 0) return 0;
  const s = x < 0 ? -1 : 1;
  return rund(s * Math.floor(Math.abs(x) / Math.abs(schritt) + 0.5 + 1e-9) * Math.abs(schritt), 6);
}

export function auswerten(ast, aufloesen) {
  switch (ast[0]) {
    case 'zahl': return ast[1];
    case 'var': return aufloesen(ast[1]);
    case 'neg': return -auswerten(ast[1], aufloesen);
    case 'bin': {
      const a = auswerten(ast[2], aufloesen);
      const b = auswerten(ast[3], aufloesen);
      switch (ast[1]) {
        case '+': return a + b;
        case '-': return a - b;
        case '*': return a * b;
        case '/': return b === 0 ? 0 : a / b;
      }
      break;
    }
    case 'fn': {
      const a = ast[2].map((x) => auswerten(x, aufloesen));
      switch (ast[1]) {
        case 'mround': return mround(a[0] ?? 0, a[1] ?? 0.05);
        case 'round': return rund(a[0] ?? 0, Math.trunc(a[1] ?? 0));
        case 'min': return a.length ? Math.min(...a) : 0;
        case 'max': return a.length ? Math.max(...a) : 0;
        case 'sum': return a.reduce((s, v) => s + v, 0);
        case 'abs': return Math.abs(a[0] ?? 0);
        case 'ceil': return Math.ceil(a[0] ?? 0);
        case 'floor': return Math.floor(a[0] ?? 0);
      }
      throw new FormelFehler(`Unbekannte Funktion '${ast[1]}'`);
    }
  }
  throw new FormelFehler('Ungültige Formel');
}
