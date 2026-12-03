<?php
/**
 * Gemeinsamer Einstieg fuer alle PHP-Endpunkte:
 * .env laden, Fehlerbehandlung, Session, DB, JSON-Antworten, Auth, CSRF, Verschluesselung.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// ---------------------------------------------------------------- .env
function env_laden(string $pfad): void
{
    if (!is_file($pfad)) { return; }
    foreach (file($pfad, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $zeile) {
        $zeile = trim($zeile);
        if ($zeile === '' || $zeile[0] === '#' || !str_contains($zeile, '=')) { continue; }
        [$k, $v] = explode('=', $zeile, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && $v[0] === $v[-1] && ($v[0] === '"' || $v[0] === "'")) { $v = substr($v, 1, -1); }
        if ($k !== '') { $_ENV[$k] = $v; }
    }
}

function env(string $k, ?string $default = null): ?string
{
    $v = $_ENV[$k] ?? getenv($k);
    return ($v === false || $v === null || $v === '') ? $default : (string) $v;
}

env_laden(APP_ROOT . '/.env');

function app_url(string $pfad = ''): string
{
    $basis = env('APP_URL');
    if ($basis === null) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $dir = preg_replace('#/(api|oauth)$#', '', $dir);
        $basis = ($https ? 'https' : 'http') . '://' . $host . $dir;
    }
    return rtrim($basis, '/') . '/' . ltrim($pfad, '/');
}

// ---------------------------------------------------------------- Fehler / JSON
function json_antwort($daten, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function fehler(string $meldung, int $status = 400, array $extra = []): never
{
    json_antwort(['fehler' => $meldung] + $extra, $status);
}

function eingabe(): array
{
    static $daten = null;
    if ($daten !== null) { return $daten; }
    $roh = file_get_contents('php://input');
    $json = $roh ? json_decode($roh, true) : null;
    $daten = is_array($json) ? $json : $_POST;
    return $daten;
}

function methode(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function app_debug(): bool
{
    return env('APP_DEBUG', '0') === '1';
}

if (!defined('KEIN_JSON_FEHLERHANDLER')) {
    set_exception_handler(static function (Throwable $e): void {
        error_log('[riko-budget] ' . $e);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['fehler' => app_debug() ? $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() : 'Interner Fehler'], JSON_UNESCAPED_UNICODE);
    });
}

// ---------------------------------------------------------------- DB
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST', 'localhost'),
            env('DB_PORT', '3306'),
            env('DB_NAME', '')
        );
        $pdo = new PDO($dsn, env('DB_USER', ''), env('DB_PASS', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

function db_eins(string $sql, array $p = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function db_alle(string $sql, array $p = []): array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

function db_exec(string $sql, array $p = []): int
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->rowCount();
}

function jetzt(): string
{
    return gmdate('Y-m-d H:i:s');
}

// ---------------------------------------------------------------- Session
function session_starten(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    // "secure" nach der TATSAECHLICHEN Verbindung setzen (nicht nach APP_URL): Ein Secure-Cookie
    // auf einer http-Seite verwirft der Browser -> jede Anfrage neue Session -> CSRF-Fehler beim Login.
    session_name(env('SESSION_NAME', 'rikobudget'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => anfrage_ist_https(),
        'httponly' => true,
        'samesite' => 'Lax', // Lax ist noetig, damit der OAuth-Redirect von MiData die Session mitbringt
    ]);
    // Faellt der Standard-Sessionordner aus (nicht beschreibbar), eigenen Ordner verwenden
    $pfad = session_save_path();
    $ordner = $pfad !== '' ? preg_replace('/^.*;/', '', $pfad) : sys_get_temp_dir();
    if (!is_dir($ordner) || !is_writable($ordner)) {
        $eigen = APP_ROOT . '/tmp/sessions';
        if (!is_dir($eigen)) { @mkdir($eigen, 0700, true); }
        if (is_writable($eigen)) { session_save_path($eigen); }
    }
    session_start();
}

function anfrage_ist_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/** Session-Sperre frueh freigeben (parallele Requests blockieren sich sonst). */
function session_freigeben(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    session_starten();
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}

function csrf_pruefen(): void
{
    if (in_array(methode(), ['GET', 'HEAD', 'OPTIONS'], true)) { return; }
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (empty($_SESSION['csrf'])) {
        // Keine Session vorhanden: Cookie kam nicht an (http statt https, Cookies blockiert) oder Session abgelaufen
        fehler(
            'Sitzung nicht gefunden. Bitte Seite neu laden' . (anfrage_ist_https() ? '' : ' und über https:// aufrufen') . ' – und Cookies für diese Seite erlauben.',
            403,
            ['csrf' => true, 'keine_session' => true]
        );
    }
    if (!hash_equals($_SESSION['csrf'], (string) $token)) {
        fehler('Sitzung abgelaufen - bitte Aktion wiederholen', 403, ['csrf' => true]);
    }
}

// ---------------------------------------------------------------- Auth
function aktueller_user(): ?array
{
    static $user = false;
    if ($user !== false) { return $user; }
    session_starten();
    $id = (int) ($_SESSION['user_id'] ?? 0);
    $user = $id ? db_eins('SELECT id, midata_id, username, display_name, email, role, aktiv FROM users WHERE id = ?', [$id]) : null;
    if ($user && !(int) $user['aktiv']) { $user = null; }
    return $user;
}

/** Fuer API-Endpunkte: eingeloggt + CSRF; gibt User zurueck, Session danach freigegeben. */
function api_user(bool $sessionOffenLassen = false): array
{
    session_starten();
    $u = aktueller_user();
    if (!$u) { fehler('Nicht angemeldet', 401); }
    csrf_pruefen();
    if (!$sessionOffenLassen) { session_freigeben(); }
    return $u;
}

function api_admin(bool $sessionOffenLassen = false): array
{
    $u = api_user($sessionOffenLassen);
    if ($u['role'] !== 'admin') { fehler('Nur für Administratoren', 403); }
    return $u;
}

function ist_admin(array $u): bool
{
    return ($u['role'] ?? '') === 'admin';
}

function verlauf(?int $budgetId, ?int $userId, string $aktion, $details = null): void
{
    db_exec(
        'INSERT INTO verlauf (budget_id, user_id, aktion, details, created_at) VALUES (?,?,?,?,?)',
        [$budgetId, $userId, $aktion, is_string($details) || $details === null ? $details : json_encode($details, JSON_UNESCAPED_UNICODE), jetzt()]
    );
}

// ---------------------------------------------------------------- Verschluesselung (App-Passwoerter)
function app_schluessel(): string
{
    $k = env('APP_KEY', '');
    $roh = base64_decode($k, true);
    if ($roh === false || strlen($roh) < 32) {
        throw new RuntimeException('APP_KEY fehlt oder ist ungültig (.env) - install.php ausführen');
    }
    return substr($roh, 0, 32);
}

function verschluesseln(string $klar): string
{
    $iv = random_bytes(12);
    $tag = '';
    $c = openssl_encrypt($klar, 'aes-256-gcm', app_schluessel(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $c);
}

function entschluesseln(string $geheim): string
{
    if (!str_starts_with($geheim, 'v1:')) { throw new RuntimeException('Unbekanntes Format'); }
    $roh = base64_decode(substr($geheim, 3), true);
    $klar = openssl_decrypt(substr($roh, 28), 'aes-256-gcm', app_schluessel(), OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, 12, 16));
    if ($klar === false) { throw new RuntimeException('Entschlüsselung fehlgeschlagen (APP_KEY geändert?)'); }
    return $klar;
}

// ---------------------------------------------------------------- HTTP (cURL)
/**
 * Einfacher HTTP-Client. Gibt ['status'=>int, 'body'=>string, 'headers'=>array] zurueck.
 * $optionen: headers (array), body (string), auth ([user, pass]), timeout (int), datei (Pfad fuer PUT-Upload)
 */
function http_anfrage(string $methode, string $url, array $optionen = []): array
{
    $ch = curl_init($url);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $methode,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $optionen['timeout'] ?? 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'riko-budget/1.0',
        CURLOPT_HTTPHEADER => $optionen['headers'] ?? [],
        CURLOPT_HEADERFUNCTION => static function ($ch, string $zeile) use (&$headers): int {
            $teile = explode(':', $zeile, 2);
            if (count($teile) === 2) { $headers[strtolower(trim($teile[0]))] = trim($teile[1]); }
            return strlen($zeile);
        },
    ]);
    if (isset($optionen['auth'])) {
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $optionen['auth'][0] . ':' . $optionen['auth'][1]);
    }
    $fh = null;
    if (isset($optionen['datei'])) {
        $fh = fopen($optionen['datei'], 'rb');
        curl_setopt($ch, CURLOPT_UPLOAD, true);
        curl_setopt($ch, CURLOPT_INFILE, $fh);
        curl_setopt($ch, CURLOPT_INFILESIZE, filesize($optionen['datei']));
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $methode);
    } elseif (array_key_exists('body', $optionen)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $optionen['body']);
    }
    if (isset($optionen['ziel'])) {
        // Antwort direkt in Datei-Handle streamen (Downloads)
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_FILE, $optionen['ziel']);
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($fh) { fclose($fh); }
    if ($body === false) {
        throw new RuntimeException('Verbindung fehlgeschlagen: ' . $err);
    }
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'headers' => $headers];
}
