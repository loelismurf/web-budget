<?php
/**
 * Gemeinsame Funktionen rund um Budgets: Laden, Rechte, Export nach Nextcloud.
 */

declare(strict_types=1);

require_once __DIR__ . '/budget_logik.php';
require_once __DIR__ . '/nextcloud.php';
require_once __DIR__ . '/export.php';

function budget_laden(int $id): array
{
    $b = db_eins('SELECT * FROM budgets WHERE id = ? AND geloescht = 0', [$id]);
    if (!$b) { fehler('Budget nicht gefunden', 404); }
    $b['inhalt'] = json_decode((string) $b['inhalt'], true) ?: ['parameter' => [], 'gruppen' => []];
    // Personenkategorien ergaenzen bzw. aeltere Budgets ins neue Format bringen
    $b['inhalt'] = personen_normalisieren($b['inhalt']);
    return $b;
}

function beleg_summen(int $budgetId): array
{
    $s = [];
    foreach (db_alle('SELECT position_key, SUM(betrag) AS summe FROM belege WHERE budget_id = ? AND position_key IS NOT NULL GROUP BY position_key', [$budgetId]) as $r) {
        $s[$r['position_key']] = round((float) $r['summe'], 2);
    }
    return $s;
}

function belege_liste(int $budgetId): array
{
    return db_alle(
        'SELECT b.*, u.display_name AS erfasst_von FROM belege b LEFT JOIN users u ON u.id = b.created_by WHERE b.budget_id = ? ORDER BY b.nr',
        [$budgetId]
    );
}

/**
 * Rechte des Users auf ein Budget.
 *  bearbeiten: Budget aendern + Belege hochladen (Schreibrecht auf NC-Ordner ODER Admin)
 *  belege_lesen: Belegdateien ansehen (Lesezugriff auf NC-Ordner)
 */
function budget_rechte(array $budget, array $user, bool $frisch = false): array
{
    $zugriff = nc_budget_zugriff($budget, (int) $user['id'], $frisch);
    $admin = ist_admin($user);
    $ncSchreiben = $zugriff['status'] === 'ok' && $zugriff['schreiben'];
    $bearbeiten = $ncSchreiben || $admin;
    $grund = null;
    if (!$bearbeiten) {
        $grund = $zugriff['meldung'] ?? 'Kein Schreibrecht auf den Nextcloud-Budgetordner';
        if ($zugriff['status'] === 'ok') { $grund = 'Nur Leserechte auf den Nextcloud-Budgetordner'; }
    }
    if ($budget['status'] === 'abgeschlossen' && !$admin) {
        $bearbeiten = false;
        $grund = 'Abrechnung ist abgeschlossen';
    }
    return [
        'bearbeiten' => $bearbeiten,
        'belege_hochladen' => $bearbeiten && $ncSchreiben,
        'belege_lesen' => $zugriff['status'] === 'ok',
        'admin' => $admin,
        'grund' => $grund,
        'nc' => $zugriff,
    ];
}

function budget_bearbeiten_pflicht(array $budget, array $user): array
{
    $r = budget_rechte($budget, $user);
    if (!$r['bearbeiten']) { fehler('Nur lesen: ' . ($r['grund'] ?? 'keine Berechtigung'), 403, ['rechte' => $r]); }
    return $r;
}

/**
 * Exportiert das Budget als XLSX/PDF in den Nextcloud-Ordner (mit den Rechten des Users).
 * Fehler blockieren das Speichern nicht, sondern werden im Budget vermerkt.
 */
function budget_export_nach_nc(int $budgetId, array $user): array
{
    $b = budget_laden($budgetId);
    $zugriff = nc_budget_zugriff($b, (int) $user['id'], true);
    if ($zugriff['status'] !== 'ok' || !$zugriff['schreiben']) {
        $meldung = 'Nicht nach Nextcloud exportiert: ' . ($zugriff['meldung'] ?? 'keine Schreibrechte auf den Budgetordner');
        db_exec('UPDATE budgets SET export_status = ?, export_meldung = ?, export_at = ? WHERE id = ?', ['fehler', $meldung, jetzt(), $budgetId]);
        return ['status' => 'fehler', 'meldung' => $meldung];
    }
    $v = nc_verbindung((int) $user['id']);
    $dateien = [];
    try {
        $formate = $b['export_format'] === 'beide' ? ['xlsx', 'pdf'] : [$b['export_format']];
        $daten = bericht_daten($b, belege_liste($budgetId));
        foreach ($formate as $f) {
            $name = export_dateiname($b, $f);
            $inhalt = $f === 'xlsx' ? export_xlsx($daten) : export_pdf($daten);
            nc_hochladen($v, $zugriff['pfad'] . '/' . $name, $inhalt, $f === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf');
            $dateien[] = $name;
        }
        $meldung = 'Gespeichert in Nextcloud: ' . implode(', ', $dateien);
        db_exec('UPDATE budgets SET export_status = ?, export_meldung = ?, export_at = ? WHERE id = ?', ['ok', $meldung, jetzt(), $budgetId]);
        return ['status' => 'ok', 'meldung' => $meldung, 'dateien' => $dateien, 'ordner' => $zugriff['pfad']];
    } catch (Throwable $e) {
        error_log('[riko-budget] Export: ' . $e);
        $meldung = 'Export nach Nextcloud fehlgeschlagen: ' . $e->getMessage();
        db_exec('UPDATE budgets SET export_status = ?, export_meldung = ?, export_at = ? WHERE id = ?', ['fehler', $meldung, jetzt(), $budgetId]);
        return ['status' => 'fehler', 'meldung' => $meldung];
    }
}

function export_dateiname(array $b, string $format): string
{
    $art = $b['status'] === 'budget' ? 'Budget' : 'Abrechnung';
    return nc_dateiname($b['name'] . ' - ' . $art) . '.' . $format;
}

/** Kurze, lesbare Liste der Aenderungen fuer den Verlauf. */
function budget_aenderungen(array $alt, array $neu, array $belegSummen): array
{
    $ba = budget_berechnen($alt, $belegSummen);
    $bn = budget_berechnen($neu, $belegSummen);
    $labels = [];
    foreach ($neu['gruppen'] as $g) { foreach ($g['positionen'] as $p) { $labels[$p['key']] = $p['label']; } }
    foreach ($alt['gruppen'] as $g) { foreach ($g['positionen'] as $p) { $labels[$p['key']] ??= $p['label']; } }
    $out = [];
    foreach ($labels as $k => $label) {
        $a = $ba['positionen'][$k] ?? null;
        $n = $bn['positionen'][$k] ?? null;
        if (!$a) { $out[] = "+ $label"; continue; }
        if (!$n) { $out[] = "− $label"; continue; }
        foreach (['budget' => 'Budget', 'ist' => 'Abrechnung'] as $sp => $titel) {
            if (abs($a[$sp] - $n[$sp]) > 0.004) {
                $out[] = sprintf('%s (%s): %s → %s', $label, $titel, chf($a[$sp]), chf($n[$sp]));
            }
        }
    }
    $pa = [];
    foreach ($alt['parameter'] as $p) { $pa[$p['key']] = $p; }
    foreach ($neu['parameter'] as $p) {
        $o = $pa[$p['key']] ?? [];
        foreach (['wert', 'prov', 'def'] as $f) {
            if (array_key_exists($f, $p) && ($o[$f] ?? null) != $p[$f]) {
                $out[] = sprintf('%s%s: %s → %s', $p['label'], $f === 'wert' ? '' : " ($f.)", $o[$f] ?? '–', $p[$f] ?? '–');
            }
        }
    }
    return $out;
}

function chf(float $x): string
{
    $s = number_format(abs($x), 2, '.', "'");
    return ($x < 0 ? '-' : '') . $s;
}
