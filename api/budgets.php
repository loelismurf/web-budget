<?php
/**
 * GET  ?aktion=liste
 * GET  ?aktion=detail&id=
 * GET  ?aktion=download&id=&format=xlsx|pdf
 * POST ?aktion=erstellen      {name, beschreibung, datum_von, datum_bis, vorlage, nc_pfad, export_format}
 * POST ?aktion=speichern      {id, version, inhalt, meta?}
 * POST ?aktion=ordner_setzen  {id, nc_pfad}        Budgetordner aendern
 * POST ?aktion=ordner_verknuepfen {id, nc_pfad}    eigenen Pfad zum (geteilten) Ordner manuell zuordnen
 * POST ?aktion=status         {id, status}
 * POST ?aktion=budget_sperre  {id, offen}       Budget waehrend der Abrechnung oeffnen (offen=true) bzw. wieder einfrieren
 * POST ?aktion=exportieren    {id}
 * POST ?aktion=loeschen       {id}  (Admin)
 */

declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/budget_service.php';

$aktion = $_GET['aktion'] ?? 'liste';
$u = api_user();

function meta_lesen(array $e): array
{
    $name = trim((string) ($e['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 200) { fehler('Bitte einen Namen (max. 200 Zeichen) angeben'); }
    $datum = static function ($d): ?string {
        $d = trim((string) ($d ?? ''));
        if ($d === '') { return null; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { fehler('Ungültiges Datum'); }
        return $d;
    };
    $format = in_array($e['export_format'] ?? 'beide', ['beide', 'xlsx', 'pdf'], true) ? ($e['export_format'] ?? 'beide') : 'beide';
    return [
        'name' => $name,
        'beschreibung' => mb_substr(trim((string) ($e['beschreibung'] ?? '')), 0, 5000),
        'datum_von' => $datum($e['datum_von'] ?? null),
        'datum_bis' => $datum($e['datum_bis'] ?? null),
        'export_format' => $format,
    ];
}

/** Prueft gewaehlten NC-Ordner: muss existieren und beschreibbar sein. */
function ordner_pruefen(array $u, string $pfad): array
{
    $v = nc_verbindung((int) $u['id']);
    if (!$v) { fehler('Bitte zuerst Nextcloud verbinden', 409); }
    $info = nc_propfind($v, nc_pfad_normalisieren($pfad), 0);
    if (!$info || !$info[0]['ordner']) { fehler('Nextcloud-Ordner nicht gefunden'); }
    if (!$info[0]['schreiben']) { fehler('Du hast in diesem Nextcloud-Ordner keine Schreibrechte'); }
    return $info[0];
}

function budget_antwort(int $id, array $u, bool $frisch = false, array $extra = []): never
{
    $b = budget_laden($id);
    $summen = beleg_summen($id);
    $rechte = budget_rechte($b, $u, $frisch);
    $belege = array_map(static fn ($r) => [
        'id' => (int) $r['id'], 'nr' => (int) $r['nr'], 'position_key' => $r['position_key'], 'datum' => $r['datum'],
        'beschreibung' => $r['beschreibung'], 'betrag' => (float) $r['betrag'], 'bezahlt_von' => $r['bezahlt_von'],
        'rueckerstattet' => (bool) $r['rueckerstattet'], 'datei' => $r['datei_rel'] !== null, 'datei_name' => $r['datei_name'],
        'datei_mime' => $r['datei_mime'], 'erfasst_von' => $r['erfasst_von'], 'created_at' => $r['created_at'],
    ], belege_liste($id));
    $verlauf = db_alle(
        'SELECT v.aktion, v.details, v.created_at, u.display_name AS user FROM verlauf v LEFT JOIN users u ON u.id = v.user_id WHERE v.budget_id = ? ORDER BY v.id DESC LIMIT 100',
        [$id]
    );
    $ersteller = $b['created_by'] ? db_eins('SELECT display_name FROM users WHERE id = ?', [$b['created_by']]) : null;
    json_antwort($extra + [
        'budget' => [
            'id' => (int) $b['id'], 'name' => $b['name'], 'beschreibung' => $b['beschreibung'],
            'datum_von' => $b['datum_von'], 'datum_bis' => $b['datum_bis'], 'status' => $b['status'],
            'version' => (int) $b['version'], 'inhalt' => $b['inhalt'], 'export_format' => $b['export_format'],
            'export_status' => $b['export_status'], 'export_meldung' => $b['export_meldung'], 'export_at' => $b['export_at'],
            'nc_fileid' => $b['nc_fileid'], 'nc_pfad_ersteller' => $b['nc_pfad'],
            'erstellt_von' => $ersteller['display_name'] ?? null, 'created_at' => $b['created_at'], 'updated_at' => $b['updated_at'],
        ],
        'beleg_summen' => (object) $summen,
        'belege' => $belege,
        'berechnung' => budget_berechnen($b['inhalt'], $summen),
        'rechte' => $rechte,
        'verlauf' => $verlauf,
    ]);
}

try {
    // ------------------------------------------------------------ Liste
    if ($aktion === 'liste') {
        $rows = db_alle('SELECT b.id, b.name, b.datum_von, b.datum_bis, b.status, b.inhalt, b.updated_at, b.export_status, b.nc_fileid,
                                p.pfad AS mein_pfad, p.rechte AS meine_rechte, u.display_name AS geaendert_von
                         FROM budgets b
                         LEFT JOIN budget_nc_pfade p ON p.budget_id = b.id AND p.user_id = ?
                         LEFT JOIN users u ON u.id = b.updated_by
                         WHERE b.geloescht = 0 ORDER BY COALESCE(b.datum_von, b.created_at) DESC, b.id DESC', [$u['id']]);
        $alleSummen = [];
        foreach (db_alle('SELECT budget_id, position_key, SUM(betrag) s, COUNT(*) n FROM belege GROUP BY budget_id, position_key') as $r) {
            if ($r['position_key'] !== null) { $alleSummen[$r['budget_id']][$r['position_key']] = (float) $r['s']; }
            $alleSummen[$r['budget_id']]['__anzahl'] = ($alleSummen[$r['budget_id']]['__anzahl'] ?? 0) + (int) $r['n'];
        }
        $liste = [];
        foreach ($rows as $r) {
            $inhalt = json_decode((string) $r['inhalt'], true) ?: [];
            $summen = $alleSummen[$r['id']] ?? [];
            $anzahl = $summen['__anzahl'] ?? 0;
            unset($summen['__anzahl']);
            $calc = budget_berechnen($inhalt, $summen);
            $liste[] = [
                'id' => (int) $r['id'], 'name' => $r['name'], 'datum_von' => $r['datum_von'], 'datum_bis' => $r['datum_bis'],
                'status' => $r['status'], 'updated_at' => $r['updated_at'], 'geaendert_von' => $r['geaendert_von'],
                'export_status' => $r['export_status'], 'belege' => $anzahl, 'total' => $calc['total'],
                'ordner' => $r['nc_fileid'] !== null,
                'zugriff' => $r['mein_pfad'] === null ? ($r['meine_rechte'] === null && $r['nc_fileid'] !== null ? 'unbekannt' : 'keiner')
                    : (nc_rechte_schreiben((string) $r['meine_rechte'], true) ? 'schreiben' : 'lesen'),
            ];
        }
        json_antwort(['budgets' => $liste]);
    }

    if ($aktion === 'detail') {
        budget_antwort((int) ($_GET['id'] ?? 0), $u, !empty($_GET['frisch']));
    }

    if ($aktion === 'download') {
        $b = budget_laden((int) ($_GET['id'] ?? 0));
        $format = ($_GET['format'] ?? 'pdf') === 'xlsx' ? 'xlsx' : 'pdf';
        $daten = bericht_daten($b, belege_liste((int) $b['id']));
        $inhalt = $format === 'xlsx' ? export_xlsx($daten) : export_pdf($daten);
        $name = export_dateiname($b, $format);
        header('Content-Type: ' . ($format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf'));
        header('Content-Length: ' . strlen($inhalt));
        header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
        echo $inhalt;
        exit;
    }

    if (methode() !== 'POST') { fehler('Methode nicht erlaubt', 405); }
    $e = eingabe();

    // ------------------------------------------------------------ Erstellen
    if ($aktion === 'erstellen') {
        $meta = meta_lesen($e);
        $vorlage = budget_vorlage_laden((string) ($e['vorlage'] ?? 'datei:pbs_lagerbudget'));
        if (!$vorlage) { fehler('Vorlage nicht gefunden'); }
        $inhalt = budget_inhalt_validieren($vorlage);
        $ordner = null;
        if (!empty($e['nc_pfad'])) {
            $ordner = ordner_pruefen($u, (string) $e['nc_pfad']);
        } elseif (!ist_admin($u)) {
            fehler('Bitte einen Nextcloud-Ordner wählen, in dem das Budget gespeichert wird');
        }
        db_exec(
            'INSERT INTO budgets (name, beschreibung, datum_von, datum_bis, status, inhalt, version, nc_fileid, nc_pfad, export_format, created_by, updated_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,1,?,?,?,?,?,?,?)',
            [$meta['name'], $meta['beschreibung'], $meta['datum_von'], $meta['datum_bis'], 'budget',
             json_encode($inhalt, JSON_UNESCAPED_UNICODE), $ordner['fileid'] ?? null, $ordner['pfad'] ?? null, $meta['export_format'],
             $u['id'], $u['id'], jetzt(), jetzt()]
        );
        $id = (int) db()->lastInsertId();
        if ($ordner) { nc_pfad_merken($id, (int) $u['id'], $ordner['pfad'], $ordner['rechte']); }
        verlauf($id, (int) $u['id'], 'erstellt', 'Vorlage: ' . ($vorlage['titel'] ?? ''));
        $export = $ordner ? budget_export_nach_nc($id, $u) : null;
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    $id = (int) ($e['id'] ?? 0);
    $b = budget_laden($id);

    // ------------------------------------------------------------ Speichern
    if ($aktion === 'speichern') {
        $rechte = budget_bearbeiten_pflicht($b, $u);
        if ((int) ($e['version'] ?? 0) !== (int) $b['version']) {
            $wer = db_eins('SELECT display_name FROM users WHERE id = ?', [$b['updated_by']]);
            fehler('Das Budget wurde inzwischen von ' . ($wer['display_name'] ?? 'jemand anderem') . ' geändert. Bitte neu laden.', 409, ['konflikt' => true]);
        }
        $neu = budget_inhalt_validieren(is_array($e['inhalt'] ?? null) ? $e['inhalt'] : []);
        // Budgetspalte ist ab Abrechnung eingefroren (Aenderung nur via budget_sperre oder Status zurueck auf "budget")
        $neu = budget_einfrieren_erzwingen($b['inhalt'], $neu);
        $meta = isset($e['meta']) && is_array($e['meta']) ? meta_lesen($e['meta'] + ['name' => $b['name']]) : null;
        $aenderungen = budget_aenderungen($b['inhalt'], $neu, beleg_summen($id));
        if ($meta) {
            foreach (['name', 'beschreibung', 'datum_von', 'datum_bis', 'export_format'] as $f) {
                if ((string) $meta[$f] !== (string) $b[$f]) { $aenderungen[] = ucfirst(str_replace('_', ' ', $f)) . ' geändert'; }
            }
        }
        $sql = 'UPDATE budgets SET inhalt = ?, version = version + 1, updated_by = ?, updated_at = ?';
        $p = [json_encode($neu, JSON_UNESCAPED_UNICODE), $u['id'], jetzt()];
        if ($meta) {
            $sql .= ', name = ?, beschreibung = ?, datum_von = ?, datum_bis = ?, export_format = ?';
            array_push($p, $meta['name'], $meta['beschreibung'], $meta['datum_von'], $meta['datum_bis'], $meta['export_format']);
        }
        $sql .= ' WHERE id = ? AND version = ?';
        array_push($p, $id, $b['version']);
        if (db_exec($sql, $p) !== 1) { fehler('Gleichzeitige Änderung erkannt. Bitte neu laden.', 409, ['konflikt' => true]); }
        verlauf($id, (int) $u['id'], 'gespeichert', $aenderungen ? implode("\n", array_slice($aenderungen, 0, 40)) : 'Keine Wertänderung');
        $export = budget_export_nach_nc($id, $u);
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    // ------------------------------------------------------------ Ordner
    if ($aktion === 'ordner_setzen') {
        if ($b['nc_fileid'] !== null) { budget_bearbeiten_pflicht($b, $u); }
        $ordner = ordner_pruefen($u, (string) ($e['nc_pfad'] ?? ''));
        db_exec('UPDATE budgets SET nc_fileid = ?, nc_pfad = ?, updated_at = ? WHERE id = ?', [$ordner['fileid'], $ordner['pfad'], jetzt(), $id]);
        nc_cache_leeren($id);
        nc_pfad_merken($id, (int) $u['id'], $ordner['pfad'], $ordner['rechte']);
        verlauf($id, (int) $u['id'], 'ordner', $ordner['pfad']);
        $export = budget_export_nach_nc($id, $u);
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    if ($aktion === 'ordner_verknuepfen') {
        $v = nc_verbindung((int) $u['id']);
        if (!$v) { fehler('Bitte zuerst Nextcloud verbinden', 409); }
        $info = nc_propfind($v, nc_pfad_normalisieren((string) ($e['nc_pfad'] ?? '')), 0);
        if (!$info || $info[0]['fileid'] !== (string) $b['nc_fileid']) {
            fehler('Das ist nicht der Budgetordner dieses Budgets (andere Nextcloud-ID)');
        }
        nc_pfad_merken($id, (int) $u['id'], $info[0]['pfad'], $info[0]['rechte']);
        budget_antwort($id, $u);
    }

    // ------------------------------------------------------------ Status
    if ($aktion === 'status') {
        $neu = (string) ($e['status'] ?? '');
        $reihenfolge = ['budget' => 0, 'abrechnung' => 1, 'abgeschlossen' => 2];
        if (!isset($reihenfolge[$neu]) || $neu === $b['status']) { fehler('Ungültiger Status'); }
        $vorwaerts = $reihenfolge[$neu] === $reihenfolge[$b['status']] + 1;
        if (!$vorwaerts && !ist_admin($u)) { fehler('Nur Administratoren können den Status zurücksetzen', 403); }
        if ($b['status'] !== 'abgeschlossen') { budget_bearbeiten_pflicht($b, $u); }
        elseif (!ist_admin($u)) { fehler('Abgeschlossen', 403); }
        $inhalt = $b['inhalt'];
        // Beim Start der Abrechnung einfrieren, beim Abschliessen ein geoeffnetes Budget wieder einfrieren
        if (($neu === 'abrechnung' && $b['status'] === 'budget') || ($neu === 'abgeschlossen' && empty($inhalt['eingefroren']))) {
            $inhalt = budget_einfrieren($inhalt, beleg_summen($id));
        }
        if ($neu === 'budget') { unset($inhalt['eingefroren']); }
        db_exec('UPDATE budgets SET status = ?, inhalt = ?, version = version + 1, updated_by = ?, updated_at = ? WHERE id = ?', [$neu, json_encode($inhalt, JSON_UNESCAPED_UNICODE), $u['id'], jetzt(), $id]);
        $texte = ['budget' => 'Zurück in Budgetphase', 'abrechnung' => 'Abrechnung gestartet', 'abgeschlossen' => 'Abrechnung abgeschlossen'];
        verlauf($id, (int) $u['id'], 'status', $texte[$neu]);
        $export = budget_export_nach_nc($id, $u);
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    // ------------------------------------------------------------ Budget oeffnen / einfrieren
    // Waehrend der Abrechnung kann das Budget wieder bearbeitet werden. Die Abrechnungswerte
    // (Ist-Betraege, definitive Zahlen, Belege) bleiben dabei unveraendert erhalten.
    if ($aktion === 'budget_sperre') {
        budget_bearbeiten_pflicht($b, $u);
        if ($b['status'] !== 'abrechnung') { fehler('Das Budget kann nur während der Abrechnung geöffnet oder eingefroren werden'); }
        $offen = !empty($e['offen']);
        $inhalt = $b['inhalt'];
        if ($offen === empty($inhalt['eingefroren'])) { fehler($offen ? 'Das Budget ist bereits offen' : 'Das Budget ist bereits eingefroren'); }
        if ($offen) { unset($inhalt['eingefroren']); }
        else { $inhalt = budget_einfrieren($inhalt, beleg_summen($id)); }
        $n = db_exec('UPDATE budgets SET inhalt = ?, version = version + 1, updated_by = ?, updated_at = ? WHERE id = ? AND version = ?',
            [json_encode($inhalt, JSON_UNESCAPED_UNICODE), $u['id'], jetzt(), $id, $b['version']]);
        if ($n !== 1) { fehler('Gleichzeitige Änderung erkannt. Bitte neu laden.', 409, ['konflikt' => true]); }
        verlauf($id, (int) $u['id'], 'status', $offen ? 'Budget zur Bearbeitung geöffnet' : 'Budget wieder eingefroren');
        $export = budget_export_nach_nc($id, $u);
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    if ($aktion === 'exportieren') {
        $export = budget_export_nach_nc($id, $u);
        budget_antwort($id, $u, false, ['export' => $export]);
    }

    if ($aktion === 'loeschen') {
        if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        db_exec('UPDATE budgets SET geloescht = 1, updated_at = ? WHERE id = ?', [jetzt(), $id]);
        verlauf($id, (int) $u['id'], 'geloescht', $b['name']);
        json_antwort(['ok' => true]);
    }
} catch (NextcloudFehler $ex) {
    fehler($ex->getMessage(), $ex->getCode() === 401 ? 409 : 502, ['nc_neu_verbinden' => $ex->getCode() === 401]);
} catch (InvalidArgumentException $ex) {
    fehler($ex->getMessage(), 422);
}

fehler('Unbekannte Aktion', 404);
