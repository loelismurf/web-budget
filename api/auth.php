<?php
/**
 * GET  ?aktion=me       -> aktueller User, CSRF-Token, Nextcloud-Status
 * POST ?aktion=login        -> lokaler Login {username (oder E-Mail), passwort}
 * POST ?aktion=registrieren -> lokales Konto anlegen {username, name, email, passwort} (REGISTRIERUNG in .env)
 * POST ?aktion=logout
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/nextcloud.php';

$aktion = $_GET['aktion'] ?? 'me';
session_starten();

/** offen = sofort aktiv, freischaltung = Admin muss freischalten, aus = keine Registrierung */
function registrierung_modus(): string
{
    $m = strtolower((string) env('REGISTRIERUNG', 'freischaltung'));
    return in_array($m, ['offen', 'freischaltung', 'aus'], true) ? $m : 'freischaltung';
}

/** Einfache Bremse gegen Durchprobieren (pro Session) */
function bremse(string $schluessel, int $frei = 5): void
{
    $_SESSION[$schluessel] = ($_SESSION[$schluessel] ?? 0) + 1;
    if ($_SESSION[$schluessel] > $frei) { usleep(min(5, $_SESSION[$schluessel] - $frei) * 1000000); }
}

if ($aktion === 'me') {
    $u = aktueller_user();
    $loginFehler = $_SESSION['login_fehler'] ?? null;
    unset($_SESSION['login_fehler']);
    $csrf = csrf_token();
    session_freigeben();
    $nc = null;
    if ($u) {
        $row = db_eins('SELECT nc_login, nc_user_id, created_at FROM nc_verbindungen WHERE user_id = ?', [$u['id']]);
        $nc = $row ? ['verbunden' => true, 'login' => $row['nc_login'], 'user_id' => $row['nc_user_id'], 'seit' => $row['created_at']] : ['verbunden' => false];
    }
    json_antwort([
        'user' => $u ? [
            'id' => (int) $u['id'],
            'name' => $u['display_name'] ?: $u['username'],
            'email' => $u['email'],
            'admin' => $u['role'] === 'admin',
            'midata' => $u['midata_id'] !== null,
        ] : null,
        'csrf' => $csrf,
        'nextcloud' => $nc,
        'konfig' => [
            'midata' => env('MIDATA_CLIENT_ID') !== null && env('MIDATA_CLIENT_SECRET') !== null,
            'registrierung' => registrierung_modus(),
            'nc_url' => nc_basis(),
            'max_upload_mb' => (int) env('MAX_UPLOAD_MB', '20'),
            'app_name' => env('APP_NAME', 'Riko Budget'),
            'app_url' => env('APP_URL'),
        ],
        'login_fehler' => $loginFehler,
    ]);
}

if ($aktion === 'login' && methode() === 'POST') {
    csrf_pruefen();
    $e = eingabe();
    $name = trim((string) ($e['username'] ?? ''));
    $pw = (string) ($e['passwort'] ?? '');
    bremse('login_versuche');
    $u = null;
    if ($name !== '') {
        $u = db_eins('SELECT id, password_hash, aktiv, last_login FROM users WHERE username = ?', [$name]);
        if (!$u && str_contains($name, '@')) {
            // Anmeldung mit E-Mail (nur lokale Konten; E-Mail ist dort eindeutig)
            $u = db_eins('SELECT id, password_hash, aktiv, last_login FROM users WHERE email = ? AND password_hash IS NOT NULL ORDER BY id LIMIT 1', [$name]);
        }
    }
    if (!$u || !$u['password_hash'] || !password_verify($pw, $u['password_hash'])) {
        usleep(400000);
        fehler('Benutzername oder Passwort falsch', 401);
    }
    if (!(int) $u['aktiv']) {
        fehler($u['last_login'] === null
            ? 'Dein Zugang ist noch nicht freigeschaltet. Ein Admin muss ihn zuerst aktivieren.'
            : 'Dein Zugang wurde deaktiviert.', 403);
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $u['id'];
    $_SESSION['login_art'] = 'lokal';
    $_SESSION['login_versuche'] = 0;
    unset($_SESSION['csrf']);
    db_exec('UPDATE users SET last_login = ? WHERE id = ?', [jetzt(), $u['id']]);
    verlauf(null, (int) $u['id'], 'login', 'lokal');
    json_antwort(['ok' => true, 'csrf' => csrf_token()]);
}

if ($aktion === 'registrieren' && methode() === 'POST') {
    csrf_pruefen();
    $modus = registrierung_modus();
    if ($modus === 'aus') { fehler('Registrierung ist deaktiviert', 403); }
    $e = eingabe();
    // Honeypot: Feld ist für Menschen unsichtbar
    if (trim((string) ($e['website'] ?? '')) !== '') { usleep(800000); fehler('Registrierung fehlgeschlagen'); }
    bremse('registrier_versuche', 3);
    $name = trim((string) ($e['username'] ?? ''));
    $anzeige = trim(preg_replace('/\s+/u', ' ', (string) ($e['name'] ?? '')));
    $email = trim((string) ($e['email'] ?? ''));
    $pw = (string) ($e['passwort'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $name)) { fehler('Benutzername: 3–50 Zeichen (A–Z, 0–9, . _ -)'); }
    if ($anzeige === '' || mb_strlen($anzeige) > 100) { fehler('Bitte deinen Namen angeben (max. 100 Zeichen)'); }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) { fehler('Bitte eine gültige E-Mail-Adresse angeben'); }
    if (strlen($pw) < 10) { fehler('Passwort muss mindestens 10 Zeichen haben'); }
    if (isset($e['passwort2']) && (string) $e['passwort2'] !== $pw) { fehler('Die Passwörter stimmen nicht überein'); }
    if (db_eins('SELECT id FROM users WHERE username = ?', [$name])) { fehler('Dieser Benutzername ist schon vergeben'); }
    if (db_eins('SELECT id FROM users WHERE email = ? AND password_hash IS NOT NULL', [$email])) {
        fehler('Mit dieser E-Mail-Adresse gibt es schon ein Konto');
    }
    $sofort = $modus === 'offen';
    db_exec(
        'INSERT INTO users (username, password_hash, display_name, email, role, aktiv, created_at, last_login) VALUES (?,?,?,?,?,?,?,?)',
        [$name, password_hash($pw, PASSWORD_DEFAULT), $anzeige, $email, 'user', $sofort ? 1 : 0, jetzt(), $sofort ? jetzt() : null]
    );
    $id = (int) db()->lastInsertId();
    $_SESSION['registrier_versuche'] = 0;
    if (!$sofort) {
        verlauf(null, $id, 'registriert', 'lokal, wartet auf Freischaltung: ' . $anzeige);
        json_antwort(['ok' => true, 'freischaltung' => true]);
    }
    verlauf(null, $id, 'registriert', 'lokal: ' . $anzeige);
    session_regenerate_id(true);
    $_SESSION['user_id'] = $id;
    $_SESSION['login_art'] = 'lokal';
    unset($_SESSION['csrf']);
    verlauf(null, $id, 'login', 'lokal');
    json_antwort(['ok' => true, 'freischaltung' => false, 'csrf' => csrf_token()]);
}

if ($aktion === 'logout' && methode() === 'POST') {
    csrf_pruefen();
    $_SESSION = [];
    session_destroy();
    json_antwort(['ok' => true]);
}

if ($aktion === 'passwort' && methode() === 'POST') {
    $u = api_user();
    $e = eingabe();
    $row = db_eins('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
    if (!$row['password_hash'] || !password_verify((string) ($e['alt'] ?? ''), $row['password_hash'])) {
        fehler('Aktuelles Passwort ist falsch');
    }
    $neu = (string) ($e['neu'] ?? '');
    if (strlen($neu) < 10) { fehler('Neues Passwort muss mindestens 10 Zeichen haben'); }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($neu, PASSWORD_DEFAULT), $u['id']]);
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
