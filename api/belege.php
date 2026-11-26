<?php
/**
 * POST ?aktion=hochladen     multipart: budget_id, position_key, datum, beschreibung, betrag, bezahlt_von, datei (optional), export (0/1)
 * POST ?aktion=aktualisieren {id, position_key, datum, beschreibung, betrag, bezahlt_von, rueckerstattet}
 * POST ?aktion=loeschen      {id}
 * GET  ?aktion=datei&id=&inline=1
 *
 * Dateien liegen in Nextcloud unter <Budgetordner>/Belege/B001_2027-07-14_Migros.pdf
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/budget_service.php';

const BELEG_MIME = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/heic' => 'heic',
    'image/heif' => 'heif',
    'image/gif' => 'gif',
];

$aktion = $_GET['aktion'] ?? '';
$u = api_user();

function beleg_felder(array $e, array $budget): array
{
    $pos = trim((string) ($e['position_key'] ?? ''));
    if ($pos !== '') {
        $gefunden = false;
        foreach ($budget['inhalt']['gruppen'] as $g) {
            foreach ($g['positionen'] as $p) { if ($p['key'] === $pos) { $gefunden = true; } }
        }
        if (!$gefunden) { fehler('Unbekannte Budgetposition'); }
    }
    $datum = trim((string) ($e['datum'] ?? ''));
    if ($datum !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) { fehler('Ungültiges Datum'); }
    $betrag = str_replace(["'", ' ', ','], ['', '', '.'], (string) ($e['betrag'] ?? '0'));
    if (!is_numeric($betrag)) { fehler('Ungültiger Betrag'); }
    return [
        'position_key' => $pos !== '' ? $pos : null,
        'datum' => $datum !== '' ? $datum : null,
        'beschreibung' => mb_substr(trim((string) ($e['beschreibung'] ?? '')), 0, 500),
        'betrag' => round((float) $betrag, 2),
        'bezahlt_von' => mb_substr(trim((string) ($e['bezahlt_von'] ?? '')), 0, 200),
    ];
}

function beleg_laden(int $id): array
{
    $r = db_eins('SELECT * FROM belege WHERE id = ?', [$id]);
    if (!$r) { fehler('Beleg nicht gefunden', 404); }
    return $r;
}

try {
    if ($aktion === 'datei') {
        $beleg = beleg_laden((int) ($_GET['id'] ?? 0));
        $b = budget_laden((int) $beleg['budget_id']);
        if (!$beleg['datei_rel']) { fehler('Zu diesem Beleg gibt es keine Datei', 404); }
        $r = budget_rechte($b, $u);
        if (!$r['belege_lesen']) { fehler('Kein Zugriff auf den Nextcloud-Budgetordner', 403); }
        $v = nc_verbindung((int) $u['id']);
        $inline = !empty($_GET['inline']) && in_array($beleg['datei_mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
        nc_herunterladen_an_browser($v, $r['nc']['pfad'] . '/' . $beleg['datei_rel'], (string) $beleg['datei_name'], (string) $beleg['datei_mime'], $inline);
    }

    if (methode() !== 'POST') { fehler('Methode nicht erlaubt', 405); }

    if ($aktion === 'hochladen') {
        $b = budget_laden((int) ($_POST['budget_id'] ?? 0));
        $rechte = budget_bearbeiten_pflicht($b, $u);
        $felder = beleg_felder($_POST, $b);
        $datei = $_FILES['datei'] ?? null;
        $hatDatei = $datei && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $mime = null;
        $ext = null;
        if ($hatDatei) {
            if ($datei['error'] !== UPLOAD_ERR_OK) {
                fehler($datei['error'] === UPLOAD_ERR_INI_SIZE || $datei['error'] === UPLOAD_ERR_FORM_SIZE ? 'Datei ist zu gross' : 'Upload fehlgeschlagen (Code ' . $datei['error'] . ')');
            }
            $max = (int) env('MAX_UPLOAD_MB', '20') * 1024 * 1024;
            if ($datei['size'] > $max) { fehler('Datei ist grösser als ' . env('MAX_UPLOAD_MB', '20') . ' MB'); }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($datei['tmp_name']) ?: 'application/octet-stream';
            if (!isset(BELEG_MIME[$mime])) { fehler('Nur PDF oder Bilder (JPG, PNG, WEBP, HEIC) erlaubt'); }
            $ext = BELEG_MIME[$mime];
            if (!$rechte['belege_hochladen']) { fehler('Belegdateien können nur mit Schreibrecht auf den Nextcloud-Ordner hochgeladen werden', 403); }
        }

        // Laufnummer reservieren
        $pdo = db();
        $pdo->beginTransaction();
        $nr = (int) db_eins('SELECT COALESCE(MAX(nr), 0) + 1 AS n FROM belege WHERE budget_id = ? FOR UPDATE', [$b['id']])['n'];
        db_exec(
            'INSERT INTO belege (budget_id, nr, position_key, datum, beschreibung, betrag, bezahlt_von, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$b['id'], $nr, $felder['position_key'], $felder['datum'], $felder['beschreibung'], $felder['betrag'], $felder['bezahlt_von'], $u['id'], jetzt(), jetzt()]
        );
        $belegId = (int) $pdo->lastInsertId();
        $pdo->commit();

        if ($hatDatei) {
            try {
                $v = nc_verbindung((int) $u['id']);
                $ordner = $rechte['nc']['pfad'] . '/Belege';
                nc_ordner_anlegen($v, $ordner);
                $titel = $felder['beschreibung'] !== '' ? $felder['beschreibung'] : pathinfo((string) $datei['name'], PATHINFO_FILENAME);
                $name = sprintf('B%03d_%s_%s.%s', $nr, $felder['datum'] ?? date('Y-m-d'), mb_substr(nc_dateiname($titel), 0, 60), $ext);
                nc_hochladen_datei($v, $ordner . '/' . $name, $datei['tmp_name'], $mime);
                db_exec(
                    'UPDATE belege SET datei_rel = ?, datei_name = ?, datei_mime = ?, datei_groesse = ? WHERE id = ?',
                    ['Belege/' . $name, $name, $mime, (int) $datei['size'], $belegId]
                );
            } catch (Throwable $ex) {
                db_exec('DELETE FROM belege WHERE id = ?', [$belegId]);
                throw $ex;
            }
        }
        verlauf((int) $b['id'], (int) $u['id'], 'beleg', sprintf('Beleg B%03d erfasst: %s, CHF %s', $nr, $felder['beschreibung'], chf($felder['betrag'])));
        $export = ($_POST['export'] ?? '1') !== '0' ? budget_export_nach_nc((int) $b['id'], $u) : null;
        json_antwort(['ok' => true, 'id' => $belegId, 'nr' => $nr, 'export' => $export]);
    }

    $e = eingabe();
    $beleg = beleg_laden((int) ($e['id'] ?? 0));
    $b = budget_laden((int) $beleg['budget_id']);
    $rechte = budget_bearbeiten_pflicht($b, $u);

    if ($aktion === 'aktualisieren') {
        $f = beleg_felder($e, $b);
        db_exec(
            'UPDATE belege SET position_key = ?, datum = ?, beschreibung = ?, betrag = ?, bezahlt_von = ?, rueckerstattet = ?, updated_at = ? WHERE id = ?',
            [$f['position_key'], $f['datum'], $f['beschreibung'], $f['betrag'], $f['bezahlt_von'], !empty($e['rueckerstattet']) ? 1 : 0, jetzt(), $beleg['id']]
        );
        verlauf((int) $b['id'], (int) $u['id'], 'beleg', sprintf('Beleg B%03d geändert: %s, CHF %s', $beleg['nr'], $f['beschreibung'], chf($f['betrag'])));
        $export = !empty($e['export']) || !isset($e['export']) ? budget_export_nach_nc((int) $b['id'], $u) : null;
        json_antwort(['ok' => true, 'export' => $export]);
    }

    if ($aktion === 'loeschen') {
        if ($beleg['datei_rel']) {
            if (!$rechte['belege_hochladen']) { fehler('Belege mit Datei können nur mit Schreibrecht auf den Nextcloud-Ordner gelöscht werden', 403); }
            // Landet in Nextcloud im Papierkorb und ist dort wiederherstellbar
            nc_loeschen(nc_verbindung((int) $u['id']), $rechte['nc']['pfad'] . '/' . $beleg['datei_rel']);
        }
        db_exec('DELETE FROM belege WHERE id = ?', [$beleg['id']]);
        verlauf((int) $b['id'], (int) $u['id'], 'beleg', sprintf('Beleg B%03d gelöscht: %s, CHF %s', $beleg['nr'], $beleg['beschreibung'], chf((float) $beleg['betrag'])));
        $export = budget_export_nach_nc((int) $b['id'], $u);
        json_antwort(['ok' => true, 'export' => $export]);
    }
} catch (NextcloudFehler $ex) {
    fehler($ex->getMessage(), $ex->getCode() === 401 ? 409 : 502, ['nc_neu_verbinden' => $ex->getCode() === 401]);
}

fehler('Unbekannte Aktion', 404);
