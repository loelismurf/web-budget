# Riko Budget – Kontext für KI-Sessions

Budget- und Abrechnungstool der Pfadi Riko. Läuft auf **netcup Shared Hosting**: PHP 8.1+, kein Composer, kein Node, keine Hintergrundprozesse. MySQL/MariaDB. Vanilla-JS-SPA (ES-Module, kein Build). Gleicher Stack wie `../Finanzen`.

## Ausgangsauftrag (Nov 2026)
Budgets nach Excel-Vorlage PBS-Lagerbudget (cudesch) erstellen. Nach dem Lager Abrechnung mit Belegen. Belege und nach jeder Änderung Excel/PDF auf Nextcloud (cloud.pfadiaargau.ch). Login über MiData OAuth (db.scout.ch) plus lokaler Admin. Ohne Schreibrecht auf den Nextcloud-Budgetordner ist alles read-only. Den Ordner wählt man über einen Nextcloud-Ordnerbrowser.

## Architektur
- `api/*.php`: JSON-Endpunkte, `?aktion=...`. Alle laden `includes/bootstrap.php` (env, Session, DB, CSRF über `X-CSRF-Token`, Auth, AES-GCM-Verschlüsselung, cURL-Helper `http_anfrage`).
- Login: lokale Konten (`api/auth.php` `login` mit Benutzername oder E-Mail, `registrieren` je nach `REGISTRIERUNG=freischaltung|offen|aus`, Honeypot `website`) und optional MiData. Freigeschaltet = `aktiv=1`. «Wartet auf Freischaltung» = `aktiv=0` und `last_login IS NULL`.
- `oauth/midata.php`: MiData-OAuth-Start und -Callback (State, Token, `/oauth/profile` mit `X-Scope: with_roles`). Optional mit Gruppenfilter `MIDATA_ERLAUBTE_GRUPPEN` und Auto-Admins `MIDATA_ADMIN_IDS`.
- `includes/nextcloud.php`: **Login Flow v2** (App-Passwort pro User, verschlüsselt in `nc_verbindungen`) und WebDAV (PROPFIND/PUT/MKCOL/DELETE/SEARCH).
  - Budgetordner werden über die **`oc:fileid`** identifiziert. Der Pfad pro User wird in `budget_nc_pfade` gecacht (5 min). Erst wird der bekannte Pfad geprüft, dann WebDAV-SEARCH nach fileid (geteilte Ordner liegen bei jedem User anders).
  - Schreibrecht = Ordner-Permission enthält `C`.
- `includes/budget_logik.php` und `js/budget.js`: **identische** Berechnung, ebenso `includes/formel.php` und `js/formel.js` (eigene Formelsprache, kein eval). Änderungen immer in beiden nachziehen und `tests/paritaet.*` laufen lassen.
- `includes/export.php`: eigener ZIP-/XLSX-Writer. Im XLSX sind alle berechneten Zellen echte Excel-Formeln, damit man nur in Excel weiterarbeiten kann. Die App-Formeln übersetzt `formel_nach_excel()` (gleiche Semantik wie `formel_auswerten()`: Division durch 0 = 0, symmetrisches Runden, Ergebnis auf 2 Stellen). Ist-Werte aus Belegen kommen per `SUMIF` aus dem Blatt «Belege». Wenn sich etwas nicht übersetzen lässt (Fehler, Zirkelbezug, doppelte Positionsnamen), steht der Wert drin. Änderungen im Excel fliessen **nicht** in die App zurück. Test: `php tests/export_excel.php <ordner>`, danach `tests/export_excel_pruefen.ps1 <ordner>` (rechnet mit Excel nach und vergleicht). `includes/pdf.php`: eigener PDF-Writer (Helvetica, WinAnsi).
- `vorlagen/*.json`: mitgelieferte Vorlagen. Eigene Vorlagen liegen in der Tabelle `vorlagen`.

## Datenmodell Budget (`budgets.inhalt`, JSON)
- `parameter[]`: `{key, label, einheit?, paar?, prov?, def?, wert?, formel?, rolle?}`. Bei `paar` gilt in der Budgetspalte `prov`, in der Abrechnungsspalte `def`.
- **Personen** sind Parameter mit `rolle` (UI: Karte «Personen», Eckdaten zeigt nur Parameter ohne `rolle`):
  - `person`: Kategorie, beliebig viele, `tn` immer vorhanden und nicht löschbar. `kein_beitrag: true` = zahlt keinen Lagerbeitrag.
  - `beitrag` (`fuer: <kategorie>`, Key `beitrag_<kategorie>`): Lagerbeitrag pro Person, existiert nur ohne `kein_beitrag`.
  - `js`: J+S-angemeldete Personen, immer vorhanden, **nicht** im Total, darf nicht grösser als das Total sein (prov und def getrennt, Server lehnt Speichern ab).
  - `total` (Key `personen`) und `beitraege` (Key `beitraege`): Formeln werden erzeugt (Summe der Kategorien bzw. Σ Beitrag × Anzahl).
  - `personen_normalisieren()` / `personenNormalisieren()` (PHP/JS identisch) erzeugt diese Struktur, ordnet die Parameter und wandelt alte Budgets (tn/js/leitung/personen/beitrag_tn ohne `rolle`) um. Läuft in `budget_inhalt_validieren()`, `budget_laden()` und im Client nach jeder Strukturänderung.
- `gruppen[]`: `{key, label, typ: ausgaben|einnahmen, zuschlag?, positionen[]}`. `zuschlag` heisst: nicht in `lagerausgaben` enthalten.
- `position`: `{key, label, budget, ist, formel?, formel_ist?, budget_manuell?, ist_manuell?, notiz?, budget_fix?}`.
  - Ist-Wert: erst Formel (wenn `formel_ist`), dann manueller Wert `ist`, sonst die **Summe der zugeordneten Belege**.
- `eingefroren: true` wird beim Start der Abrechnung gesetzt, die Budgetspalte nimmt dann `budget_fix` (`budget_einfrieren()`). Beim Speichern übernimmt `budget_einfrieren_erzwingen()` Flag und `budget_fix` immer vom Server. Während der Abrechnung kann jede Person mit Bearbeitungsrecht das Budget über `aktion=budget_sperre` öffnen (Flag weg, Budget rechnet live) und wieder einfrieren (neue `budget_fix`). Ist-Werte, `def` und Belege bleiben dabei unverändert. Beim Abschliessen wird ein offenes Budget automatisch eingefroren.
- Formelvariablen: Parameter-Keys, Positions-Keys, `gruppe_<key>`, `lagerausgaben`, `ausgaben`, `einnahmen`. Funktionen: `mround round min max sum abs ceil floor`.

## Regeln
- Optimistic Locking über `budgets.version`. Ein Konflikt gibt 409 `{konflikt:true}` zurück.
- Nach jedem Speichern, jeder Statusänderung und jeder Belegänderung läuft `budget_export_nach_nc()` mit den Rechten des handelnden Users. Fehler blockieren das Speichern nicht und landen in `budgets.export_status/meldung`.
- Dateinamen: `<Name> - Budget.xlsx/pdf` in der Phase `budget`, sonst `<Name> - Abrechnung.*`. Belege heissen `Belege/B001_<datum>_<text>.<ext>`.
- Schemaänderungen nur additiv in `schema.sql` (CREATE IF NOT EXISTS). Spaltenänderungen als ALTER in `install.php` ergänzen.
- `.env` nie committen. `APP_KEY` nie ändern, sonst lassen sich die App-Passwörter nicht mehr entschlüsseln.
- UI-Texte auf Deutsch (Schweiz, «ss» statt «ß», Zahlen als 1'234.50).

## Testumgebung (lokal, Docker)
In dieser Session gab es eine Docker-Testumgebung: `rb-db` (mariadb:11), `rb-nc` (nextcloud:30, Port 8081, im Browser über `nc.localhost:8081`), `rb-fakemidata` (Fake-hitobito-OAuth auf Port 8092) und `rb-app` (php:8.2-apache, Port 8090, socat-Weiterleitung für `*.localhost`, weil libcurl `.localhost` immer auf Loopback auflöst). Getestet wurden: MiData-Login inkl. Gruppenfilter und State, Login Flow v2, Ordnerwahl, Erstellen/Speichern/Export, Rechte (Schreiben, Lesen, kein Zugriff, Ordner an anderem Pfad), Belege-Upload und -Download, Abrechnung, Versionskonflikt, CSRF.
