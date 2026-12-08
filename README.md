# Riko Budget

Budgets und Abrechnungen für Lager und Anlässe der Pfadi Riko.

- **Budget erstellen** nach der PBS-Vorlage (cudesch PBS.3055.05), inklusive Formeln wie 2 % der Miete, Verpflegung = Satz × Personen × Tage, 5 % Unvorhergesehenes, J+S- und Präventionsbeitrag. Positionen und Gruppen sind frei erweiterbar.
- **Personen**: Teilnehmende (TN) und J+S-angemeldete Personen sind immer da, weitere Kategorien (Leitung, Küche, Gäste …) lassen sich beliebig ergänzen. Pro Kategorie gibt es einen Lagerbeitrag pro Person, ausser bei «Zahlt keinen Lagerbeitrag». Das Total Personen zählt J+S nicht mit, und J+S darf nicht grösser als das Total sein.
- **Abrechnung** nach dem Lager: Das Budget wird eingefroren. Ihr erfasst die effektiven Beträge und ladet die Belege hoch (PDF oder Foto, auch direkt vom Handy).
- **Nextcloud** (cloud.pfadiaargau.ch): Nach **jeder** gespeicherten Änderung legt das Tool Budget/Abrechnung als Excel **und/oder** PDF in den gewählten Ordner. Im Excel stehen echte Formeln (Eckdaten → Positionen → Totale, Belege per SUMIF), man kann also auch nur im Excel weiterrechnen. Änderungen im Excel werden aber nicht ins Tool zurückübernommen. Belege landen im Unterordner `Belege/` (`B001_2027-07-14_Migros.pdf`).
- **Login** mit eigenem Konto (Benutzername oder E-Mail und Passwort, Registrierung direkt auf der Anmeldeseite) und optional **über MiData** (db.scout.ch, OAuth). Beide Kontoarten laufen parallel.
- **Rechte kommen aus Nextcloud:** Wer im Budgetordner Schreibrecht hat, darf bearbeiten. Alle anderen sehen das Budget nur lesend.

Technik: PHP 8.1+ ohne Composer, MySQL/MariaDB, Vanilla-JS ohne Build-Step. Läuft auf netcup Shared Hosting.

---

## Installation (netcup Webhosting)

1. **Datenbank anlegen** im netcup CCP (MySQL/MariaDB). Name, Benutzer, Passwort und Host notieren.
2. **MiData-OAuth (optional)**: Ohne MiData funktioniert das Tool mit eigenen Konten. Für den MiData-Button die OAuth-Applikation bei der PBS beantragen (Antragsformular). Angaben:
   - Redirect-URI: `https://<deine-domain>/oauth/midata.php` (muss https sein)
   - Scope: `with_roles` (enthält Name, E-Mail und Rollen). Wenn nur `name` bzw. `email` bewilligt wird, siehe unten.
   - Client-ID und Secret notieren und in der `.env` eintragen.
3. **Dateien hochladen** per FTP in den Ordner der (Sub-)Domain. `tests/` und `README.md` sind optional.
4. **`.env.example` nach `.env` kopieren** und ausfüllen: DB, `APP_URL`, `ADMIN_PASSWORD`, `REGISTRIERUNG`, optional `MIDATA_CLIENT_ID/SECRET` und `MIDATA_ERLAUBTE_GRUPPEN`.
5. **`https://<deine-domain>/install.php` aufrufen**. Anmeldung mit DB-Benutzer und DB-Passwort aus der `.env`. Das Skript
   - erzeugt `APP_KEY` (verschlüsselt die Nextcloud-App-Passwörter, danach **nie mehr ändern**),
   - legt die Tabellen an,
   - legt den lokalen Admin an.
6. **`install.php` löschen** und `ADMIN_PASSWORD` aus der `.env` entfernen.
7. **HTTPS** aktivieren (Let's Encrypt im CCP). Unter *Admin → System* zeigt die App, ob alles passt.

### Eigene Konten (Registrierung)
Auf der Anmeldeseite gibt es «Registrieren» (Name, E-Mail, Benutzername, Passwort). `REGISTRIERUNG` in der `.env` steuert, was danach passiert:
- `freischaltung` (Standard): Das Konto ist erst nach Freischaltung durch einen Admin aktiv (*Admin → Benutzer*, Häkchen «Aktiv»).
- `offen`: Das Konto ist sofort aktiv. Achtung: Alle angemeldeten Personen können alle Budgets lesen.
- `aus`: Keine Registrierung. Konten entstehen nur über MiData oder durch Admins.

Anmelden geht mit Benutzername oder E-Mail. Das Passwort ändert man im Benutzermenü.

### MiData-App lässt sich nicht anpassen (Redirect-URI auf der Hauptdomain)
Ist in MiData nur eine Adresse auf der Hauptdomain hinterlegt (z.B. `https://pfadiriko.ch/oauth/midata.php`):
1. `extras/midata-weiterleitung.php` **auf der Hauptdomain** genau unter dieser Adresse ablegen. Im Beispiel also im Ordner `oauth/` der Hauptdomain, umbenannt in `midata.php`. In der Datei `ZIEL` prüfen.
2. In der `.env` des Budget-Tools: `MIDATA_REDIRECT_URI=https://pfadiriko.ch/oauth/midata.php`.
3. Fehlt in der App der Scope `with_roles`: `MIDATA_SCOPE="openid email name"`, `MIDATA_PROFIL_SCOPE=name`, `MIDATA_ERLAUBTE_GRUPPEN` leer lassen und stattdessen `MIDATA_FREISCHALTUNG=1` setzen. Dann schalten Admins neue Personen unter *Admin → Benutzer* frei.

Updates: Dateien neu hochladen. Bei Schemaänderungen `install.php` erneut hochladen, ausführen und wieder löschen. Das ist mehrfach gefahrlos möglich.

### PHP-Voraussetzungen
PHP ≥ 8.1 mit `curl`, `openssl`, `pdo_mysql`, `mbstring`, `dom`, `fileinfo`, `zlib`. Das ist bei netcup Standard. Für grosse Belege `upload_max_filesize`/`post_max_size` passend zu `MAX_UPLOAD_MB` setzen (CCP → PHP-Einstellungen).

---

## So funktioniert die Nextcloud-Anbindung

- Jede Person klickt einmal auf **«Nextcloud verbinden»**. Es öffnet sich cloud.pfadiaargau.ch. Dort wie gewohnt **mit MiData anmelden** und *Zugriff gewähren*. Nextcloud gibt dem Tool ein **App-Passwort** (Login Flow v2). Das Tool speichert es verschlüsselt. Widerrufen geht jederzeit in Nextcloud unter *Einstellungen → Sicherheit* oder im Tool.
- Auf der Nextcloud braucht es dafür **keine Admin-Konfiguration**.
- Das Tool arbeitet immer **mit den Nextcloud-Rechten der Person**. Ohne Schreibrecht ist das Budget read-only, und Nextcloud lehnt einen Export ohnehin ab.
- Ein Budget merkt sich die **Nextcloud-ID (fileid)** seines Ordners. Liegt der Ordner bei jemandem an einem anderen Pfad (z.B. als geteilter Ordner `/Sola 2027` statt `/Lager/Sola 2027`), findet das Tool ihn automatisch. Notfalls kann die Person ihn manuell zuordnen.
- Ältere Stände: Nextcloud versioniert jede Excel-/PDF-Datei (Datei → *Versionen*). Gelöschte Belege landen im Nextcloud-Papierkorb.

## Rollen

| | Ohne Nextcloud-Schreibrecht | Mit Schreibrecht | Admin |
|---|---|---|---|
| Budgets ansehen, PDF/Excel herunterladen | ✓ | ✓ | ✓ |
| Belegdateien ansehen | mit Leserecht | ✓ | mit Leserecht |
| Budget bearbeiten, Belege erfassen | – | ✓ | ✓ (Export nur mit NC-Recht) |
| Abrechnung starten / abschliessen | – | ✓ | ✓ |
| Status zurücksetzen, löschen, Vorlagen, Benutzer | – | – | ✓ |

Admins sind der lokale Admin aus der `.env`, MiData-Personen aus `MIDATA_ADMIN_IDS` und Personen (MiData oder eigenes Konto), die ein Admin unter *Admin → Benutzer* befördert.

## Ablauf eines Budgets

1. **Budget**: Neues Budget → Vorlage wählen → Nextcloud-Ordner wählen oder erstellen. Eckdaten (Tage, TN, Leitung …) und Beträge erfassen, dann speichern. Excel/PDF landen automatisch in Nextcloud.
2. **Abrechnung** (nach dem Lager): Budgetwerte werden eingefroren. Mit «🔓 Budget bearbeiten» lässt sich das Budget jederzeit wieder öffnen und anpassen. Alle Eingaben der Abrechnung und die Belege bleiben dabei erhalten. Danach friert man es wieder ein. Die Abrechnungsspalte rechnet Formeln mit den *definitiven* Personenzahlen. Leere Felder zeigen automatisch die **Summe der zugeordneten Belege**. Offene Rückerstattungen pro Person werden ausgewiesen.
3. **Abgeschlossen**: Nur noch Admins können ändern.

## Entwicklung / Tests

```powershell
node tests/paritaet.mjs
```
```powershell
php tests/paritaet.php
```
Beide Ausgaben müssen identisch sein. Die Formel-Engine existiert bewusst doppelt (`js/formel.js` + `js/budget.js` für die Live-Anzeige, `includes/formel.php` + `includes/budget_logik.php` für Export und Server).
