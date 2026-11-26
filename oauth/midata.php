<?php
/**
 * MiData (hitobito, db.scout.ch) OAuth2 Login.
 *  - Aufruf ohne ?code  -> Weiterleitung zu MiData
 *  - Aufruf mit ?code   -> Callback: Token holen, Profil laden, User anlegen/aktualisieren, einloggen
 *
 * Redirect-URI in MiData registrieren: <APP_URL>/oauth/midata.php  (oder MIDATA_REDIRECT_URI)
 */

declare(strict_types=1);

define('KEIN_JSON_FEHLERHANDLER', true);
require __DIR__ . '/../includes/bootstrap.php';

session_starten();

function midata_url(string $pfad): string
{
    return rtrim(env('MIDATA_URL', 'https://db.scout.ch'), '/') . $pfad;
}

function midata_redirect_uri(): string
{
    return env('MIDATA_REDIRECT_URI') ?? app_url('oauth/midata.php');
}

function zurueck_mit_fehler(string $meldung): never
{
    $_SESSION['login_fehler'] = $meldung;
    header('Location: ' . app_url('index.html#/login'));
    exit;
}

set_exception_handler(static function (Throwable $e): void {
    error_log('[riko-budget] MiData: ' . $e);
    zurueck_mit_fehler(app_debug() ? $e->getMessage() : 'Anmeldung über MiData fehlgeschlagen');
});

if (empty(env('MIDATA_CLIENT_ID')) || empty(env('MIDATA_CLIENT_SECRET'))) {
    zurueck_mit_fehler('MiData-Login ist nicht konfiguriert (MIDATA_CLIENT_ID / MIDATA_CLIENT_SECRET in .env)');
}

// ------------------------------------------------------------------ Schritt 1: Weiterleitung
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    $_SESSION['oauth_state'] = bin2hex(random_bytes(16));
    $params = [
        'response_type' => 'code',
        'client_id' => env('MIDATA_CLIENT_ID'),
        'redirect_uri' => midata_redirect_uri(),
        'scope' => env('MIDATA_SCOPE', 'with_roles'),
        'state' => $_SESSION['oauth_state'],
    ];
    header('Location: ' . midata_url('/oauth/authorize') . '?' . http_build_query($params));
    exit;
}

// ------------------------------------------------------------------ Schritt 2: Callback
if (isset($_GET['error'])) {
    zurueck_mit_fehler('MiData-Anmeldung abgebrochen: ' . (string) ($_GET['error_description'] ?? $_GET['error']));
}
$state = (string) ($_GET['state'] ?? '');
if (empty($_SESSION['oauth_state']) || !hash_equals($_SESSION['oauth_state'], $state)) {
    zurueck_mit_fehler('Ungültiger Anmeldestatus - bitte erneut versuchen');
}
unset($_SESSION['oauth_state']);

$r = http_anfrage('POST', midata_url('/oauth/token'), [
    'headers' => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
    'body' => http_build_query([
        'grant_type' => 'authorization_code',
        'code' => (string) $_GET['code'],
        'redirect_uri' => midata_redirect_uri(),
        'client_id' => env('MIDATA_CLIENT_ID'),
        'client_secret' => env('MIDATA_CLIENT_SECRET'),
    ]),
]);
$token = json_decode($r['body'], true);
if ($r['status'] !== 200 || empty($token['access_token'])) {
    throw new RuntimeException('Token-Abruf fehlgeschlagen (HTTP ' . $r['status'] . ')');
}

$r = http_anfrage('GET', midata_url('/oauth/profile'), [
    'headers' => [
        'Authorization: Bearer ' . $token['access_token'],
        'X-Scope: ' . env('MIDATA_PROFIL_SCOPE', 'with_roles'),
        'Accept: application/json',
    ],
]);
$profil = json_decode($r['body'], true);
if ($r['status'] !== 200 || empty($profil['id'])) {
    throw new RuntimeException('Profil-Abruf fehlgeschlagen (HTTP ' . $r['status'] . ')');
}

$midataId = (int) $profil['id'];
$rollen = is_array($profil['roles'] ?? null) ? $profil['roles'] : [];

// Optional: nur Mitglieder bestimmter Gruppen zulassen
$erlaubt = array_filter(array_map('trim', explode(',', env('MIDATA_ERLAUBTE_GRUPPEN', ''))));
$adminIds = array_filter(array_map('trim', explode(',', env('MIDATA_ADMIN_IDS', ''))));
if ($erlaubt && !in_array((string) $midataId, $adminIds, true)) {
    if (!isset($profil['roles'])) {
        // Profil ohne Rollen (Scope "with_roles" nicht freigegeben) - Gruppenfilter kann nicht greifen
        zurueck_mit_fehler('MiData liefert keine Rollen (Scope «with_roles» fehlt). Admin: MIDATA_ERLAUBTE_GRUPPEN leeren und MIDATA_FREISCHALTUNG=1 verwenden.');
    }
    $ok = false;
    foreach ($rollen as $rolle) {
        foreach (['group_id', 'layer_group_id'] as $feld) {
            if (isset($rolle[$feld]) && in_array((string) $rolle[$feld], $erlaubt, true)) { $ok = true; }
        }
    }
    if (!$ok) {
        zurueck_mit_fehler('Dein MiData-Konto hat keine Rolle in einer berechtigten Gruppe. Bitte melde dich bei der Abteilungsleitung.');
    }
}

$name = trim((string) ($profil['nickname'] ?? ''));
$voll = trim(((string) ($profil['first_name'] ?? '')) . ' ' . ((string) ($profil['last_name'] ?? '')));
$anzeige = $name !== '' ? ($voll !== '' ? "$name ($voll)" : $name) : ($voll !== '' ? $voll : 'MiData #' . $midataId);
$rollenKurz = array_map(static fn ($r) => [
    'group_id' => $r['group_id'] ?? null,
    'group_name' => $r['group_name'] ?? null,
    'role' => $r['role_name'] ?? ($r['role_class'] ?? null),
], $rollen);

$user = db_eins('SELECT id, aktiv, role, last_login FROM users WHERE midata_id = ?', [$midataId]);
if ($user) {
    if (!(int) $user['aktiv']) {
        zurueck_mit_fehler($user['last_login'] === null
            ? 'Dein Zugang ist noch nicht freigeschaltet. Bitte melde dich bei der Abteilungsleitung.'
            : 'Dein Zugang wurde deaktiviert.');
    }
    db_exec(
        'UPDATE users SET display_name = ?, email = ?, midata_rollen = ?, last_login = ?' . (in_array((string) $midataId, $adminIds, true) ? ", role = 'admin'" : '') . ' WHERE id = ?',
        [$anzeige, $profil['email'] ?? null, json_encode($rollenKurz, JSON_UNESCAPED_UNICODE), jetzt(), $user['id']]
    );
    $userId = (int) $user['id'];
} else {
    $istAdmin = in_array((string) $midataId, $adminIds, true);
    // Optional: neue Personen muessen von einem Admin freigeschaltet werden (Ersatz fuer den Gruppenfilter)
    $freischaltung = env('MIDATA_FREISCHALTUNG', '0') === '1' && !$istAdmin;
    db_exec(
        'INSERT INTO users (midata_id, display_name, email, role, aktiv, midata_rollen, created_at, last_login) VALUES (?,?,?,?,?,?,?,?)',
        [$midataId, $anzeige, $profil['email'] ?? null, $istAdmin ? 'admin' : 'user', $freischaltung ? 0 : 1, json_encode($rollenKurz, JSON_UNESCAPED_UNICODE), jetzt(), $freischaltung ? null : jetzt()]
    );
    $userId = (int) db()->lastInsertId();
    if ($freischaltung) {
        verlauf(null, $userId, 'registriert', 'wartet auf Freischaltung: ' . $anzeige);
        zurueck_mit_fehler('Danke, ' . ($name !== '' ? $name : $anzeige) . '! Dein Zugang wurde angelegt und muss noch von einem Admin freigeschaltet werden.');
    }
}

session_regenerate_id(true);
$_SESSION['user_id'] = $userId;
$_SESSION['login_art'] = 'midata';
unset($_SESSION['csrf']);
verlauf(null, $userId, 'login', 'MiData');

header('Location: ' . app_url('index.html'));
exit;
