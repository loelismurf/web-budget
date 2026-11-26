<?php
/**
 * POST ?aktion=verbinden_start  -> Login Flow v2 starten, liefert {login_url}
 * POST ?aktion=verbinden_poll   -> {verbunden: bool}
 * POST ?aktion=trennen
 * GET  ?aktion=ordner&pfad=/    -> Unterordner + Rechte (fuer Ordnerauswahl)
 * POST ?aktion=ordner_anlegen   {pfad, name}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/nextcloud.php';

$aktion = $_GET['aktion'] ?? '';

try {
    if ($aktion === 'verbinden_start' && methode() === 'POST') {
        $u = api_user(true);
        $flow = nc_loginflow_starten();
        $_SESSION['nc_flow'] = ['token' => $flow['poll']['token'], 'endpoint' => $flow['poll']['endpoint'], 'start' => time()];
        session_freigeben();
        json_antwort(['login_url' => $flow['login']]);
    }

    if ($aktion === 'verbinden_poll' && methode() === 'POST') {
        $u = api_user(true);
        $flow = $_SESSION['nc_flow'] ?? null;
        if (!$flow || time() - $flow['start'] > 20 * 60) {
            unset($_SESSION['nc_flow']);
            fehler('Verbindungsversuch abgelaufen - bitte erneut starten', 410);
        }
        session_freigeben();
        $ergebnis = nc_loginflow_pollen($flow['endpoint'], $flow['token']);
        if ($ergebnis === null) { json_antwort(['verbunden' => false]); }
        $ncId = nc_benutzer_id($ergebnis['loginName'], $ergebnis['appPassword']);
        db_exec(
            'INSERT INTO nc_verbindungen (user_id, nc_login, nc_user_id, app_passwort, created_at) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE nc_login = VALUES(nc_login), nc_user_id = VALUES(nc_user_id), app_passwort = VALUES(app_passwort), created_at = VALUES(created_at)',
            [$u['id'], $ergebnis['loginName'], $ncId, verschluesseln($ergebnis['appPassword']), jetzt()]
        );
        db_exec('DELETE FROM budget_nc_pfade WHERE user_id = ?', [$u['id']]);
        session_starten();
        unset($_SESSION['nc_flow']);
        session_freigeben();
        verlauf(null, (int) $u['id'], 'nc_verbunden', $ncId);
        json_antwort(['verbunden' => true, 'user_id' => $ncId]);
    }

    if ($aktion === 'trennen' && methode() === 'POST') {
        $u = api_user();
        $v = nc_verbindung((int) $u['id']);
        if ($v) { nc_app_passwort_widerrufen($v); }
        db_exec('DELETE FROM nc_verbindungen WHERE user_id = ?', [$u['id']]);
        db_exec('DELETE FROM budget_nc_pfade WHERE user_id = ?', [$u['id']]);
        verlauf(null, (int) $u['id'], 'nc_getrennt');
        json_antwort(['ok' => true]);
    }

    if ($aktion === 'ordner') {
        $u = api_user();
        $v = nc_verbindung((int) $u['id']);
        if (!$v) { fehler('Nextcloud ist nicht verbunden', 409); }
        $pfad = nc_pfad_normalisieren((string) ($_GET['pfad'] ?? env('NC_STANDARD_PFAD', '/')));
        $liste = nc_propfind($v, $pfad, 1);
        if ($liste === null) { fehler('Ordner nicht gefunden oder kein Zugriff', 404); }
        $selbst = array_shift($liste);
        $ordner = array_values(array_filter($liste, static fn ($e) => $e['ordner']));
        usort($ordner, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        json_antwort([
            'pfad' => $selbst['pfad'],
            'fileid' => $selbst['fileid'],
            'schreiben' => $selbst['schreiben'],
            'ordner' => array_map(static fn ($e) => [
                'name' => $e['name'], 'pfad' => $e['pfad'], 'fileid' => $e['fileid'], 'schreiben' => $e['schreiben'],
                'geteilt' => str_contains($e['rechte'], 'S'),
            ], $ordner),
            'dateien' => count($liste) - count($ordner),
        ]);
    }

    if ($aktion === 'ordner_anlegen' && methode() === 'POST') {
        $u = api_user();
        $v = nc_verbindung((int) $u['id']);
        if (!$v) { fehler('Nextcloud ist nicht verbunden', 409); }
        $e = eingabe();
        $name = nc_dateiname((string) ($e['name'] ?? ''));
        $pfad = nc_pfad_normalisieren((string) ($e['pfad'] ?? '/') . '/' . $name);
        nc_ordner_anlegen($v, $pfad);
        $info = nc_propfind($v, $pfad, 0);
        json_antwort(['pfad' => $pfad, 'fileid' => $info[0]['fileid'] ?? null, 'schreiben' => $info[0]['schreiben'] ?? false]);
    }
} catch (NextcloudFehler $e) {
    fehler($e->getMessage(), $e->getCode() === 401 ? 409 : 502, ['nc_neu_verbinden' => $e->getCode() === 401]);
}

fehler('Unbekannte Aktion', 404);
