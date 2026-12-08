<?php
/**
 * Nur Admin.
 * GET  ?aktion=users
 * POST ?aktion=user_setzen   {id, role?, aktiv?}
 * POST ?aktion=user_anlegen  {username, passwort, name}   (lokaler Login, z.B. weiterer Admin)
 * GET  ?aktion=system
 * GET  ?aktion=papierkorb
 * POST ?aktion=wiederherstellen {id}
 * GET  ?aktion=verlauf
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/nextcloud.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_admin();

if ($aktion === 'users') {
    $rows = db_alle('SELECT u.id, u.midata_id, u.username, u.display_name, u.email, u.role, u.aktiv, u.created_at, u.last_login, u.midata_rollen,
                            n.nc_user_id
                     FROM users u LEFT JOIN nc_verbindungen n ON n.user_id = u.id ORDER BY (u.aktiv = 0 AND u.last_login IS NULL) DESC, u.last_login IS NULL, u.last_login DESC');
    foreach ($rows as &$r) {
        $r['midata_rollen'] = json_decode((string) $r['midata_rollen'], true) ?: [];
        $r['aktiv'] = (bool) $r['aktiv'];
    }
    json_antwort(['users' => $rows]);
}

if ($aktion === 'user_setzen' && methode() === 'POST') {
    $e = eingabe();
    $id = (int) ($e['id'] ?? 0);
    if ($id === (int) $u['id']) { fehler('Eigenen Zugang bitte nicht hier ändern'); }
    if (isset($e['role'])) {
        db_exec('UPDATE users SET role = ? WHERE id = ?', [$e['role'] === 'admin' ? 'admin' : 'user', $id]);
    }
    if (isset($e['aktiv'])) {
        db_exec('UPDATE users SET aktiv = ? WHERE id = ?', [$e['aktiv'] ? 1 : 0, $id]);
    }
    verlauf(null, (int) $u['id'], 'admin_user', json_encode($e));
    json_antwort(['ok' => true]);
}

if ($aktion === 'user_anlegen' && methode() === 'POST') {
    $e = eingabe();
    $name = trim((string) ($e['username'] ?? ''));
    $pw = (string) ($e['passwort'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $name)) { fehler('Benutzername: 3-50 Zeichen (A-Z, 0-9, . _ -)'); }
    if (strlen($pw) < 10) { fehler('Passwort muss mindestens 10 Zeichen haben'); }
    if (db_eins('SELECT id FROM users WHERE username = ?', [$name])) { fehler('Benutzername existiert bereits'); }
    db_exec('INSERT INTO users (username, password_hash, display_name, role, created_at) VALUES (?,?,?,?,?)',
        [$name, password_hash($pw, PASSWORD_DEFAULT), trim((string) ($e['name'] ?? $name)) ?: $name, 'admin', jetzt()]);
    json_antwort(['ok' => true]);
}

if ($aktion === 'system') {
    $checks = [];
    $checks[] = ['PHP-Version ≥ 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION];
    foreach (['curl', 'openssl', 'pdo_mysql', 'mbstring', 'dom', 'fileinfo', 'zlib'] as $ext) {
        $checks[] = ["PHP-Erweiterung $ext", extension_loaded($ext), extension_loaded($ext) ? 'ok' : 'fehlt'];
    }
    $checks[] = ['APP_KEY gesetzt', (function () { try { app_schluessel(); return true; } catch (Throwable $e) { return false; } })(), ''];
    $midataAn = env('MIDATA_CLIENT_ID') !== null && env('MIDATA_CLIENT_SECRET') !== null;
    $checks[] = ['MiData-Login (optional)', true, $midataAn ? 'aktiv – ' . env('MIDATA_URL', 'https://db.scout.ch') : 'nicht konfiguriert (MIDATA_CLIENT_ID / MIDATA_CLIENT_SECRET leer)'];
    $reg = strtolower((string) env('REGISTRIERUNG', 'freischaltung'));
    $checks[] = ['Registrierung lokaler Konten', true, ['offen' => 'offen – neue Konten sind sofort aktiv', 'aus' => 'aus – nur Admins legen Konten an'][$reg] ?? 'mit Freischaltung durch Admin'];
    $checks[] = ['APP_URL gesetzt', env('APP_URL') !== null, env('APP_URL', '(automatisch: ' . app_url() . ')')];
    try {
        $r = http_anfrage('GET', nc_basis() . '/status.php', ['timeout' => 8]);
        $s = json_decode($r['body'], true);
        $checks[] = ['Nextcloud erreichbar', $r['status'] === 200 && !empty($s['installed']), nc_basis() . ' – Version ' . ($s['versionstring'] ?? '?')];
    } catch (Throwable $e) {
        $checks[] = ['Nextcloud erreichbar', false, $e->getMessage()];
    }
    $checks[] = ['upload_max_filesize', true, ini_get('upload_max_filesize') . ' (post_max_size ' . ini_get('post_max_size') . ', App-Limit ' . env('MAX_UPLOAD_MB', '20') . ' MB)'];
    $checks[] = ['install.php entfernt', !is_file(APP_ROOT . '/install.php'), is_file(APP_ROOT . '/install.php') ? 'bitte nach der Installation löschen' : 'ok'];
    json_antwort(['checks' => array_map(static fn ($c) => ['name' => $c[0], 'ok' => (bool) $c[1], 'info' => $c[2]], $checks)]);
}

if ($aktion === 'papierkorb') {
    json_antwort(['budgets' => db_alle('SELECT id, name, updated_at FROM budgets WHERE geloescht = 1 ORDER BY updated_at DESC')]);
}

if ($aktion === 'wiederherstellen' && methode() === 'POST') {
    $id = (int) (eingabe()['id'] ?? 0);
    db_exec('UPDATE budgets SET geloescht = 0 WHERE id = ?', [$id]);
    verlauf($id, (int) $u['id'], 'wiederhergestellt');
    json_antwort(['ok' => true]);
}

if ($aktion === 'verlauf') {
    json_antwort(['verlauf' => db_alle(
        'SELECT v.id, v.aktion, v.details, v.created_at, u.display_name AS user, b.name AS budget
         FROM verlauf v LEFT JOIN users u ON u.id = v.user_id LEFT JOIN budgets b ON b.id = v.budget_id
         ORDER BY v.id DESC LIMIT 300'
    )]);
}

fehler('Unbekannte Aktion', 404);
