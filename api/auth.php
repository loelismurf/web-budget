<?php
/**
 * GET  ?aktion=me       -> aktueller User, CSRF-Token, Nextcloud-Status
 * POST ?aktion=login    -> lokaler Admin-Login {username, passwort}
 * POST ?aktion=logout
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/nextcloud.php';

$aktion = $_GET['aktion'] ?? 'me';
session_starten();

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
            'midata' => env('MIDATA_CLIENT_ID') !== null,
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
    // einfache Bremse gegen Durchprobieren
    $_SESSION['login_versuche'] = ($_SESSION['login_versuche'] ?? 0) + 1;
    if ($_SESSION['login_versuche'] > 5) { usleep(min(5, $_SESSION['login_versuche'] - 5) * 1000000); }
    $u = $name !== '' ? db_eins('SELECT id, password_hash, aktiv FROM users WHERE username = ?', [$name]) : null;
    if (!$u || !$u['password_hash'] || !password_verify($pw, $u['password_hash']) || !(int) $u['aktiv']) {
        usleep(400000);
        fehler('Benutzername oder Passwort falsch', 401);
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
