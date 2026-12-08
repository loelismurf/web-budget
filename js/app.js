import { berechneBudget, personenNormalisieren, personenPruefen, chf, zahlText, zahlLesen, schluessel } from './budget.js';
import { parsen, auswerten } from './formel.js';

// ======================================================================= Zustand
const S = {
  me: null,
  csrf: '',
  budget: null,      // Serverstand
  entwurf: null,     // bearbeiteter Inhalt
  meta: null,        // bearbeitete Metadaten
  dirty: false,
  rechte: null,
  belege: [],
  belegSummen: {},
  verlauf: [],
  belegEntwuerfe: [],
  speichert: false,
};

const app = document.getElementById('app');
const STATUS_TEXT = { budget: 'Budget', abrechnung: 'Abrechnung', abgeschlossen: 'Abgeschlossen' };

// ======================================================================= Helfer
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];

function toast(text, art = '', dauer = 4200) {
  const el = document.createElement('div');
  el.className = 'toast ' + art;
  el.textContent = text;
  $('#toasts').appendChild(el);
  setTimeout(() => el.remove(), dauer);
}

async function api(url, opt = {}) {
  const headers = { 'X-CSRF-Token': S.csrf, Accept: 'application/json' };
  let body;
  if (opt.form) body = opt.form;
  else if (opt.body !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(opt.body); }
  const r = await fetch(url, { method: opt.method || (body ? 'POST' : 'GET'), headers, body, credentials: 'same-origin' });
  let j = null;
  try { j = await r.json(); } catch { /* keine JSON-Antwort */ }
  if (!r.ok) {
    if (r.status === 401 && !url.includes('aktion=login')) { S.me = { ...S.me, user: null }; location.hash = '#/login'; }
    if (j?.csrf) { await ladeMe(); } // neues CSRF-Token holen, naechster Versuch klappt
    const e = new Error(j?.fehler || `Fehler ${r.status}`);
    e.status = r.status;
    e.daten = j;
    throw e;
  }
  return j;
}

function datum(d) {
  if (!d) return '';
  const [y, m, t] = d.slice(0, 10).split('-');
  return `${t}.${m}.${y}`;
}
function zeit(dt) {
  if (!dt) return '';
  const d = new Date(dt.replace(' ', 'T') + 'Z');
  return d.toLocaleString('de-CH', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function zeitraum(b) {
  if (!b.datum_von) return '';
  return datum(b.datum_von) + (b.datum_bis && b.datum_bis !== b.datum_von ? ' – ' + datum(b.datum_bis) : '');
}
const klon = (o) => JSON.parse(JSON.stringify(o));
const istAdmin = () => !!S.me?.user?.admin;
const ncVerbunden = () => !!S.me?.nextcloud?.verbunden;
const kurzName = () => (S.me?.user?.name || '').replace(/\s*\(.*\)\s*$/, '');

function spinnerBtn(btn, an) {
  if (!btn) return;
  if (an) { btn.dataset.text = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> ' + btn.dataset.text; }
  else { btn.disabled = false; if (btn.dataset.text) btn.innerHTML = btn.dataset.text; }
}

function exportToast(exp) {
  if (!exp) return;
  if (exp.status === 'ok') toast('✓ ' + exp.meldung, 'ok');
  else toast(exp.meldung, 'fehler', 7000);
}

// ---------------------------------------------------------------- Modal
function modal({ titel, inhalt, breit = false, knoepfe = [] }) {
  const hg = document.createElement('div');
  hg.className = 'modal-hg';
  hg.innerHTML = `<div class="modal ${breit ? 'breit' : ''}" role="dialog" aria-modal="true">
    <div class="m-kopf"><h2>${esc(titel)}</h2><button class="mini" data-x aria-label="Schliessen">×</button></div>
    <div class="m-inhalt">${inhalt}</div>
    ${knoepfe.length ? `<div class="m-fuss">${knoepfe.map((k, i) => `<button class="btn ${k.klasse || ''}" data-k="${i}">${k.text}</button>`).join('')}</div>` : ''}
  </div>`;
  document.body.appendChild(hg);
  let aufloesen;
  const versprechen = new Promise((r) => { aufloesen = r; });
  const schliessen = (wert = null) => { hg.remove(); document.removeEventListener('keydown', esc_); aufloesen(wert); };
  const esc_ = (e) => { if (e.key === 'Escape') schliessen(null); };
  document.addEventListener('keydown', esc_);
  hg.addEventListener('mousedown', (e) => { if (e.target === hg) schliessen(null); });
  $('[data-x]', hg).onclick = () => schliessen(null);
  knoepfe.forEach((k, i) => {
    $(`[data-k="${i}"]`, hg).onclick = async (e) => {
      if (!k.aktion) return schliessen(k.wert ?? i);
      const btn = e.currentTarget;
      try {
        spinnerBtn(btn, true);
        const r = await k.aktion(hg);
        if (r !== false) schliessen(r ?? true);
      } catch (err) { toast(err.message, 'fehler', 6000); }
      finally { if (btn.isConnected) spinnerBtn(btn, false); }
    };
  });
  setTimeout(() => $('input:not([type=hidden]),select,textarea', hg)?.focus(), 30);
  return { el: hg, schliessen, versprechen };
}

function bestaetigen(titel, text, ja = 'OK', klasse = 'primaer') {
  return modal({ titel, inhalt: `<p>${text}</p>`, knoepfe: [{ text: 'Abbrechen', wert: false }, { text: ja, klasse, wert: true }] }).versprechen;
}

// ======================================================================= Start / Routing
async function ladeMe() {
  S.me = await api('api/auth.php?aktion=me');
  S.csrf = S.me.csrf;
  document.getElementById('app-name').textContent = S.me.konfig.app_name;
  document.title = S.me.konfig.app_name;
  kopfRendern();
}

function kopfRendern() {
  const r = $('#kopf-rechts');
  const u = S.me?.user;
  if (!u) { r.innerHTML = ''; return; }
  r.innerHTML = `
    <button class="k-btn" id="k-nc" title="${ncVerbunden() ? 'Verbunden als ' + esc(S.me.nextcloud.user_id) : 'Nextcloud verbinden'}">
      <span class="nc-punkt ${ncVerbunden() ? 'ok' : ''}"></span><span class="lang">Nextcloud</span></button>
    ${u.admin ? '<a class="k-btn" href="#/admin">⚙<span class="lang"> Admin</span></a>' : ''}
    <button class="k-btn" id="k-user" title="${esc(u.name)}">👤<span class="lang"> ${esc(kurzName())}</span></button>`;
  $('#k-nc').onclick = () => (ncVerbunden() ? ncInfo() : ncVerbinden());
  $('#k-user').onclick = userMenu;
}

function userMenu() {
  const u = S.me.user;
  const m = modal({
    titel: u.name,
    inhalt: `<p class="unter">${u.midata ? 'Angemeldet über MiData' : 'Lokaler Login'}${u.email ? ' · ' + esc(u.email) : ''}${u.admin ? ' · Administrator' : ''}</p>
      ${!u.midata ? `<details><summary>Passwort ändern</summary><div class="abstand"></div>
        <div class="feld"><label>Aktuelles Passwort</label><input class="eingabe" type="password" id="pw-alt" autocomplete="current-password"></div>
        <div class="feld"><label>Neues Passwort (min. 10 Zeichen)</label><input class="eingabe" type="password" id="pw-neu" autocomplete="new-password"></div>
        <button class="btn" id="pw-btn">Passwort speichern</button></details>` : ''}`,
    knoepfe: [{ text: 'Abmelden', klasse: 'gefahr', aktion: async () => { await api('api/auth.php?aktion=logout', { body: {} }); S.dirty = false; location.hash = '#/login'; location.reload(); } }],
  });
  const pw = $('#pw-btn', m.el);
  if (pw) pw.onclick = async () => {
    try { await api('api/auth.php?aktion=passwort', { body: { alt: $('#pw-alt', m.el).value, neu: $('#pw-neu', m.el).value } }); toast('Passwort geändert', 'ok'); m.schliessen(); }
    catch (e) { toast(e.message, 'fehler'); }
  };
}

let letzterHash = location.hash;
let ignoriereHash = false;
window.addEventListener('hashchange', () => {
  if (ignoriereHash) { ignoriereHash = false; return; }
  const neuId = (location.hash.match(/^#\/budget\/(\d+)/) || [])[1];
  if (S.dirty && S.budget && String(S.budget.id) !== neuId) {
    if (!confirm('Es gibt ungespeicherte Änderungen. Trotzdem verlassen?')) {
      ignoriereHash = true;
      location.hash = letzterHash;
      return;
    }
    S.dirty = false;
  }
  letzterHash = location.hash;
  route();
});
window.addEventListener('beforeunload', (e) => { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key === 's' && S.budget && location.hash.startsWith('#/budget/')) {
    e.preventDefault();
    if (S.dirty) speichern();
  }
});

async function route() {
  const teile = location.hash.replace(/^#\/?/, '').split('/').filter(Boolean);
  if (!S.me?.user) { if (teile[0] === 'registrieren') renderRegistrierung(); else renderLogin(); return; }
  try {
    if (teile[0] === 'budget' && teile[1]) {
      await zeigeBudget(Number(teile[1]), teile[2] || 'budget');
    } else if (teile[0] === 'admin' && istAdmin()) {
      await zeigeAdmin(teile[1] || 'users');
    } else {
      S.budget = null;
      await zeigeUebersicht();
    }
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div><p><a href="#/">Zur Übersicht</a></p>`;
  }
  window.scrollTo({ top: window.scrollY });
}

// ======================================================================= Login
function loginKopf() {
  const k = S.me?.konfig || {};
  return `<img class="logo" src="img/logo.png" alt="Riko Spreitenbach">
    <h1>${esc(k.app_name || 'Riko Budget')}</h1>`;
}

function renderLogin() {
  const k = S.me?.konfig || {};
  const darfRegistrieren = k.registrierung && k.registrierung !== 'aus';
  app.innerHTML = `<div class="login-wrap"><div class="karte">
    ${loginKopf()}
    <p class="unter">Budgets und Abrechnungen für Lager und Anlässe – mit Ablage auf der Pfadi-Nextcloud.</p>
    ${S.me?.login_fehler ? `<div class="hinweis fehler" style="text-align:left;margin:14px 0">${esc(S.me.login_fehler)}</div>` : ''}
    <div class="abstand"></div>
    ${k.midata ? '<a class="btn primaer gross" style="width:100%" href="oauth/midata.php">Mit MiData anmelden</a><div class="login-oder"><span>oder mit Benutzerkonto</span></div>' : ''}
    <form id="login-form" class="login-form">
      <div class="feld"><label for="l-user">Benutzername oder E-Mail</label><input class="eingabe" id="l-user" autocomplete="username" required></div>
      <div class="feld"><label for="l-pw">Passwort</label><input class="eingabe" id="l-pw" type="password" autocomplete="current-password" required></div>
      <button class="btn ${k.midata ? '' : 'primaer gross'}" style="width:100%" type="submit">Anmelden</button>
    </form>
    ${darfRegistrieren ? '<p class="login-link">Noch kein Konto? <a href="#/registrieren">Registrieren</a></p>' : ''}
  </div></div>`;
  $('#login-form').onsubmit = async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', e.target);
    spinnerBtn(btn, true);
    try {
      await api('api/auth.php?aktion=login', { body: { username: $('#l-user').value.trim(), passwort: $('#l-pw').value } });
      await ladeMe();
      if (location.hash === '#/') route(); else location.hash = '#/';
    } catch (err) { toast(err.message, 'fehler'); spinnerBtn(btn, false); }
  };
}

function renderRegistrierung() {
  const k = S.me?.konfig || {};
  if (!k.registrierung || k.registrierung === 'aus') { location.hash = '#/login'; return; }
  app.innerHTML = `<div class="login-wrap"><div class="karte">
    ${loginKopf()}
    <p class="unter">Konto erstellen${k.registrierung === 'freischaltung' ? ' – ein Admin schaltet es danach frei' : ''}.</p>
    ${k.midata ? '<p class="unter">Hast du ein MiData-Konto? Dann brauchst du kein eigenes Konto: <a href="oauth/midata.php">Mit MiData anmelden</a>.</p>' : ''}
    <div class="abstand"></div>
    <form id="reg-form" class="login-form">
      <div class="feld"><label for="r-name">Vor- und Nachname (Pfadiname)</label><input class="eingabe" id="r-name" autocomplete="name" maxlength="100" required placeholder="z.B. Muster Max (Fuchs)"></div>
      <div class="feld"><label for="r-email">E-Mail</label><input class="eingabe" id="r-email" type="email" autocomplete="email" maxlength="255" required></div>
      <div class="feld"><label for="r-user">Benutzername</label><input class="eingabe" id="r-user" autocomplete="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._\\-]{3,50}" title="3–50 Zeichen: A–Z, 0–9, . _ -" required></div>
      <div class="feld"><label for="r-pw">Passwort (min. 10 Zeichen)</label><input class="eingabe" id="r-pw" type="password" autocomplete="new-password" minlength="10" required></div>
      <div class="feld"><label for="r-pw2">Passwort wiederholen</label><input class="eingabe" id="r-pw2" type="password" autocomplete="new-password" minlength="10" required></div>
      <div class="hp" aria-hidden="true"><label for="r-website">Website</label><input id="r-website" tabindex="-1" autocomplete="off"></div>
      <button class="btn primaer gross" style="width:100%" type="submit">Registrieren</button>
    </form>
    <p class="login-link"><a href="#/login">Zurück zur Anmeldung</a></p>
  </div></div>`;
  $('#reg-form').onsubmit = async (e) => {
    e.preventDefault();
    if ($('#r-pw').value !== $('#r-pw2').value) { toast('Die Passwörter stimmen nicht überein', 'fehler'); return; }
    const btn = $('button[type=submit]', e.target);
    spinnerBtn(btn, true);
    try {
      const r = await api('api/auth.php?aktion=registrieren', { body: {
        name: $('#r-name').value.trim(), email: $('#r-email').value.trim(), username: $('#r-user').value.trim(),
        passwort: $('#r-pw').value, passwort2: $('#r-pw2').value, website: $('#r-website').value,
      } });
      if (r.freischaltung) {
        const benutzer = $('#r-user').value.trim();
        $('.karte', app).innerHTML = `${loginKopf()}
          <div class="hinweis ok" style="text-align:left;margin:14px 0"><span>Danke! Dein Konto <b>${esc(benutzer)}</b> wurde angelegt. Sobald ein Admin es freigeschaltet hat, kannst du dich anmelden.</span></div>
          <a class="btn" style="width:100%" href="#/login">Zur Anmeldung</a>`;
        return;
      }
      await ladeMe();
      toast('Willkommen!', 'ok');
      location.hash = '#/';
    } catch (err) { toast(err.message, 'fehler'); spinnerBtn(btn, false); }
  };
}

// ======================================================================= Nextcloud verbinden
async function ncVerbinden() {
  const fenster = window.open('', 'nc_login', 'width=540,height=760');
  let start;
  try {
    start = await api('api/nextcloud.php?aktion=verbinden_start', { body: {} });
  } catch (e) { fenster?.close(); toast(e.message, 'fehler'); return false; }
  if (fenster) fenster.location = start.login_url;
  let abbruch = false;
  const m = modal({
    titel: 'Nextcloud verbinden',
    inhalt: `<p>Melde dich im geöffneten Fenster bei <b>${esc(S.me.konfig.nc_url.replace(/^https?:\/\//, ''))}</b> an (wie gewohnt mit MiData) und bestätige den Zugriff.</p>
      <p class="unter">Kein Fenster? <a href="${esc(start.login_url)}" target="nc_login" rel="noopener">Hier öffnen</a></p>
      <p><span class="spinner"></span> Warte auf Bestätigung …</p>
      <p class="unter">Das Tool erhält ein App-Passwort, das du jederzeit in Nextcloud unter <i>Einstellungen → Sicherheit</i> widerrufen kannst. Es gelten deine Nextcloud-Rechte.</p>`,
    knoepfe: [{ text: 'Abbrechen', wert: null }],
  });
  m.versprechen.then(() => { abbruch = true; });
  const bis = Date.now() + 15 * 60 * 1000;
  while (!abbruch && Date.now() < bis) {
    await new Promise((r) => setTimeout(r, 2500));
    if (abbruch) break;
    try {
      const p = await api('api/nextcloud.php?aktion=verbinden_poll', { body: {} });
      if (p.verbunden) {
        m.schliessen(true);
        try { fenster?.close(); } catch { /* egal */ }
        toast('Nextcloud verbunden als ' + p.user_id, 'ok');
        await ladeMe();
        S.budget = null;
        route();
        return true;
      }
    } catch (e) { m.schliessen(); toast(e.message, 'fehler'); return false; }
  }
  return false;
}

function ncInfo() {
  const nc = S.me.nextcloud;
  modal({
    titel: 'Nextcloud',
    inhalt: `<p>Verbunden mit <b>${esc(S.me.konfig.nc_url)}</b> als <code>${esc(nc.user_id)}</code> (seit ${esc(zeit(nc.seit))}).</p>
      <p class="unter">Budgets und Belege werden mit deinen Nextcloud-Rechten gespeichert. Ohne Schreibrecht auf den Budgetordner ist ein Budget für dich nur lesbar.</p>`,
    knoepfe: [
      { text: 'Verbindung trennen', klasse: 'gefahr', aktion: async () => { await api('api/nextcloud.php?aktion=trennen', { body: {} }); await ladeMe(); S.budget = null; route(); toast('Nextcloud getrennt'); } },
      { text: 'Schliessen', klasse: 'primaer', wert: null },
    ],
  });
}

// ---------------------------------------------------------------- Ordnerauswahl
function ordnerWaehlen({ titel = 'Nextcloud-Ordner wählen', start = null, hinweis = '', knopf = 'Diesen Ordner wählen', schreibenNoetig = true } = {}) {
  let aktuell = null;
  const m = modal({
    titel,
    breit: true,
    inhalt: `${hinweis ? `<p class="unter">${hinweis}</p>` : ''}
      <div class="ordner-pfad" id="o-pfad"></div>
      <div class="ordner-liste" id="o-liste"><div class="lade"><span class="spinner"></span></div></div>
      <div class="zeile-flex" style="margin-top:10px">
        <input class="eingabe" id="o-neu" placeholder="Neuer Unterordner, z.B. «Sommerlager 2027»" style="flex:1;min-width:200px">
        <button class="btn" id="o-neu-btn">Ordner erstellen</button>
      </div>
      <p class="unter" id="o-info" style="margin-bottom:0"></p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      { text: knopf, klasse: 'primaer', aktion: () => { if (!aktuell) return false; if (schreibenNoetig && !aktuell.schreiben) { toast('Keine Schreibrechte in diesem Ordner', 'fehler'); return false; } return aktuell; } },
    ],
  });
  const waehlenBtn = $('.m-fuss .primaer', m.el);
  async function laden(pfad) {
    $('#o-liste', m.el).innerHTML = '<div class="lade"><span class="spinner"></span></div>';
    try {
      const r = await api('api/nextcloud.php?aktion=ordner&pfad=' + encodeURIComponent(pfad ?? ''));
      aktuell = r;
      const teile = r.pfad.split('/').filter(Boolean);
      let acc = '';
      $('#o-pfad', m.el).innerHTML = `<button data-p="/">🏠 Dateien</button>` + teile.map((t) => { acc += '/' + t; return `<span>›</span><button data-p="${esc(acc)}">${esc(t)}</button>`; }).join('');
      $('#o-liste', m.el).innerHTML = r.ordner.length
        ? r.ordner.map((o) => `<div class="ordner-eintrag" data-p="${esc(o.pfad)}"><span class="ic">📁</span><span>${esc(o.name)}</span>${o.geteilt ? '<span class="pill">geteilt</span>' : ''}<span class="lock">${o.schreiben ? '' : '🔒 nur lesen'}</span></div>`).join('')
        : `<div class="leer" style="padding:24px">Keine Unterordner${r.dateien ? ` (${r.dateien} Dateien)` : ''}</div>`;
      $$('[data-p]', m.el).forEach((el) => { el.onclick = () => laden(el.dataset.p); });
      $('#o-info', m.el).innerHTML = r.schreiben ? `Gewählt: <b>${esc(r.pfad)}</b>` : `<span style="color:var(--rot)">🔒 In «${esc(r.pfad)}» hast du keine Schreibrechte.</span>`;
      waehlenBtn.disabled = schreibenNoetig && !r.schreiben;
      $('#o-neu-btn', m.el).disabled = !r.schreiben;
    } catch (e) {
      $('#o-liste', m.el).innerHTML = `<div class="hinweis fehler" style="margin:10px">${esc(e.message)}</div>`;
      if (e.daten?.nc_neu_verbinden) { m.schliessen(); ncVerbinden(); }
    }
  }
  $('#o-neu-btn', m.el).onclick = async () => {
    const name = $('#o-neu', m.el).value.trim();
    if (!name) return;
    try {
      const r = await api('api/nextcloud.php?aktion=ordner_anlegen', { body: { pfad: aktuell.pfad, name } });
      $('#o-neu', m.el).value = '';
      laden(r.pfad);
    } catch (e) { toast(e.message, 'fehler'); }
  };
  laden(start);
  return m.versprechen;
}

// ======================================================================= Uebersicht
async function zeigeUebersicht() {
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const { budgets } = await api('api/budgets.php?aktion=liste');
  const karte = (b) => {
    const t = b.status === 'budget' ? b.total.budget : b.total.ist;
    const zugriff = { schreiben: '<span class="pill schreiben">✎ Bearbeiten</span>', lesen: '<span class="pill lesen">👁 Nur lesen</span>', keiner: b.ordner ? '<span class="pill lesen">🔒 Kein Zugriff</span>' : '' }[b.zugriff] || '';
    return `<a class="karte budget-karte" href="#/budget/${b.id}">
      <div class="zeile-flex"><span class="pill ${b.status}">${STATUS_TEXT[b.status]}</span>${zugriff}${b.export_status === 'fehler' ? '<span class="pill warn" title="Letzter Export nach Nextcloud fehlgeschlagen">⚠ Export</span>' : ''}</div>
      <div class="titel">${esc(b.name)}</div>
      <div class="unter">${esc(zeitraum(b)) || '&nbsp;'}</div>
      <div class="kpis">
        <div class="kpi"><div class="t">Ausgaben</div><div class="w">${chf(t.ausgaben)}</div></div>
        <div class="kpi"><div class="t">Einnahmen</div><div class="w">${chf(t.einnahmen)}</div></div>
        <div class="kpi"><div class="t">${t.saldo < 0 ? 'Defizit' : 'Überschuss'}</div><div class="w" style="color:${t.saldo < 0 ? 'var(--rot)' : 'var(--plus)'}">${chf(t.saldo)}</div></div>
      </div>
      <div class="fuss"><span>${b.belege} Beleg${b.belege === 1 ? '' : 'e'}</span><span>·</span><span>geändert ${esc(zeit(b.updated_at))}${b.geaendert_von ? ' von ' + esc(b.geaendert_von) : ''}</span></div>
    </a>`;
  };
  const aktiv = budgets.filter((b) => b.status !== 'abgeschlossen');
  const fertig = budgets.filter((b) => b.status === 'abgeschlossen');
  app.innerHTML = `
    <div class="zeile-flex" style="margin-bottom:18px"><div><h1>Budgets</h1><div class="unter">Lager, Weekends und Anlässe</div></div><span class="spacer"></span>
      <button class="btn primaer" id="neu-btn">＋ Neues Budget</button></div>
    ${!ncVerbunden() ? `<div class="hinweis warn" style="margin-bottom:16px"><div><b>Nextcloud ist nicht verbunden.</b> Ohne Verbindung kannst du Budgets nur ansehen. Zum Bearbeiten und für Belege brauchst du Schreibrechte auf den Budgetordner in der Pfadi-Nextcloud.</div><div class="aktionen"><button class="btn klein primaer" id="nc-btn">Nextcloud verbinden</button></div></div>` : ''}
    ${budgets.length === 0 ? '<div class="karte leer"><p style="font-size:40px;margin:0">🏕️</p><p>Noch keine Budgets. Erstelle das erste – z.B. mit der PBS-Lagerbudget-Vorlage.</p></div>' : ''}
    ${aktiv.length ? `<div class="liste">${aktiv.map(karte).join('')}</div>` : ''}
    ${fertig.length ? `<div class="abschnitt-titel">Abgeschlossen</div><div class="liste">${fertig.map(karte).join('')}</div>` : ''}`;
  $('#neu-btn').onclick = neuesBudget;
  const nb = $('#nc-btn');
  if (nb) nb.onclick = ncVerbinden;
}

async function neuesBudget() {
  if (!ncVerbunden() && !istAdmin()) {
    if (await bestaetigen('Nextcloud verbinden', 'Ein Budget wird immer in einem Nextcloud-Ordner gespeichert. Verbinde zuerst deine Nextcloud.', 'Jetzt verbinden')) ncVerbinden();
    return;
  }
  const { vorlagen } = await api('api/vorlagen.php?aktion=liste');
  let ordner = null;
  const m = modal({
    titel: 'Neues Budget',
    breit: true,
    inhalt: `
      <div class="feld"><label>Name *</label><input class="eingabe" id="n-name" placeholder="z.B. Sommerlager 2027" maxlength="200"></div>
      <div class="raster-2">
        <div class="feld"><label>Von</label><input class="eingabe" type="date" id="n-von"></div>
        <div class="feld"><label>Bis</label><input class="eingabe" type="date" id="n-bis"></div>
      </div>
      <div class="feld"><label>Vorlage</label><select class="eingabe" id="n-vorlage">${vorlagen.map((v) => `<option value="${esc(v.id)}">${esc(v.name)}${v.eigene ? ' (eigene)' : ''}</option>`).join('')}</select>
        <span class="hilfe" id="n-vorlage-info"></span></div>
      <div class="feld"><label>Nextcloud-Ordner *</label>
        <div class="zeile-flex"><span id="n-ordner" class="unter">noch nicht gewählt</span><button class="btn klein" id="n-ordner-btn">Ordner wählen …</button></div>
        <span class="hilfe">Hier landen Budget (Excel/PDF) und Belege. Wer in diesem Ordner Schreibrechte hat, darf das Budget bearbeiten – alle anderen sehen es nur.</span></div>
      <div class="raster-2">
        <div class="feld"><label>Export nach jeder Änderung</label><select class="eingabe" id="n-format"><option value="beide">Excel und PDF</option><option value="xlsx">nur Excel</option><option value="pdf">nur PDF</option></select></div>
      </div>
      <div class="feld"><label>Beschreibung</label><textarea class="eingabe" id="n-beschr" placeholder="optional: Ort, Stufe, Notizen …"></textarea></div>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Budget erstellen', klasse: 'primaer', aktion: async (el) => {
          const name = $('#n-name', el).value.trim();
          if (!name) { toast('Bitte einen Namen angeben', 'fehler'); return false; }
          if (!ordner && !istAdmin()) { toast('Bitte einen Nextcloud-Ordner wählen', 'fehler'); return false; }
          const r = await api('api/budgets.php?aktion=erstellen', {
            body: {
              name, datum_von: $('#n-von', el).value, datum_bis: $('#n-bis', el).value, vorlage: $('#n-vorlage', el).value,
              nc_pfad: ordner?.pfad || '', export_format: $('#n-format', el).value, beschreibung: $('#n-beschr', el).value,
            },
          });
          exportToast(r.export);
          uebernehmen(r);
          location.hash = '#/budget/' + r.budget.id;
          return true;
        },
      },
    ],
  });
  const info = () => { const v = vorlagen.find((x) => x.id === $('#n-vorlage', m.el).value); $('#n-vorlage-info', m.el).textContent = v?.beschreibung || ''; };
  $('#n-vorlage', m.el).onchange = info;
  info();
  $('#n-ordner-btn', m.el).onclick = async () => {
    if (!ncVerbunden()) { toast('Nextcloud ist nicht verbunden', 'fehler'); return; }
    const vorschlag = $('#n-name', m.el).value.trim();
    const o = await ordnerWaehlen({ hinweis: `Wähle den Ordner für das Budget${vorschlag ? ` – oder erstelle einen Unterordner «${esc(vorschlag)}»` : ''}. Am besten ein Ordner, den das ganze Leitungsteam sieht.` });
    if (o) { ordner = o; $('#n-ordner', m.el).innerHTML = `📁 <b>${esc(o.pfad)}</b>`; }
  };
}

// ======================================================================= Budget laden
function uebernehmen(d, entwurfBehalten = false) {
  S.budget = d.budget;
  S.rechte = d.rechte;
  S.belege = d.belege;
  S.belegSummen = d.beleg_summen || {};
  S.verlauf = d.verlauf || [];
  if (!entwurfBehalten || !S.dirty) {
    S.entwurf = personenNormalisieren(klon(d.budget.inhalt));
    S.meta = { name: d.budget.name, beschreibung: d.budget.beschreibung || '', datum_von: d.budget.datum_von || '', datum_bis: d.budget.datum_bis || '', export_format: d.budget.export_format };
    S.dirty = false;
  } else {
    // eingefrorene Werte/Flags immer vom Server uebernehmen
    S.entwurf.eingefroren = d.budget.inhalt.eingefroren;
  }
}

async function budgetNeuLaden(frisch = false, entwurfBehalten = true) {
  const d = await api(`api/budgets.php?aktion=detail&id=${S.budget.id}${frisch ? '&frisch=1' : ''}`);
  uebernehmen(d, entwurfBehalten);
  renderBudget();
}

async function zeigeBudget(id, tab) {
  S.tab = tab;
  if (!S.budget || S.budget.id !== id) {
    app.innerHTML = '<div class="lade"><span class="spinner"></span> Budget und Nextcloud-Rechte werden geladen …</div>';
    S.dirty = false;
    S.belegEntwuerfe = [];
    uebernehmen(await api('api/budgets.php?aktion=detail&id=' + id));
  }
  renderBudget();
}

const kannBearbeiten = () => !!S.rechte?.bearbeiten;
const mitIst = () => S.budget.status !== 'budget';

function setDirty() {
  S.dirty = true;
  speicherleiste();
}

// ======================================================================= Budget-Ansicht
function renderBudget() {
  const b = S.budget;
  const r = S.rechte;
  const nc = r.nc;
  const tabs = [
    ['budget', mitIst() ? 'Budget & Abrechnung' : 'Budget'],
    ['belege', `Belege <span class="zaehler">${S.belege.length}</span>`],
    ['verlauf', 'Verlauf'],
    ['einstellungen', 'Einstellungen'],
  ];
  const ncLink = nc.pfad ? `${S.me.konfig.nc_url}/apps/files/?dir=${encodeURIComponent(nc.pfad)}` : null;
  const naechster = { budget: ['abrechnung', '▶ Abrechnung starten'], abrechnung: ['abgeschlossen', '✔ Abrechnung abschliessen'] }[b.status];
  const budgetOffen = b.status === 'abrechnung' && !b.inhalt.eingefroren;
  // Einfrieren eines geoeffneten Budgets geht ueber den Hinweisbalken
  const sperreKnopf = b.status === 'abrechnung' && r.bearbeiten && !budgetOffen
    ? '<button class="btn" data-a="sperre" data-offen="1" title="Budgetspalte wieder bearbeiten – die Abrechnung bleibt erhalten">🔓 Budget bearbeiten</button>'
    : '';

  let banner = '';
  if (!r.bearbeiten) {
    let aktionen = '';
    if (nc.status === 'keine_verbindung') aktionen = '<button class="btn klein primaer" data-a="nc">Nextcloud verbinden</button>';
    else if (nc.status === 'kein_zugriff') aktionen = '<button class="btn klein" data-a="verknuepfen">Ordner manuell zuordnen</button><button class="btn klein" data-a="frisch">Erneut prüfen</button>';
    else if (nc.status === 'fehler') aktionen = '<button class="btn klein" data-a="frisch">Erneut prüfen</button>';
    else if (nc.status === 'ok') aktionen = '<button class="btn klein" data-a="frisch">Erneut prüfen</button>';
    const zusatz = nc.status === 'kein_zugriff' ? ' Bitte die verantwortliche Person, dir den Nextcloud-Ordner freizugeben.' : '';
    banner = `<div class="hinweis warn" style="margin-bottom:14px"><div>🔒 <b>Nur lesen.</b> ${esc(r.grund || '')}.${zusatz}</div><div class="aktionen">${aktionen}</div></div>`;
  } else if (r.admin && !(nc.status === 'ok' && nc.schreiben)) {
    banner = `<div class="hinweis info" style="margin-bottom:14px"><div>Du bearbeitest als <b>Admin</b> ohne Schreibrecht auf den Nextcloud-Ordner – Änderungen werden gespeichert, aber nicht nach Nextcloud exportiert.</div><div class="aktionen">${nc.status === 'keine_verbindung' ? '<button class="btn klein" data-a="nc">Nextcloud verbinden</button>' : ''}${nc.status === 'kein_ordner' ? '<button class="btn klein" data-a="ordner">Ordner wählen</button>' : ''}</div></div>`;
  }
  if (budgetOffen) {
    banner += `<div class="hinweis info" style="margin-bottom:14px"><div>🔓 <b>Budget offen.</b> Die Budgetspalte ist wieder bearbeitbar, Formeln rechnen mit den provisorischen Zahlen. Abrechnungswerte und Belege bleiben unverändert.</div><div class="aktionen">${r.bearbeiten ? '<button class="btn klein primaer" data-a="sperre" data-offen="0">🔒 Budget wieder einfrieren</button>' : ''}</div></div>`;
  }
  if (b.export_status === 'fehler' && r.bearbeiten && nc.status === 'ok' && nc.schreiben) {
    banner += `<div class="hinweis fehler" style="margin-bottom:14px"><div>${esc(b.export_meldung)}</div><div class="aktionen"><button class="btn klein" data-a="export">Erneut exportieren</button></div></div>`;
  }

  app.innerHTML = `
    <div class="b-kopf">
      <div style="min-width:0">
        <div class="zeile-flex"><a href="#/" class="btn link" style="padding-left:0">← Übersicht</a><span class="pill ${b.status}">${STATUS_TEXT[b.status]}</span>
          <span class="pill ${r.bearbeiten ? 'schreiben' : 'lesen'}">${r.bearbeiten ? '✎ Bearbeiten' : '👁 Nur lesen'}</span><span class="unter">${esc(zeitraum(b))}</span></div>
        <h1 class="h1-klein" style="margin-top:6px">${esc(b.name)}</h1>
        <div class="unter">${nc.pfad ? `📁 ${ncLink ? `<a href="${esc(ncLink)}" target="_blank" rel="noopener">${esc(nc.pfad)}</a>` : esc(nc.pfad)}` : ''}
          ${b.export_at ? ` · ${b.export_status === 'ok' ? '✓ in Nextcloud gespeichert' : '⚠ Export fehlgeschlagen'} ${esc(zeit(b.export_at))}` : ''}</div>
      </div>
      <div class="aktionen">
        <a class="btn" href="api/budgets.php?aktion=download&id=${b.id}&format=pdf" title="PDF herunterladen">⬇ PDF</a>
        <a class="btn" href="api/budgets.php?aktion=download&id=${b.id}&format=xlsx" title="Excel herunterladen">⬇ Excel</a>
        ${sperreKnopf}
        ${naechster && r.bearbeiten ? `<button class="btn primaer" data-a="status" data-s="${naechster[0]}">${naechster[1]}</button>` : ''}
      </div>
    </div>
    ${banner}
    <nav class="tabs">${tabs.map(([k, t]) => `<a href="#/budget/${b.id}/${k}" class="${S.tab === k ? 'aktiv' : ''}">${t}</a>`).join('')}</nav>
    <div id="tab"></div>`;

  $$('[data-a]', app).forEach((el) => { el.onclick = () => aktion(el.dataset.a, el); });
  if (S.tab === 'belege') renderBelege();
  else if (S.tab === 'verlauf') renderVerlauf();
  else if (S.tab === 'einstellungen') renderEinstellungen();
  else renderTabelle();
  speicherleiste();
}

async function aktion(a, el) {
  try {
    if (a === 'nc') await ncVerbinden();
    else if (a === 'frisch') { spinnerBtn(el, true); await budgetNeuLaden(true); toast('Rechte neu geprüft'); }
    else if (a === 'export') { spinnerBtn(el, true); const r = await api('api/budgets.php?aktion=exportieren', { body: { id: S.budget.id } }); exportToast(r.export); uebernehmen(r, true); renderBudget(); }
    else if (a === 'status') await statusWechseln(el.dataset.s);
    else if (a === 'sperre') await budgetSperre(el.dataset.offen === '1');
    else if (a === 'verknuepfen') {
      const o = await ordnerWaehlen({ titel: 'Budgetordner zuordnen', hinweis: 'Falls der Budgetordner bei dir unter einem anderen Pfad liegt (z.B. als geteilter Ordner), wähle ihn hier aus.', knopf: 'Das ist der Budgetordner', schreibenNoetig: false });
      if (o) { const r = await api('api/budgets.php?aktion=ordner_verknuepfen', { body: { id: S.budget.id, nc_pfad: o.pfad } }); uebernehmen(r, true); renderBudget(); toast('Ordner zugeordnet', 'ok'); }
    } else if (a === 'ordner') await ordnerAendern();
  } catch (e) { toast(e.message, 'fehler', 6000); spinnerBtn(el, false); }
}

async function statusWechseln(neu) {
  if (S.dirty) { toast('Bitte zuerst speichern', 'fehler'); return; }
  const texte = {
    abrechnung: ['Abrechnung starten', 'Das Lager/der Anlass ist vorbei? Die <b>Budgetwerte werden eingefroren</b> und ihr erfasst ab jetzt die effektiven Beträge und ladet die Belege hoch. Das Budget lässt sich bei Bedarf später wieder öffnen und anpassen.'],
    abgeschlossen: ['Abrechnung abschliessen', `Danach kann nur noch ein Admin Änderungen vornehmen. ${S.budget.inhalt.eingefroren ? '' : 'Das geöffnete Budget wird dabei wieder eingefroren. '}Die finale Abrechnung wird nach Nextcloud exportiert.`],
    budget: ['Zurück zur Budgetphase', 'Die eingefrorenen Budgetwerte werden wieder freigegeben (Formeln rechnen neu). Erfasste Abrechnungswerte und Belege bleiben gespeichert. Um nur das Budget anzupassen, reicht «🔓 Budget bearbeiten» in der Abrechnung.'],
    abrechnung_zurueck: ['Abrechnung wieder öffnen', 'Die Abrechnung wird wieder bearbeitbar.'],
  };
  const schluessel_ = neu === 'abrechnung' && S.budget.status === 'abgeschlossen' ? 'abrechnung_zurueck' : neu;
  const [titel, text] = texte[schluessel_];
  if (!(await bestaetigen(titel, text, titel))) return;
  const r = await api('api/budgets.php?aktion=status', { body: { id: S.budget.id, status: neu } });
  exportToast(r.export);
  uebernehmen(r);
  renderBudget();
}

async function budgetSperre(offen) {
  if (S.dirty) { toast('Bitte zuerst speichern', 'fehler'); return; }
  const [titel, text, knopf] = offen
    ? ['Budget bearbeiten', 'Die Budgetspalte wird wieder bearbeitbar und rechnet live mit den Formeln und provisorischen Zahlen. <b>Alle Eingaben der Abrechnung und die Belege bleiben erhalten.</b> Wenn du fertig bist, frierst du das Budget wieder ein.', '🔓 Budget öffnen']
    : ['Budget einfrieren', 'Die aktuellen Budgetwerte werden als feste Werte übernommen. Die Abrechnung bleibt unverändert.', '🔒 Einfrieren'];
  if (!(await bestaetigen(titel, text, knopf))) return;
  const r = await api('api/budgets.php?aktion=budget_sperre', { body: { id: S.budget.id, offen } });
  exportToast(r.export);
  uebernehmen(r);
  renderBudget();
}

// ---------------------------------------------------------------- Speichern
function speicherleiste() {
  let el = $('#speicherleiste');
  if (!S.dirty || !S.budget) { el?.remove(); return; }
  if (el) return;
  el = document.createElement('div');
  el.id = 'speicherleiste';
  el.className = 'speicherleiste';
  el.innerHTML = '<span>Ungespeicherte Änderungen</span><button class="btn klein sek" id="sl-weg">Verwerfen</button><button class="btn klein primaer" id="sl-ok">Speichern</button>';
  document.body.appendChild(el);
  $('#sl-ok').onclick = speichern;
  $('#sl-weg').onclick = async () => {
    if (!(await bestaetigen('Änderungen verwerfen', 'Alle ungespeicherten Änderungen gehen verloren.', 'Verwerfen', 'gefahr'))) return;
    S.dirty = false;
    S.entwurf = klon(S.budget.inhalt);
    S.meta = { name: S.budget.name, beschreibung: S.budget.beschreibung || '', datum_von: S.budget.datum_von || '', datum_bis: S.budget.datum_bis || '', export_format: S.budget.export_format };
    renderBudget();
  };
}

async function speichern() {
  if (S.speichert) return;
  if ($$('.num.ungueltig', app).length) { toast('Bitte ungültige Zahlen korrigieren', 'fehler'); $('.num.ungueltig', app).focus(); return; }
  const jsFehler = Object.values(personenPruefen(S.entwurf));
  if (jsFehler.length) { toast(jsFehler.join('. ') + '.', 'fehler', 7000); $('.num.zu-gross', app)?.focus(); return; }
  const btn = $('#sl-ok');
  S.speichert = true;
  spinnerBtn(btn, true);
  try {
    const r = await api('api/budgets.php?aktion=speichern', { body: { id: S.budget.id, version: S.budget.version, inhalt: S.entwurf, meta: S.meta } });
    S.dirty = false;
    uebernehmen(r);
    renderBudget();
    exportToast(r.export);
  } catch (e) {
    spinnerBtn(btn, false);
    if (e.daten?.konflikt) {
      const neu = await modal({
        titel: 'Konflikt', inhalt: `<p>${esc(e.message)}</p><p class="unter">Beim Neuladen gehen deine ungespeicherten Änderungen verloren. Tipp: Werte vorher notieren.</p>`,
        knoepfe: [{ text: 'Abbrechen', wert: false }, { text: 'Neu laden', klasse: 'primaer', wert: true }],
      }).versprechen;
      if (neu) { S.dirty = false; await budgetNeuLaden(false, false); }
    } else toast(e.message, 'fehler', 7000);
  } finally { S.speichert = false; }
}

// ---------------------------------------------------------------- Budget-Tabelle
function alleKeys() {
  const s = new Set();
  S.entwurf.parameter.forEach((p) => s.add(p.key));
  S.entwurf.gruppen.forEach((g) => { s.add('gruppe_' + g.key); g.positionen.forEach((p) => s.add(p.key)); });
  return s;
}
function findePos(key) {
  for (const g of S.entwurf.gruppen) { const i = g.positionen.findIndex((p) => p.key === key); if (i >= 0) return { g, p: g.positionen[i], i }; }
  return null;
}
const belegAnzahl = (key) => S.belege.filter((b) => b.position_key === key).length;

function renderTabelle() {
  const tab = $('#tab');
  const ed = kannBearbeiten();
  const ist = mitIst();
  const eingefroren = !!S.entwurf.eingefroren;
  const calc = berechneBudget(S.entwurf, S.belegSummen);
  const nf = (v) => esc(zahlText(v));

  // --- Parameter
  const paramZeile = (p) => {
    const c = calc.parameter[p.key];
    const einheit = p.einheit && p.einheit !== 'Tage' ? `<span class="einheit">${esc(p.einheit)}</span>` : '';
    const zelle = (feld, wert, gesperrt) => (p.formel
      ? `<div class="calc" data-calc="par:${p.key}:${feld === 'def' ? 'ist' : 'budget'}"></div>`
      : ed && !gesperrt ? `<input class="num" inputmode="decimal" data-param="${p.key}" data-feld="${feld}" value="${nf(wert)}" placeholder="0">` : `<div class="calc">${esc(zahlText(wert) || '–')}</div>`);
    if (p.paar) {
      return `<div class="t-zeile"><div class="lbl"><span class="txt">${esc(p.label)}</span>${einheit}</div>
        ${zelle('prov', p.prov, eingefroren)}${zelle('def', p.def, false)}<div></div></div>`;
    }
    return `<div class="t-zeile"><div class="lbl"><span class="txt">${esc(p.label)}</span>${einheit}</div>${zelle('wert', p.wert, eingefroren && false)}<div></div><div></div></div>`;
  };

  // --- Personen (Kategorien, Total, J+S, Lagerbeitraege)
  const rolle = (r) => S.entwurf.parameter.filter((p) => p.rolle === r);
  const beitragVon = (key) => S.entwurf.parameter.find((p) => p.rolle === 'beitrag' && p.fuer === key);
  const zahlZelle = (p, feld, gesperrt, einheitChf = false) => (ed && !gesperrt
    ? `<input class="num" inputmode="decimal" data-param="${p.key}" data-feld="${feld}" value="${nf(p[feld])}" placeholder="${einheitChf ? '0.00' : '0'}">`
    : `<div class="calc">${esc(einheitChf && p[feld] !== null && p[feld] !== undefined ? chf(p[feld]) : zahlText(p[feld]) || '–')}</div>`);
  const personZeile = (p) => {
    const b = beitragVon(p.key);
    const beitrag = p.kein_beitrag || !b
      ? '<div class="calc unter" title="Zahlt keinen Lagerbeitrag">kein Beitrag</div>'
      : zahlZelle(b, 'wert', false, true);
    return `<div class="t-zeile">
      <div class="lbl">${ed ? `<input class="label-ein" data-person-label="${p.key}" value="${esc(p.label)}">` : `<span class="txt">${esc(p.label)}</span>`}</div>
      ${zahlZelle(p, 'prov', eingefroren)}${zahlZelle(p, 'def', false)}${beitrag}
      <div>${ed ? `<button class="mini" data-person-menu="${p.key}" title="Kategorie bearbeiten">⋯</button>` : ''}</div></div>`;
  };
  const summenZeile = (p, label, chfFormat) => `<div class="t-zeile zwischentotal"><div class="lbl">${label}</div>
    <div class="calc" data-calc="par:${p.key}:budget${chfFormat ? ':chf' : ''}"></div><div class="calc" data-calc="par:${p.key}:ist${chfFormat ? ':chf' : ''}"></div><div></div><div></div></div>`;
  const jsP = rolle('js')[0];
  const totalP = rolle('total')[0];
  const beitraegeP = rolle('beitraege')[0];
  const personenKarte = `<div class="karte tabelle mit-ist personen-karte" style="margin-bottom:16px">
      <div class="t-zeile kopfzeile"><div class="lbl">Personen</div><div class="r">provisorisch</div><div class="r">definitiv</div><div class="r" title="Lagerbeitrag pro Person">Beitrag CHF</div><div></div></div>
      ${rolle('person').map(personZeile).join('')}
      ${ed ? '<div class="neu-zeile"><button class="btn link klein" data-neue-person>＋ Personenkategorie</button></div>' : ''}
      ${totalP ? summenZeile(totalP, esc(totalP.label)) : ''}
      ${jsP ? `<div class="t-zeile"><div class="lbl"><span class="txt">${esc(jsP.label)}</span><span class="einheit">nicht im Total</span></div>
        ${zahlZelle(jsP, 'prov', eingefroren)}${zahlZelle(jsP, 'def', false)}<div></div><div></div></div>
        <div class="hinweis fehler js-fehler" data-js-fehler hidden></div>` : ''}
      ${beitraegeP ? summenZeile(beitraegeP, `${esc(beitraegeP.label)} <span class="einheit">CHF</span>`, true) : ''}
    </div>`;

  // --- Positionen
  const zelleBudget = (p) => {
    if (eingefroren) return `<div class="calc" data-calc="pb:${p.key}" title="Eingefroren beim Start der Abrechnung"></div>`;
    if (p.formel && !p.budget_manuell) {
      return `<div class="calc"><button class="formel-btn" data-formel-aus="budget" data-pos="${p.key}" title="Formel: ${esc(p.formel)}${ed ? '\nKlicken, um den Wert manuell zu überschreiben' : ''}" ${ed ? '' : 'disabled'}>ƒ</button><span data-calc="pb:${p.key}"></span></div>`;
    }
    const reset = p.formel && ed ? `<button class="formel-btn aus" data-formel-an="budget" data-pos="${p.key}" title="Zurück zur Formel: ${esc(p.formel)}">ƒ</button>` : '';
    if (!ed) return `<div class="calc" data-calc="pb:${p.key}"></div>`;
    return `<div class="calc" style="padding:0">${reset}<input class="num" inputmode="decimal" data-pos="${p.key}" data-feld="budget" value="${nf(p.budget)}" placeholder="0.00"></div>`;
  };
  const zelleIst = (p) => {
    const edIst = ed;
    if (p.formel && p.formel_ist && !p.ist_manuell) {
      return `<div class="calc"><button class="formel-btn" data-formel-aus="ist" data-pos="${p.key}" title="Formel mit definitiven Zahlen: ${esc(p.formel)}${edIst ? '\nKlicken, um den Wert manuell zu erfassen' : ''}" ${edIst ? '' : 'disabled'}>ƒ</button><span data-calc="pi:${p.key}"></span></div>`;
    }
    const reset = p.formel && p.formel_ist && edIst ? `<button class="formel-btn aus" data-formel-an="ist" data-pos="${p.key}" title="Zurück zur Formel">ƒ</button>` : '';
    const summe = S.belegSummen[p.key] || 0;
    const anzahl = belegAnzahl(p.key);
    const titel = anzahl ? `${anzahl} Beleg(e): ${chf(summe)} – leer lassen = Summe der Belege` : 'Effektiver Betrag – leer lassen = Summe der zugeordneten Belege';
    if (!edIst) return `<div class="calc" title="${esc(titel)}">${anzahl ? `<span class="quelle">${anzahl}🧾</span>` : ''}<span data-calc="pi:${p.key}"></span></div>`;
    return `<div class="calc" style="padding:0" title="${esc(titel)}">${reset}<input class="num" inputmode="decimal" data-pos="${p.key}" data-feld="ist" value="${nf(p.ist)}" placeholder="${anzahl ? 'Σ ' + chf(summe) : '0.00'}"></div>`;
  };
  const posZeile = (p) => {
    const fehler = calc.fehler[p.key];
    return `<div class="t-zeile" data-zeile="${p.key}">
      <div class="lbl">${ed ? `<input class="label-ein" data-pos-label="${p.key}" value="${esc(p.label)}">` : `<span class="txt">${esc(p.label)}</span>`}
        ${p.notiz ? `<span class="notiz-icon" title="${esc(p.notiz)}">🗒</span>` : ''}${fehler ? `<span class="fehler-icon" title="${esc(fehler)}">⚠</span>` : ''}</div>
      ${zelleBudget(p)}
      ${ist ? `${zelleIst(p)}<div class="r diff diff-zelle" data-calc="pd:${p.key}"></div>` : ''}
      <div>${ed ? `<button class="mini" data-pos-menu="${p.key}" title="Position bearbeiten">⋯</button>` : ''}</div>
    </div>`;
  };
  const gruppeBlock = (g) => `
    <div class="t-zeile gruppe">
      <div class="lbl">${ed ? `<input class="label-ein" data-gruppe-label="${g.key}" value="${esc(g.label)}">` : `<span class="txt">${esc(g.label)}</span>`}</div>
      <div></div>${ist ? '<div></div><div class="diff-zelle"></div>' : ''}
      <div>${ed ? `<button class="mini" data-gruppe-menu="${g.key}" title="Gruppe bearbeiten">⋯</button>` : ''}</div>
    </div>
    ${g.positionen.map(posZeile).join('')}
    ${ed ? `<div class="neu-zeile"><button class="btn link klein" data-neue-pos="${g.key}">＋ Position</button></div>` : ''}
    <div class="t-zeile zwischentotal"><div class="lbl">Zwischentotal ${esc(g.label)}</div>
      <div class="r" data-calc="gb:${g.key}"></div>${ist ? `<div class="r" data-calc="gi:${g.key}"></div><div class="r diff diff-zelle" data-calc="gd:${g.key}"></div>` : ''}<div></div></div>`;
  const totalZeile = (label, feld, klasse = 'total') => `<div class="t-zeile ${klasse}" data-total-zeile="${feld}"><div class="lbl">${label}</div><div class="r" data-calc="tb:${feld}"></div>${ist ? `<div class="r" data-calc="ti:${feld}"></div><div class="r diff diff-zelle" data-calc="td:${feld}"></div>` : ''}<div></div></div>`;
  const kopfzeile = `<div class="t-zeile kopfzeile"><div class="lbl">Position</div><div class="r">Budget${eingefroren ? ' 🔒' : ist ? ' 🔓' : ''}</div>${ist ? '<div class="r">Abrechnung</div><div class="r diff-zelle">Differenz</div>' : ''}<div></div></div>`;

  let ausgaben = '';
  let zuschlagGesehen = false;
  S.entwurf.gruppen.filter((g) => g.typ !== 'einnahmen').forEach((g) => {
    if (g.zuschlag && !zuschlagGesehen) { ausgaben += totalZeile('Total Lagerausgaben', 'lagerausgaben', 'zwischentotal'); zuschlagGesehen = true; }
    ausgaben += gruppeBlock(g);
  });
  const einnahmen = S.entwurf.gruppen.filter((g) => g.typ === 'einnahmen').map(gruppeBlock).join('');

  const tp = (k) => calc.parameter[k];
  const pt = totalP && tp(totalP.key);
  const personenTage = pt && tp('tage') ? (ist ? pt.ist * tp('tage').ist : pt.budget * tp('tage').budget) : 0;
  const eckdaten = S.entwurf.parameter.filter((p) => !p.rolle);

  tab.innerHTML = `
    <div class="kpi-reihe">
      <div class="karte kpi-kachel"><div class="t">Ausgaben</div><div class="w" data-calc="kpi:ausgaben"></div><div class="n" data-calc="kpi:ausgaben_n"></div></div>
      <div class="karte kpi-kachel"><div class="t">Einnahmen</div><div class="w" data-calc="kpi:einnahmen"></div><div class="n" data-calc="kpi:einnahmen_n"></div></div>
      <div class="karte kpi-kachel" data-kpi-saldo><div class="t" data-calc="kpi:saldo_t"></div><div class="w" data-calc="kpi:saldo"></div><div class="n" data-calc="kpi:saldo_n"></div></div>
      <div class="karte kpi-kachel"><div class="t">Kosten pro Person & Tag</div><div class="w" data-calc="kpi:ppt"></div><div class="n">${personenTage ? esc(zahlText(personenTage)) + ' Personentage' : 'Personen/Tage erfassen'}</div></div>
    </div>
    ${personenKarte}
    ${eckdaten.length ? `<div class="karte tabelle mit-ist" style="margin-bottom:16px">
      <div class="t-zeile kopfzeile"><div class="lbl">Eckdaten</div><div class="r">${eckdaten.some((p) => p.paar) ? 'provisorisch' : 'Wert'}</div><div class="r">${eckdaten.some((p) => p.paar || p.formel) ? 'definitiv' : ''}</div><div></div><div></div></div>
      ${eckdaten.map(paramZeile).join('')}
    </div>` : ''}
    <div class="karte tabelle ${ist ? 'mit-ist' : ''}">${kopfzeile}${ausgaben}
      ${ed ? '<div class="neu-zeile"><button class="btn link klein" data-neue-gruppe="ausgaben">＋ Ausgabengruppe</button></div>' : ''}
      ${totalZeile('Total Ausgaben', 'ausgaben')}</div>
    <div class="karte tabelle ${ist ? 'mit-ist' : ''}">${kopfzeile}${einnahmen}
      ${ed ? '<div class="neu-zeile"><button class="btn link klein" data-neue-gruppe="einnahmen">＋ Einnahmengruppe</button></div>' : ''}
      ${totalZeile('Total Einnahmen', 'einnahmen')}</div>
    <div class="karte tabelle ${ist ? 'mit-ist' : ''}">
      <div class="t-zeile gruppe"><div class="lbl">Bilanz</div><div></div>${ist ? '<div></div><div class="diff-zelle"></div>' : ''}<div></div></div>
      ${totalZeile('Total Einnahmen', 'einnahmen', '')}
      ${totalZeile('Total Ausgaben', 'ausgaben', '')}
      ${totalZeile('<span data-calc="saldo_label"></span>', 'saldo', 'total saldo')}
    </div>
    <p class="unter">ƒ = berechnet per Formel (z.B. 2 % der Miete, Verpflegung = Satz × Personen × Tage). ${ist ? 'Abrechnung: leeres Feld = Summe der zugeordneten Belege. ' : ''}Positionen und Gruppen lassen sich umbenennen, ergänzen und über ⋯ bearbeiten.</p>`;

  werteAktualisieren();
  tabelleEvents(tab);
}

function werteAktualisieren() {
  const calc = berechneBudget(S.entwurf, S.belegSummen);
  const ist = mitIst();
  const sp = ist ? 'ist' : 'budget';
  const t = calc.total;
  const setz = (el, text, klasse) => { el.textContent = text; if (klasse !== undefined) el.classList.toggle('null', klasse); };
  const diffText = (d) => (Math.abs(d) < 0.005 ? '–' : (d > 0 ? '+' : '') + chf(d));
  $$('[data-calc]', app).forEach((el) => {
    const [art, k, x, fmt] = el.dataset.calc.split(':');
    const pos = calc.positionen[k];
    const gr = calc.gruppen[k];
    switch (art) {
      case 'pb': setz(el, chf(pos?.budget ?? 0)); break;
      case 'pi': setz(el, chf(pos?.ist ?? 0)); break;
      case 'pd': setz(el, diffText((pos?.ist ?? 0) - (pos?.budget ?? 0)), Math.abs((pos?.ist ?? 0) - (pos?.budget ?? 0)) < 0.005); break;
      case 'gb': setz(el, chf(gr?.budget ?? 0)); break;
      case 'gi': setz(el, chf(gr?.ist ?? 0)); break;
      case 'gd': setz(el, diffText((gr?.ist ?? 0) - (gr?.budget ?? 0)), Math.abs((gr?.ist ?? 0) - (gr?.budget ?? 0)) < 0.005); break;
      case 'tb': setz(el, chf(t.budget[k])); break;
      case 'ti': setz(el, chf(t.ist[k])); break;
      case 'td': setz(el, diffText(t.ist[k] - t.budget[k]), Math.abs(t.ist[k] - t.budget[k]) < 0.005); break;
      case 'par': { const v = calc.parameter[k]?.[x] ?? 0; setz(el, fmt === 'chf' ? chf(v) : zahlText(v)); break; }
      case 'saldo_label': setz(el, t[sp].saldo < 0 ? 'Defizit' : 'Überschuss / Defizit'); break;
      case 'kpi': {
        if (k === 'ausgaben' || k === 'einnahmen') setz(el, 'CHF ' + chf(t[sp][k]));
        else if (k === 'ausgaben_n' || k === 'einnahmen_n') { const kk = k.replace('_n', ''); setz(el, ist ? 'Budget: ' + chf(t.budget[kk]) : ''); }
        else if (k === 'saldo') setz(el, 'CHF ' + chf(t[sp].saldo));
        else if (k === 'saldo_t') setz(el, t[sp].saldo < 0 ? 'Defizit' : 'Überschuss');
        else if (k === 'saldo_n') setz(el, ist ? 'Budget: ' + chf(t.budget.saldo) : 'Budget ausgeglichen? ' + (Math.abs(t.budget.saldo) < 1 ? 'ja ✓' : 'nein'));
        else if (k === 'ppt') {
          const p = calc.parameter[S.entwurf.parameter.find((x) => x.rolle === 'total')?.key];
          const d = calc.parameter.tage;
          const n = p && d ? p[sp] * d[sp] : 0;
          setz(el, n ? 'CHF ' + chf(t[sp].ausgaben / n) : '–');
        }
        break;
      }
      default: break;
    }
  });
  // J+S-angemeldete Personen duerfen nicht mehr sein als Total Personen
  const jsFehler = personenPruefen(S.entwurf);
  const jsKey = S.entwurf.parameter.find((p) => p.rolle === 'js')?.key;
  ['prov', 'def'].forEach((f) => $(`input[data-param="${jsKey}"][data-feld="${f}"]`, app)?.classList.toggle('zu-gross', !!jsFehler[f]));
  const jsMeldung = $('[data-js-fehler]', app);
  if (jsMeldung) { jsMeldung.textContent = Object.values(jsFehler).map((t) => '⚠ ' + t + '.').join(' '); jsMeldung.hidden = !Object.keys(jsFehler).length; }
  const saldoZeile = $('[data-total-zeile="saldo"]', app);
  if (saldoZeile) { saldoZeile.classList.toggle('neg', t[sp].saldo < 0); saldoZeile.classList.toggle('pos', t[sp].saldo >= 0); }
  const kachel = $('[data-kpi-saldo]', app);
  if (kachel) { kachel.classList.toggle('neg', t[sp].saldo < 0); kachel.classList.toggle('pos', t[sp].saldo >= 0); }
  if (ist) {
    $$('[data-zeile]', app).forEach((z) => {
      const pos = calc.positionen[z.dataset.zeile];
      if (!pos) return;
      const g = S.entwurf.gruppen.find((x) => x.positionen.some((p) => p.key === z.dataset.zeile));
      const d = pos.ist - pos.budget;
      const gut = g?.typ === 'einnahmen' ? d > 0.004 : d < -0.004;
      const schlecht = g?.typ === 'einnahmen' ? d < -0.004 : d > 0.004;
      z.classList.toggle('diff-pos', gut);
      z.classList.toggle('diff-neg', schlecht);
    });
  }
}

function tabelleEvents(tab) {
  tab.addEventListener('input', (e) => {
    const el = e.target;
    if (el.classList.contains('num')) {
      const v = zahlLesen(el.value);
      const ungueltig = Number.isNaN(v);
      el.classList.toggle('ungueltig', ungueltig);
      if (ungueltig) return;
      if (el.dataset.param) {
        const p = S.entwurf.parameter.find((x) => x.key === el.dataset.param);
        p[el.dataset.feld] = v;
      } else if (el.dataset.pos) {
        findePos(el.dataset.pos).p[el.dataset.feld] = v;
      }
      setDirty();
      werteAktualisieren();
    } else if (el.dataset.posLabel) {
      findePos(el.dataset.posLabel).p.label = el.value;
      setDirty();
    } else if (el.dataset.gruppeLabel) {
      S.entwurf.gruppen.find((g) => g.key === el.dataset.gruppeLabel).label = el.value;
      setDirty();
    } else if (el.dataset.personLabel) {
      S.entwurf.parameter.find((p) => p.key === el.dataset.personLabel).label = el.value;
      setDirty();
    }
  });
  tab.addEventListener('focusout', (e) => {
    const el = e.target;
    if (el.classList.contains('num') && !el.classList.contains('ungueltig')) {
      const v = zahlLesen(el.value);
      el.value = v === null ? '' : zahlText(v);
    }
  });
  tab.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.target.classList.contains('num') || e.target.classList.contains('label-ein'))) {
      e.preventDefault();
      const felder = $$('input.num, input.label-ein', tab);
      const i = felder.indexOf(e.target);
      felder[i + (e.shiftKey ? -1 : 1)]?.focus();
      felder[i + (e.shiftKey ? -1 : 1)]?.select?.();
    }
  });
  tab.addEventListener('click', (e) => {
    const t = e.target.closest('button');
    if (!t) return;
    if (t.dataset.formelAus) {
      const { p } = findePos(t.dataset.pos);
      const calc = berechneBudget(S.entwurf, S.belegSummen).positionen[p.key];
      if (t.dataset.formelAus === 'budget') { p.budget_manuell = true; p.budget = calc.budget; } else { p.ist_manuell = true; p.ist = calc.ist; }
      setDirty();
      renderTabelle();
      $(`input[data-pos="${p.key}"][data-feld="${t.dataset.formelAus}"]`, tab)?.select();
    } else if (t.dataset.formelAn) {
      const { p } = findePos(t.dataset.pos);
      if (t.dataset.formelAn === 'budget') { delete p.budget_manuell; } else { delete p.ist_manuell; p.ist = null; }
      setDirty();
      renderTabelle();
    } else if (t.dataset.neuePos) {
      const g = S.entwurf.gruppen.find((x) => x.key === t.dataset.neuePos);
      const key = schluessel(g.key + '_pos', alleKeys());
      g.positionen.push({ key, label: '', budget: null, ist: null });
      setDirty();
      renderTabelle();
      const inp = $(`[data-pos-label="${key}"]`, tab);
      inp.placeholder = 'Bezeichnung der neuen Position';
      inp.focus();
    } else if (t.dataset.neueGruppe) {
      const key = schluessel('gruppe', new Set(S.entwurf.gruppen.map((g) => g.key)));
      const neu = { key, label: t.dataset.neueGruppe === 'einnahmen' ? 'Weitere Einnahmen' : 'Neue Gruppe', typ: t.dataset.neueGruppe, positionen: [] };
      if (t.dataset.neueGruppe === 'ausgaben') {
        const zi = S.entwurf.gruppen.findIndex((g) => g.zuschlag);
        if (zi >= 0) S.entwurf.gruppen.splice(zi, 0, neu); else S.entwurf.gruppen.push(neu);
      } else S.entwurf.gruppen.push(neu);
      setDirty();
      renderTabelle();
      $(`[data-gruppe-label="${key}"]`, tab)?.select();
    } else if ('neuePerson' in t.dataset) personMenu(null);
    else if (t.dataset.personMenu) personMenu(t.dataset.personMenu);
    else if (t.dataset.posMenu) positionMenu(t.dataset.posMenu);
    else if (t.dataset.gruppeMenu) gruppeMenu(t.dataset.gruppeMenu);
  });
}

function formelHilfe() {
  const vars = S.entwurf.parameter.map((p) => `<code>${esc(p.key)}</code> ${esc(p.label)}`).join('<br>');
  return `<details><summary class="unter" style="cursor:pointer">Hilfe zu Formeln</summary><div class="unter" style="margin-top:8px">
    Rechnen mit <code>+ - * / ( )</code> und Funktionen <code>mround(x, 0.05)</code> (auf 5 Rappen), <code>round(x, 2)</code>, <code>min</code>, <code>max</code>, <code>sum</code>.<br>
    Verwendbar sind die Schlüssel anderer Positionen, Gruppensummen als <code>gruppe_&lt;schlüssel&gt;</code> sowie <code>lagerausgaben</code>.<br>
    Personenzahlen nehmen im Budget den provisorischen, in der Abrechnung den definitiven Wert.<br><br><b>Eckdaten:</b><br>${vars}</div></details>`;
}

/** Positionen und eigene Eckdaten, deren Formel einen der Schluessel verwendet. */
function formelNutzer(keys) {
  const re = new RegExp(`\\b(${keys.join('|')})\\b`);
  return [
    ...S.entwurf.parameter.filter((p) => !p.rolle && p.formel && re.test(p.formel)),
    ...S.entwurf.gruppen.flatMap((g) => g.positionen).filter((p) => p.formel && re.test(p.formel)),
  ].map((p) => p.label);
}

/** Personenkategorie bearbeiten (key) oder neu anlegen (null). TN laesst sich nicht loeschen. */
function personMenu(key) {
  const neu = key === null;
  const personen = S.entwurf.parameter.filter((p) => p.rolle === 'person');
  const p = neu ? { label: '', kein_beitrag: false } : personen.find((x) => x.key === key);
  const i = neu ? -1 : personen.indexOf(p);
  const beitragKey = neu ? null : S.entwurf.parameter.find((x) => x.rolle === 'beitrag' && x.fuer === key)?.key;
  const m = modal({
    titel: neu ? 'Neue Personenkategorie' : 'Personenkategorie bearbeiten',
    inhalt: `
      <div class="feld"><label>Bezeichnung</label><input class="eingabe" id="pk-label" value="${esc(p.label)}" placeholder="z.B. Küche, Hilfspersonen, Gäste"></div>
      <label class="zeile-flex" style="margin-bottom:14px"><input type="checkbox" id="pk-kein" ${p.kein_beitrag ? 'checked' : ''}> Zahlt keinen Lagerbeitrag</label>
      <p class="unter">Die Anzahl zählt zum Total Personen. ${neu ? '' : `Schlüssel für Formeln: <code>${esc(key)}</code>${beitragKey ? `, Lagerbeitrag: <code>${esc(beitragKey)}</code>` : ''}`}</p>
      ${neu ? '' : `<div class="abstand"></div>
      <div class="zeile-flex"><button class="btn klein" id="pk-hoch" ${i === 0 ? 'disabled' : ''}>↑ nach oben</button><button class="btn klein" id="pk-runter" ${i === personen.length - 1 ? 'disabled' : ''}>↓ nach unten</button>
        <span class="spacer"></span>${key === 'tn' ? '<span class="unter">TN bleiben immer bestehen</span>' : '<button class="btn klein gefahr" id="pk-weg">Kategorie löschen</button>'}</div>`}`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: neu ? 'Hinzufügen' : 'Übernehmen', klasse: 'primaer', aktion: (el) => {
          const label = $('#pk-label', el).value.trim();
          if (!label) { toast('Bitte eine Bezeichnung angeben', 'fehler'); return false; }
          const kein = $('#pk-kein', el).checked;
          if (!neu && kein && !p.kein_beitrag && beitragKey) {
            const nutzer = formelNutzer([beitragKey]);
            if (nutzer.length && !confirm(`Der Lagerbeitrag wird in Formeln verwendet (${nutzer.join(', ')}). Trotzdem entfernen?`)) return false;
          }
          if (neu) {
            const n = { key: schluessel(label, alleKeys()), label, paar: true, prov: null, def: null, rolle: 'person' };
            if (kein) n.kein_beitrag = true;
            const letzte = S.entwurf.parameter.indexOf(personen[personen.length - 1]);
            S.entwurf.parameter.splice(letzte + 1, 0, n);
          } else {
            p.label = label;
            if (kein) p.kein_beitrag = true; else delete p.kein_beitrag;
          }
          personenNormalisieren(S.entwurf);
          setDirty();
          renderTabelle();
          return true;
        },
      },
    ],
  });
  if (neu) { $('#pk-label', m.el).focus(); return; }
  const verschieben = (d) => {
    const a = S.entwurf.parameter.indexOf(p);
    const b = S.entwurf.parameter.indexOf(personen[i + d]);
    [S.entwurf.parameter[a], S.entwurf.parameter[b]] = [S.entwurf.parameter[b], S.entwurf.parameter[a]];
    personenNormalisieren(S.entwurf);
    setDirty();
    m.schliessen();
    renderTabelle();
  };
  $('#pk-hoch', m.el).onclick = () => verschieben(-1);
  $('#pk-runter', m.el).onclick = () => verschieben(1);
  const weg = $('#pk-weg', m.el);
  if (weg) {
    weg.onclick = () => {
      const nutzer = formelNutzer([key, ...(beitragKey ? [beitragKey] : [])]);
      if (nutzer.length && !confirm(`Die Kategorie wird in Formeln verwendet (${nutzer.join(', ')}). Trotzdem löschen?`)) return;
      S.entwurf.parameter.splice(S.entwurf.parameter.indexOf(p), 1);
      personenNormalisieren(S.entwurf);
      setDirty();
      m.schliessen();
      renderTabelle();
    };
  }
}

function positionMenu(key) {
  const { g, p, i } = findePos(key);
  const anzahl = belegAnzahl(key);
  const m = modal({
    titel: 'Position bearbeiten',
    inhalt: `
      <div class="feld"><label>Bezeichnung</label><input class="eingabe" id="pm-label" value="${esc(p.label)}"></div>
      <div class="feld"><label>Formel (optional)</label><input class="eingabe" id="pm-formel" value="${esc(p.formel || '')}" placeholder="z.B. mround(miete * 0.02, 0.05)" style="font-family:var(--mono)">
        <span class="hilfe" id="pm-formel-info">Schlüssel dieser Position: <code>${esc(p.key)}</code></span></div>
      <label class="zeile-flex" style="margin-bottom:14px"><input type="checkbox" id="pm-ist" ${p.formel_ist ? 'checked' : ''}> Formel auch für die Abrechnung verwenden (mit definitiven Zahlen)</label>
      <div class="feld"><label>Notiz</label><textarea class="eingabe" id="pm-notiz" placeholder="z.B. Offerte vom 12.3., inkl. Kaution">${esc(p.notiz || '')}</textarea></div>
      ${formelHilfe()}
      <div class="abstand"></div>
      <div class="zeile-flex"><button class="btn klein" id="pm-hoch" ${i === 0 ? 'disabled' : ''}>↑ nach oben</button><button class="btn klein" id="pm-runter" ${i === g.positionen.length - 1 ? 'disabled' : ''}>↓ nach unten</button>
        <span class="spacer"></span><button class="btn klein gefahr" id="pm-weg">Position löschen</button></div>
      ${anzahl ? `<p class="unter">${anzahl} Beleg(e) sind dieser Position zugeordnet.</p>` : ''}`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Übernehmen', klasse: 'primaer', aktion: (el) => {
          const f = $('#pm-formel', el).value.trim();
          if (f) { try { parsen(f); } catch (e) { toast('Formel: ' + e.message, 'fehler'); return false; } }
          p.label = $('#pm-label', el).value.trim() || p.label;
          p.notiz = $('#pm-notiz', el).value.trim();
          if (!p.notiz) delete p.notiz;
          if (f) { p.formel = f; } else { delete p.formel; delete p.budget_manuell; delete p.ist_manuell; }
          if (f && $('#pm-ist', el).checked) p.formel_ist = true; else delete p.formel_ist;
          setDirty();
          renderTabelle();
          return true;
        },
      },
    ],
  });
  const info = () => {
    const f = $('#pm-formel', m.el).value.trim();
    const ziel = $('#pm-formel-info', m.el);
    if (!f) { ziel.innerHTML = `Schlüssel dieser Position: <code>${esc(p.key)}</code>`; return; }
    try {
      const test = klon(S.entwurf);
      const tp = test.gruppen.flatMap((x) => x.positionen).find((x) => x.key === key);
      tp.formel = f;
      delete tp.budget_manuell;
      const r = berechneBudget({ ...test, eingefroren: false }, S.belegSummen);
      ziel.innerHTML = r.fehler[key] ? `<span style="color:var(--rot)">⚠ ${esc(r.fehler[key])}</span>` : `= CHF ${chf(r.positionen[key].budget)} (Budget)`;
    } catch (e) { ziel.innerHTML = `<span style="color:var(--rot)">⚠ ${esc(e.message)}</span>`; }
  };
  $('#pm-formel', m.el).oninput = info;
  info();
  const verschieben = (d) => { g.positionen.splice(i, 1); g.positionen.splice(i + d, 0, p); setDirty(); m.schliessen(); renderTabelle(); };
  $('#pm-hoch', m.el).onclick = () => verschieben(-1);
  $('#pm-runter', m.el).onclick = () => verschieben(1);
  $('#pm-weg', m.el).onclick = async () => {
    if (anzahl) { toast('Bitte zuerst die Belege einer anderen Position zuordnen', 'fehler'); return; }
    const benutzt = S.entwurf.gruppen.flatMap((x) => x.positionen).filter((x) => x.formel && new RegExp(`\\b${key}\\b`).test(x.formel));
    if (benutzt.length && !confirm(`Die Position wird in Formeln verwendet (${benutzt.map((x) => x.label).join(', ')}). Trotzdem löschen?`)) return;
    g.positionen.splice(i, 1);
    setDirty();
    m.schliessen();
    renderTabelle();
  };
}

function gruppeMenu(key) {
  const gi = S.entwurf.gruppen.findIndex((x) => x.key === key);
  const g = S.entwurf.gruppen[gi];
  const anzahl = g.positionen.reduce((s, p) => s + belegAnzahl(p.key), 0);
  const gleich = S.entwurf.gruppen.filter((x) => x.typ === g.typ);
  const idx = gleich.indexOf(g);
  const m = modal({
    titel: 'Gruppe bearbeiten',
    inhalt: `<div class="feld"><label>Bezeichnung</label><input class="eingabe" id="gm-label" value="${esc(g.label)}"></div>
      ${g.typ === 'ausgaben' ? `<label class="zeile-flex" style="margin-bottom:14px"><input type="checkbox" id="gm-zuschlag" ${g.zuschlag ? 'checked' : ''}> Zuschlag (nicht in «Total Lagerausgaben», z.B. Unvorhergesehenes)</label>` : ''}
      <p class="unter">Schlüssel für Formeln: <code>gruppe_${esc(g.key)}</code></p>
      <div class="zeile-flex"><button class="btn klein" id="gm-hoch" ${idx === 0 ? 'disabled' : ''}>↑ nach oben</button><button class="btn klein" id="gm-runter" ${idx === gleich.length - 1 ? 'disabled' : ''}>↓ nach unten</button>
        <span class="spacer"></span><button class="btn klein gefahr" id="gm-weg">Gruppe löschen</button></div>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Übernehmen', klasse: 'primaer', aktion: (el) => {
          g.label = $('#gm-label', el).value.trim() || g.label;
          const z = $('#gm-zuschlag', el);
          if (z) { if (z.checked) g.zuschlag = true; else delete g.zuschlag; }
          setDirty();
          renderTabelle();
          return true;
        },
      },
    ],
  });
  const verschieben = (d) => {
    const ziel = gleich[idx + d];
    const zi = S.entwurf.gruppen.indexOf(ziel);
    S.entwurf.gruppen[gi] = ziel;
    S.entwurf.gruppen[zi] = g;
    setDirty();
    m.schliessen();
    renderTabelle();
  };
  $('#gm-hoch', m.el).onclick = () => verschieben(-1);
  $('#gm-runter', m.el).onclick = () => verschieben(1);
  $('#gm-weg', m.el).onclick = () => {
    if (anzahl) { toast('Der Gruppe sind Belege zugeordnet – zuerst umbuchen', 'fehler'); return; }
    if (g.positionen.length && !confirm(`Gruppe «${g.label}» mit ${g.positionen.length} Position(en) löschen?`)) return;
    S.entwurf.gruppen.splice(gi, 1);
    setDirty();
    m.schliessen();
    renderTabelle();
  };
}

// ---------------------------------------------------------------- Belege
function positionOptionen(gewaehlt) {
  const gruppen = S.entwurf.gruppen;
  const opt = (typ) => gruppen.filter((g) => g.typ === typ).map((g) => `<optgroup label="${esc(g.label)}">${g.positionen.map((p) => `<option value="${esc(p.key)}" ${p.key === gewaehlt ? 'selected' : ''}>${esc(p.label || p.key)}</option>`).join('')}</optgroup>`).join('');
  return `<option value="">– nicht zugeordnet –</option>${opt('ausgaben')}${opt('einnahmen')}`;
}
function positionLabel(key) {
  if (!key) return '<span class="unter">nicht zugeordnet</span>';
  const f = findePos(key);
  return f ? esc(f.p.label || key) : esc(key);
}

function renderBelege() {
  const tab = $('#tab');
  const ed = kannBearbeiten();
  const upload = !!S.rechte.belege_hochladen;
  const lesen = !!S.rechte.belege_lesen;
  const total = S.belege.reduce((s, b) => s + b.betrag, 0);
  const offen = {};
  S.belege.forEach((b) => { if (!b.rueckerstattet && b.bezahlt_von) offen[b.bezahlt_von] = (offen[b.bezahlt_von] || 0) + b.betrag; });
  const ohne = S.belege.filter((b) => !b.position_key).length;
  const namen = [...new Set([kurzName(), ...S.belege.map((b) => b.bezahlt_von)].filter(Boolean))];

  tab.innerHTML = `
    ${S.budget.status === 'budget' ? '<div class="hinweis info" style="margin-bottom:14px">Belege kannst du jederzeit erfassen (z.B. Anzahlung Lagerhaus). In der Budgetansicht erscheinen sie in der Abrechnungsspalte, sobald die Abrechnung gestartet ist.</div>' : ''}
    ${ed ? `<div class="karte" style="margin-bottom:16px">
      <div style="padding:16px">
        ${upload ? `<label class="dropzone" id="dz"><input type="file" id="dz-input" multiple accept="application/pdf,image/*" hidden>
          <div style="font-size:28px">🧾</div><b>Belege hierher ziehen oder klicken</b><div class="unter">PDF oder Foto (auch direkt mit dem Handy) – max. ${S.me.konfig.max_upload_mb} MB pro Datei</div></label>`
          : '<div class="hinweis warn">Zum Hochladen von Belegdateien brauchst du Schreibrechte auf den Nextcloud-Budgetordner.</div>'}
        <div class="zeile-flex" style="margin-top:10px"><button class="btn klein" id="ohne-datei">＋ Beleg ohne Datei erfassen</button><span class="unter">z.B. verlorene Quittung, Barzahlung</span></div>
      </div>
      <div id="entwuerfe"></div>
    </div>` : ''}
    <div class="kpi-reihe">
      <div class="karte kpi-kachel"><div class="t">Belege total</div><div class="w">CHF ${chf(total)}</div><div class="n">${S.belege.length} Belege</div></div>
      <div class="karte kpi-kachel ${ohne ? 'neg' : ''}"><div class="t">Nicht zugeordnet</div><div class="w">${ohne}</div><div class="n">${ohne ? 'bitte Budgetposition wählen' : 'alles zugeordnet ✓'}</div></div>
      <div class="karte kpi-kachel" style="grid-column: span 2"><div class="t">Offene Rückerstattungen</div>
        <div class="n" style="font-size:13px;color:var(--text)">${Object.keys(offen).length ? Object.entries(offen).sort().map(([w, s]) => `${esc(w)}: <b>CHF ${chf(s)}</b>`).join(' · ') : 'keine'}</div></div>
    </div>
    <div class="karte tabelle-scroll">
      ${S.belege.length ? `<table class="beleg-tabelle"><thead><tr><th>Nr.</th><th>Datum</th><th>Beschreibung</th><th>Position</th><th>Bezahlt von</th><th class="r">Betrag</th><th title="Rückerstattet">Rückerst.</th><th>Datei</th><th></th></tr></thead><tbody>
        ${S.belege.map((b) => `<tr>
          <td><b>B${String(b.nr).padStart(3, '0')}</b></td><td>${esc(datum(b.datum))}</td>
          <td>${esc(b.beschreibung)}</td><td>${positionLabel(b.position_key)}</td><td>${esc(b.bezahlt_von)}</td>
          <td class="r">${chf(b.betrag)}</td>
          <td style="text-align:center"><input type="checkbox" data-rueck="${b.id}" ${b.rueckerstattet ? 'checked' : ''} ${ed ? '' : 'disabled'}></td>
          <td>${b.datei ? (lesen ? `<a href="api/belege.php?aktion=datei&id=${b.id}&inline=1" target="_blank" rel="noopener" title="${esc(b.datei_name)}">${b.datei_mime === 'application/pdf' ? '📄 PDF' : '🖼 Bild'}</a>` : '<span class="unter">🔒</span>') : '<span class="unter">–</span>'}</td>
          <td style="white-space:nowrap">${ed ? `<button class="mini" data-beleg-edit="${b.id}" title="Bearbeiten">✎</button><button class="mini" data-beleg-weg="${b.id}" title="Löschen">🗑</button>` : ''}</td>
        </tr>`).join('')}</tbody>
        <tfoot><tr><td colspan="5"><b>Total</b></td><td class="r"><b>${chf(total)}</b></td><td colspan="3"></td></tr></tfoot></table>`
        : '<div class="leer">Noch keine Belege erfasst.</div>'}
    </div>
    <datalist id="namen">${namen.map((n) => `<option value="${esc(n)}">`).join('')}</datalist>`;

  entwuerfeRendern();
  if (ed) {
    const dz = $('#dz');
    if (dz) {
      const inp = $('#dz-input');
      inp.onchange = () => { dateienHinzu([...inp.files]); inp.value = ''; };
      ['dragenter', 'dragover'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.add('drueber'); }));
      ['dragleave', 'drop'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.remove('drueber'); }));
      dz.addEventListener('drop', (e) => dateienHinzu([...e.dataTransfer.files]));
    }
    $('#ohne-datei').onclick = () => dateienHinzu([null]);
  }
  $$('[data-rueck]', tab).forEach((el) => {
    el.onchange = async () => {
      const b = S.belege.find((x) => x.id === Number(el.dataset.rueck));
      try {
        await api('api/belege.php?aktion=aktualisieren', { body: { ...b, rueckerstattet: el.checked, export: true } });
        b.rueckerstattet = el.checked;
        renderBelege();
      } catch (e) { toast(e.message, 'fehler'); el.checked = !el.checked; }
    };
  });
  $$('[data-beleg-edit]', tab).forEach((el) => { el.onclick = () => belegBearbeiten(S.belege.find((x) => x.id === Number(el.dataset.belegEdit))); });
  $$('[data-beleg-weg]', tab).forEach((el) => {
    el.onclick = async () => {
      const b = S.belege.find((x) => x.id === Number(el.dataset.belegWeg));
      if (!(await bestaetigen('Beleg löschen', `Beleg B${String(b.nr).padStart(3, '0')} «${esc(b.beschreibung)}» löschen?${b.datei ? ' Die Datei landet im Nextcloud-Papierkorb.' : ''}`, 'Löschen', 'gefahr'))) return;
      try { const r = await api('api/belege.php?aktion=loeschen', { body: { id: b.id } }); exportToast(r.export); await budgetNeuLaden(); }
      catch (e) { toast(e.message, 'fehler'); }
    };
  });
}

function dateienHinzu(dateien) {
  const max = S.me.konfig.max_upload_mb * 1024 * 1024;
  for (const d of dateien) {
    if (d && d.size > max) { toast(`${d.name}: grösser als ${S.me.konfig.max_upload_mb} MB`, 'fehler'); continue; }
    const name = d ? d.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ') : '';
    S.belegEntwuerfe.push({
      id: Math.random().toString(36).slice(2), datei: d, vorschau: d && d.type.startsWith('image/') ? URL.createObjectURL(d) : null,
      beschreibung: /^(img|dsc|scan|pxl|whatsapp|image)/i.test(name) ? '' : name, position_key: '', datum: new Date().toISOString().slice(0, 10), betrag: '', bezahlt_von: kurzName(),
    });
  }
  entwuerfeRendern();
}

function entwuerfeRendern() {
  const ziel = $('#entwuerfe');
  if (!ziel) return;
  if (!S.belegEntwuerfe.length) { ziel.innerHTML = ''; return; }
  ziel.innerHTML = S.belegEntwuerfe.map((e) => `
    <div class="beleg-entwurf" data-entwurf="${e.id}">
      <div class="vorschau" style="${e.vorschau ? `background-image:url('${e.vorschau}')` : ''}">${e.vorschau ? '' : e.datei ? 'PDF' : 'ohne<br>Datei'}</div>
      <div>
        <div class="beleg-raster">
          <div class="feld" style="margin:0"><label>Beschreibung</label><input class="eingabe" data-f="beschreibung" value="${esc(e.beschreibung)}" placeholder="z.B. Migros Znüni"></div>
          <div class="feld" style="margin:0"><label>Budgetposition</label><select class="eingabe" data-f="position_key">${positionOptionen(e.position_key)}</select></div>
          <div class="feld" style="margin:0"><label>Datum</label><input class="eingabe" type="date" data-f="datum" value="${esc(e.datum)}"></div>
          <div class="feld" style="margin:0"><label>Betrag CHF</label><input class="eingabe num" inputmode="decimal" data-f="betrag" value="${esc(e.betrag)}" placeholder="0.00"></div>
          <div class="feld" style="margin:0"><label>Bezahlt von</label><input class="eingabe" data-f="bezahlt_von" list="namen" value="${esc(e.bezahlt_von)}"></div>
        </div>
        <div class="zeile-flex" style="margin-top:8px"><span class="unter">${e.datei ? esc(e.datei.name) : 'Beleg ohne Datei'}</span><span class="spacer"></span><button class="btn klein link" data-entwurf-weg="${e.id}">entfernen</button></div>
      </div>
    </div>`).join('') + `<div style="padding:12px 14px;border-top:1px solid var(--rand-2);display:flex;justify-content:flex-end;gap:8px">
      <button class="btn" id="alle-weg">Verwerfen</button><button class="btn primaer" id="alle-hoch">${S.belegEntwuerfe.length} Beleg${S.belegEntwuerfe.length === 1 ? '' : 'e'} speichern</button></div>`;
  $$('[data-entwurf]', ziel).forEach((zeile) => {
    const e = S.belegEntwuerfe.find((x) => x.id === zeile.dataset.entwurf);
    $$('[data-f]', zeile).forEach((inp) => { inp.oninput = inp.onchange = () => { e[inp.dataset.f] = inp.value; }; });
  });
  $$('[data-entwurf-weg]', ziel).forEach((b) => { b.onclick = () => { S.belegEntwuerfe = S.belegEntwuerfe.filter((x) => x.id !== b.dataset.entwurfWeg); entwuerfeRendern(); }; });
  $('#alle-weg').onclick = () => { S.belegEntwuerfe = []; entwuerfeRendern(); };
  $('#alle-hoch').onclick = belegeHochladen;
}

async function belegeHochladen() {
  const btn = $('#alle-hoch');
  for (const e of S.belegEntwuerfe) {
    const v = zahlLesen(e.betrag);
    if (v === null || Number.isNaN(v)) { toast(`Bitte Betrag erfassen${e.beschreibung ? ' für «' + e.beschreibung + '»' : ''}`, 'fehler'); return; }
  }
  spinnerBtn(btn, true);
  let fehler = 0;
  let letzterExport = null;
  const liste = [...S.belegEntwuerfe];
  for (let i = 0; i < liste.length; i++) {
    const e = liste[i];
    const fd = new FormData();
    fd.append('budget_id', S.budget.id);
    ['beschreibung', 'position_key', 'datum', 'bezahlt_von'].forEach((f) => fd.append(f, e[f] || ''));
    fd.append('betrag', String(zahlLesen(e.betrag)));
    fd.append('export', i === liste.length - 1 ? '1' : '0');
    if (e.datei) fd.append('datei', e.datei, e.datei.name);
    btn.innerHTML = `<span class="spinner"></span> ${i + 1} / ${liste.length} …`;
    try {
      const r = await api('api/belege.php?aktion=hochladen', { form: fd });
      if (r.export) letzterExport = r.export;
      S.belegEntwuerfe = S.belegEntwuerfe.filter((x) => x.id !== e.id);
      if (e.vorschau) URL.revokeObjectURL(e.vorschau);
    } catch (err) { fehler++; toast(`${e.datei?.name || e.beschreibung}: ${err.message}`, 'fehler', 7000); }
  }
  if (fehler && !letzterExport) {
    try { letzterExport = (await api('api/budgets.php?aktion=exportieren', { body: { id: S.budget.id } })).export; } catch { /* egal */ }
  }
  if (!fehler) toast(`${liste.length} Beleg${liste.length === 1 ? '' : 'e'} gespeichert`, 'ok');
  exportToast(letzterExport);
  await budgetNeuLaden();
}

function belegBearbeiten(b) {
  modal({
    titel: `Beleg B${String(b.nr).padStart(3, '0')}`,
    inhalt: `<div class="feld"><label>Beschreibung</label><input class="eingabe" id="be-beschr" value="${esc(b.beschreibung)}"></div>
      <div class="feld"><label>Budgetposition</label><select class="eingabe" id="be-pos">${positionOptionen(b.position_key)}</select></div>
      <div class="raster-2">
        <div class="feld"><label>Datum</label><input class="eingabe" type="date" id="be-datum" value="${esc(b.datum || '')}"></div>
        <div class="feld"><label>Betrag CHF</label><input class="eingabe" inputmode="decimal" id="be-betrag" value="${esc(zahlText(b.betrag))}"></div>
        <div class="feld"><label>Bezahlt von</label><input class="eingabe" id="be-von" list="namen" value="${esc(b.bezahlt_von)}"></div>
        <div class="feld"><label>&nbsp;</label><label class="zeile-flex"><input type="checkbox" id="be-rueck" ${b.rueckerstattet ? 'checked' : ''}> rückerstattet</label></div>
      </div>
      <p class="unter">Erfasst von ${esc(b.erfasst_von || '?')} am ${esc(zeit(b.created_at))}${b.datei_name ? ` · Datei: ${esc(b.datei_name)}` : ''}</p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          const betrag = zahlLesen($('#be-betrag', el).value);
          if (betrag === null || Number.isNaN(betrag)) { toast('Ungültiger Betrag', 'fehler'); return false; }
          const r = await api('api/belege.php?aktion=aktualisieren', {
            body: { id: b.id, beschreibung: $('#be-beschr', el).value, position_key: $('#be-pos', el).value, datum: $('#be-datum', el).value, betrag, bezahlt_von: $('#be-von', el).value, rueckerstattet: $('#be-rueck', el).checked },
          });
          exportToast(r.export);
          await budgetNeuLaden();
          return true;
        },
      },
    ],
  });
}

// ---------------------------------------------------------------- Verlauf
function renderVerlauf() {
  const texte = { erstellt: 'Budget erstellt', gespeichert: 'Gespeichert', beleg: 'Beleg', status: 'Status', ordner: 'Nextcloud-Ordner geändert', geloescht: 'Gelöscht', wiederhergestellt: 'Wiederhergestellt' };
  $('#tab').innerHTML = `<div class="karte">${S.verlauf.length ? S.verlauf.map((v) => `
    <div class="verlauf-eintrag"><div class="wann">${esc(zeit(v.created_at))}<br>${esc(v.user || '')}</div>
      <div><b>${esc(texte[v.aktion] || v.aktion)}</b>${v.details ? `<pre>${esc(v.details)}</pre>` : ''}</div></div>`).join('') : '<div class="leer">Noch kein Verlauf.</div>'}</div>
    <p class="unter">Tipp: Nextcloud speichert zusätzlich ältere Versionen jeder Excel-/PDF-Datei (Datei → Versionen).</p>`;
}

// ---------------------------------------------------------------- Einstellungen
async function ordnerAendern() {
  const o = await ordnerWaehlen({ titel: 'Budgetordner ändern', start: S.rechte.nc.pfad, hinweis: 'Neue Exporte und Belege landen im gewählten Ordner. Bereits hochgeladene Belege bitte in Nextcloud selbst mitverschieben (Unterordner «Belege»).' });
  if (!o) return;
  const r = await api('api/budgets.php?aktion=ordner_setzen', { body: { id: S.budget.id, nc_pfad: o.pfad } });
  exportToast(r.export);
  uebernehmen(r, true);
  renderBudget();
}

function renderEinstellungen() {
  const b = S.budget;
  const ed = kannBearbeiten();
  const nc = S.rechte.nc;
  const admin = istAdmin();
  const dis = ed ? '' : 'disabled';
  $('#tab').innerHTML = `
    <div class="karte pad" style="margin-bottom:16px"><h2>Allgemein</h2>
      <div class="feld"><label>Name</label><input class="eingabe" data-meta="name" value="${esc(S.meta.name)}" ${dis}></div>
      <div class="raster-2">
        <div class="feld"><label>Von</label><input class="eingabe" type="date" data-meta="datum_von" value="${esc(S.meta.datum_von)}" ${dis}></div>
        <div class="feld"><label>Bis</label><input class="eingabe" type="date" data-meta="datum_bis" value="${esc(S.meta.datum_bis)}" ${dis}></div>
      </div>
      <div class="feld"><label>Beschreibung</label><textarea class="eingabe" data-meta="beschreibung" ${dis}>${esc(S.meta.beschreibung)}</textarea></div>
      <div class="feld" style="max-width:320px"><label>Automatischer Export nach Nextcloud</label><select class="eingabe" data-meta="export_format" ${dis}>
        ${[['beide', 'Excel und PDF'], ['xlsx', 'nur Excel'], ['pdf', 'nur PDF']].map(([v, t]) => `<option value="${v}" ${S.meta.export_format === v ? 'selected' : ''}>${t}</option>`).join('')}</select>
        <span class="hilfe">Wird nach jeder gespeicherten Änderung neu in den Budgetordner geschrieben.</span></div>
    </div>
    <div class="karte pad" style="margin-bottom:16px"><h2>Nextcloud</h2>
      <p>${nc.pfad ? `Budgetordner (bei dir): <b>📁 ${esc(nc.pfad)}</b> – ${nc.schreiben ? 'Schreibrecht ✓' : '🔒 nur Leserecht'}` : esc(nc.meldung || 'Kein Ordner')}</p>
      <p class="unter">Dateien: «${esc(b.name)} - ${b.status === 'budget' ? 'Budget' : 'Abrechnung'}.xlsx/.pdf» und Unterordner «Belege». ${b.export_at ? `Letzter Export: ${esc(zeit(b.export_at))} – ${esc(b.export_meldung || '')}` : ''}</p>
      <div class="zeile-flex">
        ${ed || (admin && !b.nc_fileid) ? `<button class="btn" id="e-ordner" ${ncVerbunden() ? '' : 'disabled'}>Ordner ändern …</button>` : ''}
        ${nc.status === 'ok' ? `<a class="btn" target="_blank" rel="noopener" href="${esc(S.me.konfig.nc_url)}/apps/files/?dir=${encodeURIComponent(nc.pfad)}">In Nextcloud öffnen ↗</a>` : ''}
        ${ed && nc.schreiben ? '<button class="btn" id="e-export">Jetzt exportieren</button>' : ''}
      </div>
    </div>
    <div class="karte pad" style="margin-bottom:16px"><h2>Ablauf</h2>
      <ol class="unter" style="padding-left:18px;margin-top:0">
        <li><b>Budget</b> – planen, Formeln rechnen mit provisorischen Zahlen.</li>
        <li><b>Abrechnung</b> – nach dem Lager: Budget wird eingefroren, effektive Beträge und Belege erfassen. Mit «🔓 Budget bearbeiten» lässt sich das Budget wieder anpassen, ohne dass die Abrechnung verloren geht.</li>
        <li><b>Abgeschlossen</b> – nur noch Admins können ändern.</li>
      </ol>
      <div class="zeile-flex">
        <span>Aktuell: <span class="pill ${b.status}">${STATUS_TEXT[b.status]}</span></span>
        ${admin && b.status === 'abrechnung' ? '<button class="btn klein" data-status="budget">↩ Zurück zur Budgetphase</button>' : ''}
        ${admin && b.status === 'abgeschlossen' ? '<button class="btn klein" data-status="abrechnung">↩ Abrechnung wieder öffnen</button>' : ''}
      </div>
    </div>
    ${admin ? `<div class="karte pad"><h2>Administration</h2><div class="zeile-flex">
      <button class="btn" id="e-vorlage">Als Vorlage speichern …</button>
      <button class="btn gefahr" id="e-loeschen">Budget löschen</button></div>
      <p class="unter">Gelöschte Budgets landen im Papierkorb (Admin → Papierkorb). Dateien in Nextcloud bleiben erhalten.</p></div>` : ''}`;

  $$('[data-meta]', app).forEach((el) => { el.oninput = el.onchange = () => { S.meta[el.dataset.meta] = el.value; setDirty(); }; });
  const eo = $('#e-ordner');
  if (eo) eo.onclick = () => ordnerAendern().catch((e) => toast(e.message, 'fehler'));
  const ee = $('#e-export');
  if (ee) ee.onclick = () => aktion('export', ee);
  $$('[data-status]', app).forEach((el) => { el.onclick = () => statusWechseln(el.dataset.status).catch((e) => toast(e.message, 'fehler')); });
  const ev = $('#e-vorlage');
  if (ev) {
    ev.onclick = () => modal({
      titel: 'Als Vorlage speichern',
      inhalt: `<div class="feld"><label>Name der Vorlage</label><input class="eingabe" id="v-name" value="${esc('Vorlage ' + b.name)}"></div>
        <div class="feld"><label>Beschreibung</label><input class="eingabe" id="v-beschr"></div>
        <label class="zeile-flex"><input type="checkbox" id="v-werte" checked> Budgetwerte und Eckdaten als Startwerte übernehmen</label>
        <p class="unter">Struktur, Formeln und Gruppen werden übernommen; Abrechnungswerte und Belege nicht.</p>`,
      knoepfe: [{ text: 'Abbrechen', wert: null }, {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          await api('api/vorlagen.php?aktion=aus_budget', { body: { budget_id: b.id, name: $('#v-name', el).value, beschreibung: $('#v-beschr', el).value, werte: $('#v-werte', el).checked } });
          toast('Vorlage gespeichert', 'ok');
        },
      }],
    });
  }
  const el = $('#e-loeschen');
  if (el) {
    el.onclick = async () => {
      if (!(await bestaetigen('Budget löschen', `«${esc(b.name)}» in den Papierkorb verschieben?`, 'Löschen', 'gefahr'))) return;
      await api('api/budgets.php?aktion=loeschen', { body: { id: b.id } });
      S.dirty = false;
      S.budget = null;
      location.hash = '#/';
    };
  }
}

// ======================================================================= Admin
async function zeigeAdmin(tab) {
  const tabs = [['users', 'Benutzer'], ['system', 'System'], ['vorlagen', 'Vorlagen'], ['papierkorb', 'Papierkorb'], ['verlauf', 'Verlauf']];
  app.innerHTML = `<h1>Administration</h1><nav class="tabs">${tabs.map(([k, t]) => `<a href="#/admin/${k}" class="${tab === k ? 'aktiv' : ''}">${t}</a>`).join('')}</nav><div id="tab"><div class="lade"><span class="spinner"></span></div></div>`;
  const ziel = $('#tab');
  if (tab === 'users') {
    const { users } = await api('api/admin.php?aktion=users');
    const wartend = users.filter((u) => !u.aktiv && !u.last_login).length;
    ziel.innerHTML = `${wartend ? `<div class="hinweis warn" style="margin-bottom:12px">${wartend} Person(en) warten auf Freischaltung – Häkchen bei «Aktiv» setzen.</div>` : ''}
      <div class="zeile-flex" style="margin-bottom:12px"><span class="unter">MiData-Benutzer werden beim ersten Login automatisch angelegt, lokale Konten über «Registrieren» auf der Anmeldeseite.</span><span class="spacer"></span><button class="btn" id="u-neu">＋ Lokalen Admin anlegen</button></div>
      <div class="karte tabelle-scroll"><table class="admin-tabelle"><thead><tr><th>Name</th><th>Login</th><th>MiData-Rollen</th><th>Nextcloud</th><th>Letzter Login</th><th>Rolle</th><th>Aktiv</th></tr></thead><tbody>
      ${users.map((u) => `<tr><td><b>${esc(u.display_name || u.username)}</b>${!u.aktiv && !u.last_login ? ' <span class="pill abrechnung">wartet auf Freischaltung</span>' : ''}<div class="unter">${esc(u.email || '')}</div></td>
        <td>${u.midata_id ? 'MiData #' + u.midata_id : 'lokal: ' + esc(u.username)}</td>
        <td class="unter" style="max-width:260px">${u.midata_rollen.map((r) => esc(`${r.role || ''} (${r.group_name || r.group_id})`)).join('<br>')}</td>
        <td>${u.nc_user_id ? '✓ ' + esc(u.nc_user_id) : '–'}</td><td>${esc(zeit(u.last_login))}</td>
        <td>${u.id === S.me.user.id ? esc(u.role) : `<select class="eingabe" data-rolle="${u.id}" style="width:auto"><option value="user" ${u.role === 'user' ? 'selected' : ''}>Benutzer</option><option value="admin" ${u.role === 'admin' ? 'selected' : ''}>Admin</option></select>`}</td>
        <td>${u.id === S.me.user.id ? '✓' : `<input type="checkbox" data-aktiv="${u.id}" ${u.aktiv ? 'checked' : ''}>`}</td></tr>`).join('')}</tbody></table></div>`;
    $$('[data-rolle]', ziel).forEach((el) => { el.onchange = () => api('api/admin.php?aktion=user_setzen', { body: { id: Number(el.dataset.rolle), role: el.value } }).then(() => toast('Gespeichert', 'ok')).catch((e) => toast(e.message, 'fehler')); });
    $$('[data-aktiv]', ziel).forEach((el) => { el.onchange = () => api('api/admin.php?aktion=user_setzen', { body: { id: Number(el.dataset.aktiv), aktiv: el.checked } }).then(() => toast('Gespeichert', 'ok')).catch((e) => toast(e.message, 'fehler')); });
    $('#u-neu').onclick = () => modal({
      titel: 'Lokalen Admin anlegen',
      inhalt: `<div class="feld"><label>Benutzername</label><input class="eingabe" id="na-user" autocomplete="off"></div>
        <div class="feld"><label>Anzeigename</label><input class="eingabe" id="na-name"></div>
        <div class="feld"><label>Passwort (min. 10 Zeichen)</label><input class="eingabe" type="password" id="na-pw" autocomplete="new-password"></div>`,
      knoepfe: [{ text: 'Abbrechen', wert: null }, { text: 'Anlegen', klasse: 'primaer', aktion: async (el) => { await api('api/admin.php?aktion=user_anlegen', { body: { username: $('#na-user', el).value, name: $('#na-name', el).value, passwort: $('#na-pw', el).value } }); toast('Admin angelegt', 'ok'); zeigeAdmin('users'); } }],
    });
  } else if (tab === 'system') {
    const { checks } = await api('api/admin.php?aktion=system');
    ziel.innerHTML = `<div class="karte"><table class="admin-tabelle"><tbody>${checks.map((c) => `<tr><td style="width:30px" class="${c.ok ? 'check-ok' : 'check-fehler'}">${c.ok ? '✓' : '✖'}</td><td><b>${esc(c.name)}</b></td><td class="unter">${esc(c.info)}</td></tr>`).join('')}</tbody></table></div>`;
  } else if (tab === 'vorlagen') {
    const { vorlagen } = await api('api/vorlagen.php?aktion=liste');
    ziel.innerHTML = `<p class="unter">Eigene Vorlagen erstellst du in einem Budget unter Einstellungen → «Als Vorlage speichern».</p><div class="karte"><table class="admin-tabelle"><tbody>${vorlagen.map((v) => `<tr><td><b>${esc(v.name)}</b><div class="unter">${esc(v.beschreibung || '')}</div></td><td>${v.eigene ? 'eigene' + (v.von ? ' · ' + esc(v.von) : '') : 'mitgeliefert'}</td><td>${v.eigene ? `<button class="btn klein gefahr" data-vl="${esc(v.id)}">Löschen</button>` : ''}</td></tr>`).join('')}</tbody></table></div>`;
    $$('[data-vl]', ziel).forEach((el) => { el.onclick = async () => { if (await bestaetigen('Vorlage löschen', 'Diese Vorlage löschen?', 'Löschen', 'gefahr')) { await api('api/vorlagen.php?aktion=loeschen', { body: { id: el.dataset.vl } }); zeigeAdmin('vorlagen'); } }; });
  } else if (tab === 'papierkorb') {
    const { budgets } = await api('api/admin.php?aktion=papierkorb');
    ziel.innerHTML = `<div class="karte">${budgets.length ? `<table class="admin-tabelle"><tbody>${budgets.map((b) => `<tr><td><b>${esc(b.name)}</b></td><td class="unter">gelöscht ${esc(zeit(b.updated_at))}</td><td><button class="btn klein" data-wh="${b.id}">Wiederherstellen</button></td></tr>`).join('')}</tbody></table>` : '<div class="leer">Papierkorb ist leer.</div>'}</div>`;
    $$('[data-wh]', ziel).forEach((el) => { el.onclick = async () => { await api('api/admin.php?aktion=wiederherstellen', { body: { id: Number(el.dataset.wh) } }); toast('Wiederhergestellt', 'ok'); zeigeAdmin('papierkorb'); }; });
  } else if (tab === 'verlauf') {
    const { verlauf } = await api('api/admin.php?aktion=verlauf');
    ziel.innerHTML = `<div class="karte">${verlauf.map((v) => `<div class="verlauf-eintrag"><div class="wann">${esc(zeit(v.created_at))}<br>${esc(v.user || '')}</div><div><b>${esc(v.aktion)}</b>${v.budget ? ' · ' + esc(v.budget) : ''}${v.details ? `<pre>${esc(v.details)}</pre>` : ''}</div></div>`).join('')}</div>`;
  }
}

// ======================================================================= Start
(async () => {
  try {
    await ladeMe();
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">Server nicht erreichbar: ${esc(e.message)}</div>`;
    return;
  }
  // Seite per http geoeffnet, App ist aber fuer https konfiguriert -> umleiten (sonst kein Login moeglich)
  const soll = S.me.konfig.app_url;
  if (soll && soll.startsWith('https://') && location.protocol === 'http:') {
    try {
      if (new URL(soll).host === location.host) { location.replace('https://' + location.host + location.pathname + location.search + location.hash); return; }
    } catch { /* ungueltige APP_URL - ignorieren */ }
  }
  const ziel = !S.me.user ? (location.hash.startsWith('#/registrieren') ? null : '#/login') : /^#\/(login|registrieren)/.test(location.hash) ? '#/' : null;
  if (ziel && location.hash !== ziel) { letzterHash = ziel; location.hash = ziel; return; } // hashchange rendert
  route();
})();

// fuer Tests/Debugging
window.__rikoBudget = { S, berechneBudget, auswerten };
