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

/**
 * Scope fuer GET /oauth/profile. hitobito wertet X-Scope als GENAU EINEN Scope aus
 * (with_roles, name oder email); mehrere Werte ("openid email name") ergeben 403.
 * Gewaehlt wird der ergiebigste Scope, der konfiguriert und im Token auch gewaehrt ist.
 */
function midata_profil_scope(?string $tokenScope): string
{
    $liste = static fn (?string $s): array => array_values(array_filter(preg_split('/[\s,]+/', (string) $s) ?: []));
    $gewuenscht = $liste(env('MIDATA_PROFIL_SCOPE', env('MIDATA_SCOPE', 'with_roles')));
    $gewaehrt = $liste($tokenScope ?? env('MIDATA_SCOPE', 'with_roles'));
    foreach (['with_roles', 'name', 'email'] as $s) {
        if (in_array($s, $gewuenscht, true) && in_array($s, $gewaehrt, true)) { return $s; }
    }
    foreach (['with_roles', 'name', 'email'] as $s) {
        if (in_array($s, $gewaehrt, true)) { return $s; }
    }
    return ''; // ohne X-Scope liefert MiData nur id und email
}

/** Kurze, unbedenkliche Fehlerangabe aus einer MiData-Antwort (z.B. "invalid_grant"). */
function midata_fehlertext(array $r): string
{
    $j = json_decode($r['body'], true);
    $text = is_array($j) ? (string) ($j['error_description'] ?? $j['error'] ?? '') : '';
    return 'HTTP ' . $r['status'] . ($text !== '' ? ', ' . mb_substr($text, 0, 200) : '');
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
    error_log('[riko-budget] MiData Token: ' . $r['status'] . ' ' . mb_substr($r['body'], 0, 500));
    zurueck_mit_fehler('Anmeldung über MiData fehlgeschlagen (Token: ' . midata_fehlertext($r) . ')');
}

$profilScope = midata_profil_scope(isset($token['scope']) ? (string) $token['scope'] : null);
$kopf = ['Authorization: Bearer ' . $token['access_token'], 'Accept: application/json'];
if ($profilScope !== '') { $kopf[] = 'X-Scope: ' . $profilScope; }
$r = http_anfrage('GET', midata_url('/oauth/profile'), ['headers' => $kopf]);
$profil = json_decode($r['body'], true);
if ($r['status'] !== 200 || empty($profil['id'])) {
    error_log('[riko-budget] MiData Profil (X-Scope ' . $profilScope . '): ' . $r['status'] . ' ' . mb_substr($r['body'], 0, 500));
    zurueck_mit_fehler('Anmeldung über MiData fehlgeschlagen (Profil mit Scope «' . $profilScope . '»: ' . midata_fehlertext($r) . ')');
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
