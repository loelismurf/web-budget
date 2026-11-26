<?php
/**
 * Nextcloud-Anbindung (cloud.pfadiaargau.ch)
 *
 * Authentisierung: Nextcloud "Login Flow v2". Der User meldet sich in einem Popup
 * direkt bei Nextcloud an (dort wie gewohnt per MiData) und gibt dem Tool Zugriff;
 * Nextcloud liefert ein App-Passwort, das verschluesselt in nc_verbindungen liegt.
 * Damit gelten fuer jede Aktion exakt die Nextcloud-Rechte des Users.
 *
 * Budgetordner werden ueber ihre oc:fileid identifiziert, da ein geteilter Ordner
 * bei jedem User an einem anderen Pfad liegen kann. Der pro User aufgeloeste Pfad
 * wird in budget_nc_pfade zwischengespeichert.
 */

declare(strict_types=1);

const NC_CACHE_SEKUNDEN = 300;

final class NextcloudFehler extends RuntimeException {}

function nc_basis(): string
{
    return rtrim(env('NC_URL', 'https://cloud.pfadiaargau.ch'), '/');
}

// ------------------------------------------------------------------ Login Flow v2
function nc_loginflow_starten(): array
{
    $r = http_anfrage('POST', nc_basis() . '/index.php/login/v2', ['body' => '', 'headers' => ['Accept: application/json']]);
    $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || empty($j['login']) || empty($j['poll']['token'])) {
        throw new NextcloudFehler('Nextcloud Login Flow konnte nicht gestartet werden (HTTP ' . $r['status'] . ')');
    }
    return $j;
}

/** null = noch nicht bestaetigt, sonst ['server','loginName','appPassword'] */
function nc_loginflow_pollen(string $endpoint, string $token): ?array
{
    if (!str_starts_with($endpoint, nc_basis() . '/')) {
        throw new NextcloudFehler('Ungültiger Poll-Endpunkt');
    }
    $r = http_anfrage('POST', $endpoint, ['body' => http_build_query(['token' => $token]), 'timeout' => 15]);
    if ($r['status'] === 404) { return null; }
    $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || empty($j['appPassword'])) {
        throw new NextcloudFehler('Nextcloud-Anmeldung fehlgeschlagen (HTTP ' . $r['status'] . ')');
    }
    return $j;
}

function nc_benutzer_id(string $login, string $passwort): string
{
    $r = http_anfrage('GET', nc_basis() . '/ocs/v2.php/cloud/user?format=json', [
        'auth' => [$login, $passwort],
        'headers' => ['OCS-APIRequest: true', 'Accept: application/json'],
    ]);
    $j = json_decode($r['body'], true);
    $id = $j['ocs']['data']['id'] ?? null;
    if ($r['status'] !== 200 || !is_string($id) || $id === '') {
        throw new NextcloudFehler('Nextcloud-Benutzer konnte nicht ermittelt werden (HTTP ' . $r['status'] . ')');
    }
    return $id;
}

function nc_app_passwort_widerrufen(array $v): void
{
    try {
        http_anfrage('DELETE', nc_basis() . '/ocs/v2.php/core/apppassword', [
            'auth' => [$v['login'], $v['passwort']],
            'headers' => ['OCS-APIRequest: true'],
            'timeout' => 10,
        ]);
    } catch (Throwable $e) {
        // egal - lokal wird die Verbindung trotzdem geloescht
    }
}

/** Verbindung eines Users oder null. */
function nc_verbindung(int $userId): ?array
{
    $row = db_eins('SELECT nc_login, nc_user_id, app_passwort FROM nc_verbindungen WHERE user_id = ?', [$userId]);
    if (!$row) { return null; }
    try {
        return ['login' => $row['nc_login'], 'user_id' => $row['nc_user_id'], 'passwort' => entschluesseln($row['app_passwort'])];
    } catch (Throwable $e) {
        return null;
    }
}

// ------------------------------------------------------------------ WebDAV
function nc_pfad_normalisieren(string $pfad): string
{
    $teile = [];
    foreach (explode('/', str_replace('\\', '/', $pfad)) as $t) {
        if ($t === '' || $t === '.') { continue; }
        if ($t === '..') { throw new NextcloudFehler('Ungültiger Pfad'); }
        $teile[] = $t;
    }
    return '/' . implode('/', $teile);
}

function nc_dav_basis(array $v): string
{
    return nc_basis() . '/remote.php/dav/files/' . rawurlencode($v['user_id']);
}

function nc_dav_url(array $v, string $pfad): string
{
    $pfad = nc_pfad_normalisieren($pfad);
    $enc = implode('/', array_map('rawurlencode', explode('/', $pfad)));
    return nc_dav_basis($v) . $enc;
}

function nc_dav(array $v, string $methode, string $pfad, array $optionen = []): array
{
    $optionen['auth'] = [$v['login'], $v['passwort']];
    $r = http_anfrage($methode, nc_dav_url($v, $pfad), $optionen);
    if ($r['status'] === 401) {
        throw new NextcloudFehler('Nextcloud-Verbindung ungültig oder widerrufen - bitte neu verbinden', 401);
    }
    return $r;
}

const NC_PROPFIND_BODY = '<?xml version="1.0" encoding="UTF-8"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:prop>
    <d:resourcetype/><d:getlastmodified/><d:getcontentlength/><d:getcontenttype/>
    <oc:fileid/><oc:permissions/><oc:size/>
  </d:prop>
</d:propfind>';

/** Liste von Eintraegen; erster Eintrag = $pfad selbst. null wenn nicht gefunden. */
function nc_propfind(array $v, string $pfad, int $tiefe = 1): ?array
{
    $r = nc_dav($v, 'PROPFIND', $pfad, [
        'headers' => ['Depth: ' . $tiefe, 'Content-Type: application/xml; charset=utf-8'],
        'body' => NC_PROPFIND_BODY,
    ]);
    if ($r['status'] === 404 || $r['status'] === 403) { return null; }
    if ($r['status'] !== 207) { throw new NextcloudFehler('PROPFIND fehlgeschlagen (HTTP ' . $r['status'] . ')'); }
    return nc_multistatus_parsen($r['body'], $v);
}

function nc_multistatus_parsen(string $xml, array $v): array
{
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml, LIBXML_NONET)) { throw new NextcloudFehler('Ungültige WebDAV-Antwort'); }
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('d', 'DAV:');
    $xp->registerNamespace('oc', 'http://owncloud.org/ns');
    $praefix = parse_url(nc_dav_basis($v), PHP_URL_PATH);
    $praefixDekodiert = rawurldecode($praefix);
    $liste = [];
    foreach ($xp->query('/d:multistatus/d:response') as $resp) {
        $href = rawurldecode((string) $xp->evaluate('string(d:href)', $resp));
        $rel = str_starts_with($href, $praefixDekodiert) ? substr($href, strlen($praefixDekodiert)) : $href;
        $rel = '/' . trim($rel, '/');
        $prop = null;
        foreach ($xp->query('d:propstat', $resp) as $ps) {
            if (str_contains((string) $xp->evaluate('string(d:status)', $ps), '200')) { $prop = $xp->query('d:prop', $ps)->item(0); }
        }
        if (!$prop) { continue; }
        $istOrdner = $xp->query('d:resourcetype/d:collection', $prop)->length > 0;
        $rechte = (string) $xp->evaluate('string(oc:permissions)', $prop);
        $liste[] = [
            'pfad' => $rel,
            'name' => $rel === '/' ? '' : basename($rel),
            'ordner' => $istOrdner,
            'fileid' => (string) $xp->evaluate('string(oc:fileid)', $prop),
            'rechte' => $rechte,
            'schreiben' => nc_rechte_schreiben($rechte, $istOrdner),
            'groesse' => (int) ($istOrdner ? $xp->evaluate('string(oc:size)', $prop) : $xp->evaluate('string(d:getcontentlength)', $prop)),
            'geaendert' => (string) $xp->evaluate('string(d:getlastmodified)', $prop),
            'typ' => (string) $xp->evaluate('string(d:getcontenttype)', $prop),
        ];
    }
    return $liste;
}

/** Ordner: neue Dateien anlegen (C) noetig. Datei: schreiben (W). */
function nc_rechte_schreiben(string $rechte, bool $ordner): bool
{
    return $ordner ? str_contains($rechte, 'C') : str_contains($rechte, 'W');
}

function nc_ordner_anlegen(array $v, string $pfad): void
{
    $r = nc_dav($v, 'MKCOL', $pfad);
    if ($r['status'] !== 201 && $r['status'] !== 405) { // 405 = existiert bereits
        throw new NextcloudFehler('Ordner konnte nicht angelegt werden (HTTP ' . $r['status'] . ')');
    }
}

function nc_hochladen(array $v, string $pfad, string $inhalt, string $mime = 'application/octet-stream'): void
{
    $r = nc_dav($v, 'PUT', $pfad, ['body' => $inhalt, 'headers' => ['Content-Type: ' . $mime], 'timeout' => 120]);
    if (!in_array($r['status'], [200, 201, 204], true)) {
        throw new NextcloudFehler(nc_status_text($r['status'], 'Upload'));
    }
}

function nc_hochladen_datei(array $v, string $pfad, string $lokal, string $mime = 'application/octet-stream'): void
{
    $r = nc_dav($v, 'PUT', $pfad, ['datei' => $lokal, 'headers' => ['Content-Type: ' . $mime], 'timeout' => 300]);
    if (!in_array($r['status'], [200, 201, 204], true)) {
        throw new NextcloudFehler(nc_status_text($r['status'], 'Upload'));
    }
}

function nc_loeschen(array $v, string $pfad): void
{
    $r = nc_dav($v, 'DELETE', $pfad);
    if (!in_array($r['status'], [200, 204, 404], true)) {
        throw new NextcloudFehler(nc_status_text($r['status'], 'Löschen'));
    }
}

function nc_verschieben(array $v, string $von, string $nach): void
{
    $r = nc_dav($v, 'MOVE', $von, ['headers' => ['Destination: ' . nc_dav_url($v, $nach), 'Overwrite: F']]);
    if (!in_array($r['status'], [201, 204], true)) {
        throw new NextcloudFehler(nc_status_text($r['status'], 'Umbenennen'));
    }
}

/** Datei direkt an den Browser streamen. */
function nc_herunterladen_an_browser(array $v, string $pfad, string $dateiname, string $mime, bool $inline): void
{
    $tmp = tmpfile();
    $r = nc_dav($v, 'GET', $pfad, ['ziel' => $tmp, 'timeout' => 120]);
    if ($r['status'] !== 200) {
        fclose($tmp);
        fehler(nc_status_text($r['status'], 'Download'), $r['status'] === 404 ? 404 : 502);
    }
    $groesse = ftell($tmp);
    rewind($tmp);
    header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
    header('Content-Length: ' . $groesse);
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    $disp = $inline ? 'inline' : 'attachment';
    header("Content-Disposition: $disp; filename=\"" . preg_replace('/[^A-Za-z0-9._-]/', '_', $dateiname) . "\"; filename*=UTF-8''" . rawurlencode($dateiname));
    fpassthru($tmp);
    fclose($tmp);
    exit;
}

function nc_status_text(int $status, string $was): string
{
    return match ($status) {
        403 => "$was verweigert: keine Schreibrechte auf Nextcloud",
        404 => "$was fehlgeschlagen: Datei oder Ordner nicht gefunden",
        409 => "$was fehlgeschlagen: übergeordneter Ordner fehlt",
        412 => "$was fehlgeschlagen: Ziel existiert bereits",
        423 => "$was fehlgeschlagen: Datei ist gesperrt (wird gerade bearbeitet?)",
        507 => "$was fehlgeschlagen: Speicherplatz auf Nextcloud voll",
        default => "$was fehlgeschlagen (HTTP $status)",
    };
}

/** Sucht einen Ordner ueber seine fileid im gesamten Dateibaum des Users (WebDAV SEARCH). */
function nc_suche_fileid(array $v, string $fileid): ?array
{
    if (!ctype_digit($fileid)) { return null; }
    $scope = '/files/' . htmlspecialchars($v['user_id'], ENT_XML1);
    $body = '<?xml version="1.0" encoding="UTF-8"?>
<d:searchrequest xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
  <d:basicsearch>
    <d:select><d:prop><d:resourcetype/><oc:fileid/><oc:permissions/><d:getlastmodified/><oc:size/><d:getcontentlength/><d:getcontenttype/></d:prop></d:select>
    <d:from><d:scope><d:href>' . $scope . '</d:href><d:depth>infinity</d:depth></d:scope></d:from>
    <d:where><d:eq><d:prop><oc:fileid/></d:prop><d:literal>' . $fileid . '</d:literal></d:eq></d:where>
    <d:orderby/>
  </d:basicsearch>
</d:searchrequest>';
    $r = http_anfrage('SEARCH', nc_basis() . '/remote.php/dav/', [
        'auth' => [$v['login'], $v['passwort']],
        'headers' => ['Content-Type: text/xml; charset=utf-8'],
        'body' => $body,
        'timeout' => 30,
    ]);
    if ($r['status'] === 401) { throw new NextcloudFehler('Nextcloud-Verbindung ungültig oder widerrufen - bitte neu verbinden', 401); }
    if ($r['status'] !== 207) { return null; }
    foreach (nc_multistatus_parsen($r['body'], $v) as $e) {
        if ($e['fileid'] === $fileid) { return $e; }
    }
    return null;
}

// ------------------------------------------------------------------ Budget-Zugriff
/**
 * Ermittelt Zugriff eines Users auf den Nextcloud-Ordner eines Budgets.
 * Rueckgabe: ['status' => ok|keine_verbindung|kein_ordner|kein_zugriff|fehler,
 *             'pfad' => ?string, 'schreiben' => bool, 'meldung' => ?string]
 */
function nc_budget_zugriff(array $budget, int $userId, bool $frisch = false): array
{
    if (empty($budget['nc_fileid'])) {
        return ['status' => 'kein_ordner', 'pfad' => null, 'schreiben' => false, 'meldung' => 'Für dieses Budget ist noch kein Nextcloud-Ordner gewählt'];
    }
    $v = nc_verbindung($userId);
    if (!$v) {
        return ['status' => 'keine_verbindung', 'pfad' => null, 'schreiben' => false, 'meldung' => 'Nextcloud ist nicht verbunden'];
    }
    $cache = db_eins('SELECT pfad, rechte, geprueft_at FROM budget_nc_pfade WHERE budget_id = ? AND user_id = ?', [$budget['id'], $userId]);
    if (!$frisch && $cache && strtotime($cache['geprueft_at'] . ' UTC') > time() - NC_CACHE_SEKUNDEN) {
        if ($cache['pfad'] === null) {
            return ['status' => 'kein_zugriff', 'pfad' => null, 'schreiben' => false, 'meldung' => 'Kein Zugriff auf den Budgetordner in Nextcloud'];
        }
        return ['status' => 'ok', 'pfad' => $cache['pfad'], 'schreiben' => nc_rechte_schreiben((string) $cache['rechte'], true), 'meldung' => null];
    }
    try {
        $treffer = null;
        // 1. Bekannter Pfad (eigener Cache oder Pfad des Erstellers) - guenstig per PROPFIND pruefen
        foreach (array_unique(array_filter([$cache['pfad'] ?? null, $budget['nc_pfad'] ?? null])) as $kandidat) {
            $e = nc_propfind($v, $kandidat, 0);
            if ($e && $e[0]['fileid'] === (string) $budget['nc_fileid']) { $treffer = $e[0]; break; }
        }
        // 2. Ueber fileid suchen (Ordner liegt beim User an anderem Ort)
        if (!$treffer) { $treffer = nc_suche_fileid($v, (string) $budget['nc_fileid']); }
    } catch (NextcloudFehler $e) {
        return ['status' => $e->getCode() === 401 ? 'keine_verbindung' : 'fehler', 'pfad' => null, 'schreiben' => false, 'meldung' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['status' => 'fehler', 'pfad' => null, 'schreiben' => false, 'meldung' => 'Nextcloud nicht erreichbar: ' . $e->getMessage()];
    }
    nc_pfad_merken((int) $budget['id'], $userId, $treffer['pfad'] ?? null, $treffer['rechte'] ?? null);
    if (!$treffer) {
        return ['status' => 'kein_zugriff', 'pfad' => null, 'schreiben' => false, 'meldung' => 'Kein Zugriff auf den Budgetordner in Nextcloud'];
    }
    return ['status' => 'ok', 'pfad' => $treffer['pfad'], 'schreiben' => $treffer['schreiben'], 'meldung' => null];
}

function nc_pfad_merken(int $budgetId, int $userId, ?string $pfad, ?string $rechte): void
{
    db_exec(
        'INSERT INTO budget_nc_pfade (budget_id, user_id, pfad, rechte, geprueft_at) VALUES (?,?,?,?,?)
         ON DUPLICATE KEY UPDATE pfad = VALUES(pfad), rechte = VALUES(rechte), geprueft_at = VALUES(geprueft_at)',
        [$budgetId, $userId, $pfad, $rechte, jetzt()]
    );
}

function nc_cache_leeren(int $budgetId): void
{
    db_exec('DELETE FROM budget_nc_pfade WHERE budget_id = ?', [$budgetId]);
}

/** Dateiname fuer Nextcloud bereinigen. */
function nc_dateiname(string $name): string
{
    $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '_', $name);
    $name = trim(preg_replace('/\s+/u', ' ', $name), ' .');
    return mb_substr($name !== '' ? $name : 'Datei', 0, 150);
}
