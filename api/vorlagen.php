<?php
/**
 * GET  ?aktion=liste
 * POST ?aktion=aus_budget {budget_id, name, beschreibung, werte (bool)}   (Admin)
 * POST ?aktion=loeschen   {id}                                            (Admin)
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/budget_service.php';

$aktion = $_GET['aktion'] ?? 'liste';
$u = api_user();

if ($aktion === 'liste') {
    $liste = [];
    foreach (glob(APP_ROOT . '/vorlagen/*.json') ?: [] as $datei) {
        $j = json_decode((string) file_get_contents($datei), true);
        if (!is_array($j)) { continue; }
        $liste[] = ['id' => 'datei:' . basename($datei, '.json'), 'name' => $j['titel'] ?? basename($datei), 'beschreibung' => $j['beschreibung'] ?? '', 'eigene' => false];
    }
    usort($liste, static fn ($a, $b) => $a['id'] === 'datei:pbs_lagerbudget' ? -1 : ($b['id'] === 'datei:pbs_lagerbudget' ? 1 : strcmp($a['name'], $b['name'])));
    foreach (db_alle('SELECT v.id, v.name, v.beschreibung, v.created_at, u.display_name FROM vorlagen v LEFT JOIN users u ON u.id = v.created_by ORDER BY v.name') as $r) {
        $liste[] = ['id' => 'db:' . $r['id'], 'name' => $r['name'], 'beschreibung' => $r['beschreibung'], 'eigene' => true, 'von' => $r['display_name']];
    }
    json_antwort(['vorlagen' => $liste]);
}

if (methode() !== 'POST') { fehler('Methode nicht erlaubt', 405); }
if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
$e = eingabe();

if ($aktion === 'aus_budget') {
    $b = budget_laden((int) ($e['budget_id'] ?? 0));
    $name = trim((string) ($e['name'] ?? ''));
    if ($name === '') { fehler('Bitte einen Namen angeben'); }
    $inhalt = $b['inhalt'];
    unset($inhalt['eingefroren']);
    $mitWerten = !empty($e['werte']);
    foreach ($inhalt['gruppen'] as &$g) {
        foreach ($g['positionen'] as &$p) {
            // eingefrorene Budgetwerte uebernehmen (Formelpositionen rechnen neu)
            if ($mitWerten && isset($p['budget_fix']) && (empty($p['formel']) || !empty($p['budget_manuell']))) { $p['budget'] = $p['budget_fix']; }
            unset($p['budget_fix'], $p['ist_manuell']);
            $p['ist'] = null;
            if (!$mitWerten) { $p['budget'] = null; unset($p['budget_manuell']); }
        }
    }
    unset($g, $p);
    foreach ($inhalt['parameter'] as &$p) {
        if (!$mitWerten) { if (!empty($p['paar'])) { $p['prov'] = null; } else { $p['wert'] = null; } }
        if (!empty($p['paar'])) { $p['def'] = null; }
    }
    unset($p);
    $inhalt['titel'] = $name;
    $inhalt['beschreibung'] = trim((string) ($e['beschreibung'] ?? ''));
    $inhalt = budget_inhalt_validieren($inhalt) + ['titel' => $name, 'beschreibung' => $inhalt['beschreibung']];
    db_exec('INSERT INTO vorlagen (name, beschreibung, inhalt, created_by, created_at) VALUES (?,?,?,?,?)',
        [$name, $inhalt['beschreibung'], json_encode($inhalt, JSON_UNESCAPED_UNICODE), $u['id'], jetzt()]);
    json_antwort(['ok' => true, 'id' => 'db:' . db()->lastInsertId()]);
}

if ($aktion === 'loeschen') {
    db_exec('DELETE FROM vorlagen WHERE id = ?', [(int) preg_replace('/^db:/', '', (string) ($e['id'] ?? ''))]);
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
