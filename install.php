<?php
/**
 * Installation / Migration (mehrfach gefahrlos ausfuehrbar):
 *  - erzeugt APP_KEY in der .env, falls leer
 *  - spielt schema.sql ein
 *  - legt den lokalen Admin aus ADMIN_USERNAME / ADMIN_PASSWORD an (falls noch nicht vorhanden)
 *
 * Schutz: HTTP Basic Auth mit DB_USER / DB_PASS aus der .env.
 * CLI:    php install.php
 */

declare(strict_types=1);

define('KEIN_JSON_FEHLERHANDLER', true);
require __DIR__ . '/includes/bootstrap.php';

$cli = PHP_SAPI === 'cli';
$meldungen = [];
$ok = true;

if (!$cli) {
    header('Content-Type: text/html; charset=utf-8');
    if (!is_file(APP_ROOT . '/.env')) {
        echo '<p>Bitte zuerst <code>.env.example</code> nach <code>.env</code> kopieren und ausfüllen.</p>';
        exit;
    }
    // Authorization-Header bei FastCGI (siehe .htaccess)
    if (empty($_SERVER['PHP_AUTH_USER']) && !empty($_SERVER['HTTP_AUTHORIZATION']) && str_starts_with($_SERVER['HTTP_AUTHORIZATION'], 'Basic ')) {
        [$_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']] = array_pad(explode(':', (string) base64_decode(substr($_SERVER['HTTP_AUTHORIZATION'], 6)), 2), 2, '');
    }
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW'] ?? '';
    if ($user === '' || !hash_equals((string) env('DB_USER', ''), $user) || !hash_equals((string) env('DB_PASS', ''), $pass)) {
        header('WWW-Authenticate: Basic realm="Riko Budget Installation (DB-Benutzer/Passwort)"');
        http_response_code(401);
        echo 'Anmeldung mit DB-Benutzer und DB-Passwort aus der .env erforderlich.';
        exit;
    }
}

// ------------------------------------------------------------------ APP_KEY
if (env('APP_KEY') === null) {
    $pfad = APP_ROOT . '/.env';
    $key = base64_encode(random_bytes(32));
    $inhalt = is_file($pfad) ? (string) file_get_contents($pfad) : '';
    if (is_writable($pfad)) {
        $inhalt = preg_match('/^APP_KEY=.*$/m', $inhalt) ? preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . $key, $inhalt) : rtrim($inhalt) . "\nAPP_KEY=$key\n";
        file_put_contents($pfad, $inhalt, LOCK_EX);
        $_ENV['APP_KEY'] = $key;
        $meldungen[] = ['ok', 'APP_KEY erzeugt und in .env gespeichert'];
    } else {
        $ok = false;
        $meldungen[] = ['fehler', ".env nicht beschreibbar – bitte manuell eintragen: APP_KEY=$key"];
    }
} else {
    $meldungen[] = ['ok', 'APP_KEY vorhanden'];
}

// ------------------------------------------------------------------ Schema
try {
    $sql = (string) file_get_contents(APP_ROOT . '/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->exec($stmt);
    }
    $meldungen[] = ['ok', 'Datenbankschema aktuell (' . count(db_alle('SHOW TABLES')) . ' Tabellen)'];
} catch (Throwable $e) {
    $ok = false;
    $meldungen[] = ['fehler', 'Datenbank: ' . $e->getMessage()];
}

// ------------------------------------------------------------------ Admin
if ($ok) {
    $name = env('ADMIN_USERNAME', 'admin');
    $pw = env('ADMIN_PASSWORD');
    if (db_eins('SELECT id FROM users WHERE username = ?', [$name])) {
        $meldungen[] = ['ok', "Lokaler Admin «{$name}» existiert"];
    } elseif ($pw === null || strlen($pw) < 10) {
        $ok = false;
        $meldungen[] = ['fehler', 'ADMIN_PASSWORD in .env fehlt oder ist kürzer als 10 Zeichen'];
    } else {
        db_exec('INSERT INTO users (username, password_hash, display_name, role, created_at) VALUES (?,?,?,?,?)',
            [$name, password_hash($pw, PASSWORD_DEFAULT), 'Administrator', 'admin', jetzt()]);
        $meldungen[] = ['ok', "Lokaler Admin «{$name}» angelegt – ADMIN_PASSWORD kann nun aus der .env entfernt werden"];
    }
}

// ------------------------------------------------------------------ Ausgabe
if ($cli) {
    foreach ($meldungen as [$s, $m]) { echo ($s === 'ok' ? '[OK]     ' : '[FEHLER] ') . $m . PHP_EOL; }
    exit($ok ? 0 : 1);
}
echo '<!doctype html><meta charset="utf-8"><title>Installation</title><style>body{font:15px system-ui;max-width:720px;margin:40px auto;padding:0 16px}li{margin:6px 0}.ok{color:#15803d}.fehler{color:#b91c1c}</style>';
echo '<h1>Riko Budget – Installation</h1><ul>';
foreach ($meldungen as [$s, $m]) { echo '<li class="' . $s . '">' . ($s === 'ok' ? '✔ ' : '✖ ') . htmlspecialchars($m) . '</li>'; }
echo '</ul>';
echo $ok ? '<p><strong>Fertig.</strong> Bitte <code>install.php</code> jetzt vom Server löschen und <a href="index.html">zur App</a> wechseln.</p>' : '<p>Bitte Fehler beheben und Seite neu laden.</p>';
