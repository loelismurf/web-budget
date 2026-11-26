<?php
/**
 * Export eines Budgets als XLSX (eigener minimaler OOXML/ZIP-Writer, kein Composer)
 * und PDF (siehe pdf.php). Beide Formate basieren auf bericht_daten().
 */

declare(strict_types=1);

require_once __DIR__ . '/budget_logik.php';
require_once __DIR__ . '/pdf.php';

/** Aufbereitete Daten fuer alle Exportformate. */
function bericht_daten(array $budget, array $belege): array
{
    $inhalt = $budget['inhalt'];
    $summen = [];
    foreach ($belege as $bl) {
        if ($bl['position_key'] !== null) { $summen[$bl['position_key']] = ($summen[$bl['position_key']] ?? 0) + (float) $bl['betrag']; }
    }
    $calc = budget_berechnen($inhalt, $summen);
    $posLabel = [];
    $gruppen = [];
    foreach ($inhalt['gruppen'] as $g) {
        $zeilen = [];
        foreach ($g['positionen'] as $p) {
            $c = $calc['positionen'][$p['key']];
            $posLabel[$p['key']] = $p['label'];
            $zeilen[] = [
                'label' => $p['label'],
                'budget' => $c['budget'],
                'ist' => $c['ist'],
                'formel' => !empty($p['formel']) && $c['budget_quelle'] === 'formel' ? $p['formel'] : null,
                'notiz' => $p['notiz'] ?? '',
                'ist_quelle' => $c['ist_quelle'],
            ];
        }
        $gruppen[] = [
            'key' => $g['key'], 'label' => $g['label'], 'typ' => $g['typ'], 'zuschlag' => !empty($g['zuschlag']),
            'zeilen' => $zeilen, 'budget' => $calc['gruppen'][$g['key']]['budget'], 'ist' => $calc['gruppen'][$g['key']]['ist'],
        ];
    }
    $parameter = [];
    foreach ($inhalt['parameter'] as $p) {
        $c = $calc['parameter'][$p['key']];
        $parameter[] = [
            'label' => $p['label'], 'einheit' => $p['einheit'] ?? '', 'paar' => !empty($p['paar']),
            'prov' => $c['budget'], 'def' => $c['ist'], 'formel' => !empty($p['formel']),
        ];
    }
    $tz = new DateTimeZone('Europe/Zurich');
    $fmtDatum = static fn (?string $d) => $d ? (new DateTime($d))->format('d.m.Y') : '';
    $zeitraum = trim($fmtDatum($budget['datum_von']) . ($budget['datum_bis'] ? ' – ' . $fmtDatum($budget['datum_bis']) : ''));
    return [
        'name' => $budget['name'],
        'beschreibung' => (string) ($budget['beschreibung'] ?? ''),
        'zeitraum' => $zeitraum,
        'status' => $budget['status'],
        'status_text' => ['budget' => 'Budget', 'abrechnung' => 'Abrechnung (in Arbeit)', 'abgeschlossen' => 'Abrechnung abgeschlossen'][$budget['status']] ?? $budget['status'],
        'mit_ist' => $budget['status'] !== 'budget',
        'stand' => (new DateTime('now', $tz))->format('d.m.Y H:i'),
        'app' => env('APP_NAME', 'Riko Budget'),
        'parameter' => $parameter,
        'gruppen' => $gruppen,
        'total' => $calc['total'],
        'belege' => array_map(static fn ($b) => [
            'nr' => sprintf('B%03d', $b['nr']),
            'datum' => $fmtDatum($b['datum']),
            'beschreibung' => $b['beschreibung'],
            'position' => $b['position_key'] !== null ? ($posLabel[$b['position_key']] ?? $b['position_key']) : '(nicht zugeordnet)',
            'bezahlt_von' => $b['bezahlt_von'],
            'betrag' => (float) $b['betrag'],
            'rueckerstattet' => (bool) $b['rueckerstattet'],
            'datei' => $b['datei_name'] ?? '',
        ], $belege),
    ];
}

// ============================================================================ ZIP
function zip_bauen(array $dateien): string
{
    $daten = '';
    $zentral = '';
    $anzahl = 0;
    $zeit = (int) ((date('H') << 11) | (date('i') << 5) | (int) (date('s') / 2));
    $datum = (int) (((date('Y') - 1980) << 9) | (date('n') << 5) | date('j'));
    foreach ($dateien as $name => $inhalt) {
        $crc = crc32($inhalt);
        $komp = gzdeflate($inhalt, 6);
        $offset = strlen($daten);
        $kopf = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 8, $zeit, $datum, $crc, strlen($komp), strlen($inhalt), strlen($name), 0);
        $daten .= $kopf . $name . $komp;
        $zentral .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 8, $zeit, $datum, $crc, strlen($komp), strlen($inhalt), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $anzahl++;
    }
    return $daten . $zentral . pack('VvvvvVVv', 0x06054b50, 0, 0, $anzahl, $anzahl, strlen($zentral), strlen($daten), 0);
}

// ============================================================================ XLSX
const XLSX_STIL = [
    'standard' => 0, 'titel' => 1, 'fett' => 2, 'gruppe' => 3, 'zahl' => 4, 'zwischentotal' => 5,
    'hinweis' => 6, 'total_zahl' => 7, 'total_text' => 8, 'saldo_pos' => 9, 'saldo_neg' => 10,
    'kopf' => 11, 'param' => 12, 'kopf_rechts' => 13, 'zwischentotal_text' => 14, 'umbruch' => 15,
];

function xlsx_esc(string $s): string
{
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsx_spalte(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) { $s = chr(65 + ($i - 1) % 26) . $s; }
    return $s;
}

/** Tabellenblatt-Bauer: sammelt Zeilen, Merges und Spaltenbreiten. */
final class XlsxBlatt
{
    public array $zeilen = [];
    public array $merges = [];
    public array $breiten = [];
    public array $hoehen = [];
    public int $zeile = 0;

    public function zelle(int $spalte, $wert, string $stil = 'standard', ?string $formel = null): string
    {
        $ref = xlsx_spalte($spalte) . $this->zeile;
        $s = XLSX_STIL[$stil];
        if ($formel !== null) {
            $v = is_numeric($wert) ? '<v>' . (0 + $wert) . '</v>' : '';
            $this->zeilen[$this->zeile][$spalte] = "<c r=\"$ref\" s=\"$s\"><f>" . xlsx_esc($formel) . "</f>$v</c>";
        } elseif ($wert === null || $wert === '') {
            $this->zeilen[$this->zeile][$spalte] = "<c r=\"$ref\" s=\"$s\"/>";
        } elseif (is_int($wert) || is_float($wert)) {
            $this->zeilen[$this->zeile][$spalte] = "<c r=\"$ref\" s=\"$s\"><v>" . (0 + $wert) . '</v></c>';
        } else {
            $this->zeilen[$this->zeile][$spalte] = "<c r=\"$ref\" s=\"$s\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . xlsx_esc((string) $wert) . '</t></is></c>';
        }
        return $ref;
    }

    public function neueZeile(?float $hoehe = null): int
    {
        $this->zeile++;
        $this->zeilen[$this->zeile] ??= [];
        if ($hoehe) { $this->hoehen[$this->zeile] = $hoehe; }
        return $this->zeile;
    }

    public function merge(int $von, int $bis): void
    {
        $this->merges[] = xlsx_spalte($von) . $this->zeile . ':' . xlsx_spalte($bis) . $this->zeile;
    }

    public function xml(bool $querformat = false): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
            '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>' .
            '<sheetFormatPr defaultRowHeight="15"/>';
        if ($this->breiten) {
            $x .= '<cols>';
            foreach ($this->breiten as $i => $b) { $n = $i + 1; $x .= "<col min=\"$n\" max=\"$n\" width=\"$b\" customWidth=\"1\"/>"; }
            $x .= '</cols>';
        }
        $x .= '<sheetData>';
        ksort($this->zeilen);
        foreach ($this->zeilen as $nr => $zellen) {
            ksort($zellen);
            $h = isset($this->hoehen[$nr]) ? ' ht="' . $this->hoehen[$nr] . '" customHeight="1"' : '';
            $x .= "<row r=\"$nr\"$h>" . implode('', $zellen) . '</row>';
        }
        $x .= '</sheetData>';
        if ($this->merges) {
            $x .= '<mergeCells count="' . count($this->merges) . '">';
            foreach ($this->merges as $m) { $x .= "<mergeCell ref=\"$m\"/>"; }
            $x .= '</mergeCells>';
        }
        $x .= '<pageMargins left="0.6" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>' .
            '<pageSetup paperSize="9" orientation="' . ($querformat ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="0"/>' .
            '<headerFooter><oddFooter>&amp;L&amp;8&amp;F&amp;R&amp;8Seite &amp;P / &amp;N</oddFooter></headerFooter>' .
            '</worksheet>';
        return $x;
    }
}

function export_xlsx(array $d): string
{
    $mitIst = $d['mit_ist'];
    $letzte = $mitIst ? 4 : 2; // letzte Spalte (0-basiert): A Position | B Budget | C Abrechnung | D Differenz | E Bemerkung
    $s = new XlsxBlatt();
    $s->breiten = $mitIst ? [54, 14, 14, 14, 36] : [54, 14, 40];

    $s->neueZeile(26);
    $s->zelle(0, ($d['status'] === 'budget' ? 'Budget: ' : 'Budget & Abrechnung: ') . $d['name'], 'titel');
    $s->merge(0, $letzte);
    $s->neueZeile();
    $s->zelle(0, trim(($d['zeitraum'] ? $d['zeitraum'] . '  ·  ' : '') . $d['status_text'] . '  ·  Stand ' . $d['stand']), 'hinweis');
    $s->merge(0, $letzte);
    if ($d['beschreibung'] !== '') {
        $s->neueZeile();
        $s->zelle(0, $d['beschreibung'], 'umbruch');
        $s->merge(0, $letzte);
    }

    // ---- Parameter
    $s->neueZeile();
    $s->neueZeile();
    $s->zelle(0, 'Eckdaten', 'kopf');
    $s->zelle(1, 'provisorisch', 'kopf_rechts');
    $s->zelle(2, 'definitiv', 'kopf_rechts');
    for ($i = 3; $i <= $letzte; $i++) { $s->zelle($i, '', 'kopf'); }
    foreach ($d['parameter'] as $p) {
        $s->neueZeile();
        $s->zelle(0, $p['label'] . ($p['einheit'] && $p['einheit'] !== 'Tage' ? ' (' . $p['einheit'] . ')' : ''), $p['formel'] ? 'fett' : 'standard');
        $stil = $p['einheit'] === 'CHF' ? 'zahl' : 'param';
        if ($p['paar']) {
            $s->zelle(1, $p['prov'], $stil);
            $s->zelle(2, $p['def'], $stil);
        } else {
            $s->zelle(1, $p['prov'], $stil);
        }
    }

    // ---- Tabellenkopf
    $kopf = function () use ($s, $mitIst, $letzte): void {
        $s->neueZeile();
        $s->neueZeile(18);
        $s->zelle(0, 'Position', 'kopf');
        $s->zelle(1, 'Budget', 'kopf_rechts');
        if ($mitIst) {
            $s->zelle(2, 'Abrechnung', 'kopf_rechts');
            $s->zelle(3, 'Differenz', 'kopf_rechts');
            $s->zelle(4, 'Bemerkung', 'kopf');
        } else {
            $s->zelle(2, 'Bemerkung', 'kopf');
        }
    };
    $bemerkungSpalte = $mitIst ? 4 : 2;

    $zwischentotale = ['ausgaben' => [], 'einnahmen' => [], 'lager' => []];
    $gruppeSchreiben = function (array $g) use ($s, $mitIst, $bemerkungSpalte, &$zwischentotale): void {
        $s->neueZeile();
        $s->neueZeile(18);
        $s->zelle(0, $g['label'], 'gruppe');
        for ($i = 1; $i <= $bemerkungSpalte; $i++) { $s->zelle($i, '', 'gruppe'); }
        $start = $s->zeile + 1;
        foreach ($g['zeilen'] as $z) {
            $s->neueZeile();
            $s->zelle(0, $z['label']);
            $s->zelle(1, $z['budget'], 'zahl');
            if ($mitIst) {
                $s->zelle(2, $z['ist'], 'zahl');
                $r = $s->zeile;
                $s->zelle(3, $z['ist'] - $z['budget'], 'zahl', ($g['typ'] === 'einnahmen' ? "C$r-B$r" : "C$r-B$r"));
            }
            $bem = $z['notiz'];
            if ($z['formel']) { $bem = trim('Formel: ' . $z['formel'] . ($bem !== '' ? ' · ' . $bem : '')); }
            $s->zelle($bemerkungSpalte, $bem, 'hinweis');
        }
        $ende = $s->zeile;
        $s->neueZeile();
        $s->zelle(0, 'Zwischentotal ' . $g['label'], 'zwischentotal_text');
        $s->zelle(1, $g['budget'], 'zwischentotal', $ende >= $start ? "SUM(B$start:B$ende)" : '0');
        if ($mitIst) {
            $s->zelle(2, $g['ist'], 'zwischentotal', $ende >= $start ? "SUM(C$start:C$ende)" : '0');
            $r = $s->zeile;
            $s->zelle(3, $g['ist'] - $g['budget'], 'zwischentotal', "C$r-B$r");
        }
        $s->zelle($bemerkungSpalte, '', 'zwischentotal_text');
        $zwischentotale[$g['typ']][] = $s->zeile;
        if ($g['typ'] === 'ausgaben' && !$g['zuschlag']) { $zwischentotale['lager'][] = $s->zeile; }
    };
    $totalZeile = function (string $label, float $budget, float $ist, array $zeilenRefs) use ($s, $mitIst, $bemerkungSpalte): int {
        $s->neueZeile(18);
        $s->zelle(0, $label, 'total_text');
        $fb = $zeilenRefs ? implode('+', array_map(static fn ($r) => "B$r", $zeilenRefs)) : '0';
        $s->zelle(1, $budget, 'total_zahl', $fb);
        if ($mitIst) {
            $s->zelle(2, $ist, 'total_zahl', $zeilenRefs ? implode('+', array_map(static fn ($r) => "C$r", $zeilenRefs)) : '0');
            $r = $s->zeile;
            $s->zelle(3, $ist - $budget, 'total_zahl', "C$r-B$r");
        }
        $s->zelle($bemerkungSpalte, '', 'total_text');
        return $s->zeile;
    };

    $kopf();
    $t = $d['total'];
    $hatZuschlag = false;
    foreach ($d['gruppen'] as $g) {
        if ($g['typ'] !== 'ausgaben') { continue; }
        if ($g['zuschlag'] && !$hatZuschlag) {
            $s->neueZeile();
            $totalZeile('Total Lagerausgaben', $t['budget']['lagerausgaben'], $t['ist']['lagerausgaben'], $zwischentotale['lager']);
            $hatZuschlag = true;
        }
        $gruppeSchreiben($g);
    }
    $s->neueZeile();
    $zAus = $totalZeile('Total Ausgaben', $t['budget']['ausgaben'], $t['ist']['ausgaben'], $zwischentotale['ausgaben']);

    foreach ($d['gruppen'] as $g) {
        if ($g['typ'] === 'einnahmen') { $gruppeSchreiben($g); }
    }
    $s->neueZeile();
    $zEin = $totalZeile('Total Einnahmen', $t['budget']['einnahmen'], $t['ist']['einnahmen'], $zwischentotale['einnahmen']);

    // ---- Bilanz
    $s->neueZeile();
    $s->neueZeile(18);
    $s->zelle(0, 'Bilanz', 'gruppe');
    for ($i = 1; $i <= $bemerkungSpalte; $i++) { $s->zelle($i, '', 'gruppe'); }
    $s->neueZeile();
    $s->zelle(0, 'Total Einnahmen');
    $s->zelle(1, $t['budget']['einnahmen'], 'zahl', "B$zEin");
    if ($mitIst) { $s->zelle(2, $t['ist']['einnahmen'], 'zahl', "C$zEin"); }
    $s->neueZeile();
    $s->zelle(0, 'Total Ausgaben');
    $s->zelle(1, $t['budget']['ausgaben'], 'zahl', "B$zAus");
    if ($mitIst) { $s->zelle(2, $t['ist']['ausgaben'], 'zahl', "C$zAus"); }
    $s->neueZeile(20);
    $r = $s->zeile;
    $s->zelle(0, 'Überschuss / Defizit', 'total_text');
    $s->zelle(1, $t['budget']['saldo'], $t['budget']['saldo'] < 0 ? 'saldo_neg' : 'saldo_pos', 'B' . ($r - 2) . '-B' . ($r - 1));
    if ($mitIst) {
        $s->zelle(2, $t['ist']['saldo'], $t['ist']['saldo'] < 0 ? 'saldo_neg' : 'saldo_pos', 'C' . ($r - 2) . '-C' . ($r - 1));
        $s->zelle(3, $t['ist']['saldo'] - $t['budget']['saldo'], 'total_zahl', "C$r-B$r");
    }
    $s->zelle($bemerkungSpalte, '', 'total_text');
    $s->neueZeile();
    $s->neueZeile();
    $s->zelle(0, 'Erstellt mit ' . $d['app'] . ' – Vorlage nach cudesch PBS.3055.05', 'hinweis');

    $blaetter = ['Budget' => $s->xml()];

    // ---- Belege
    if ($d['belege']) {
        $b = new XlsxBlatt();
        $b->breiten = [8, 12, 40, 34, 22, 14, 14, 40];
        $b->neueZeile(24);
        $b->zelle(0, 'Belege: ' . $d['name'], 'titel');
        $b->merge(0, 7);
        $b->neueZeile();
        $b->zelle(0, 'Stand ' . $d['stand'] . ' – Dateien im Nextcloud-Ordner «Belege»', 'hinweis');
        $b->merge(0, 7);
        $b->neueZeile();
        $b->neueZeile(18);
        foreach (['Nr.', 'Datum', 'Beschreibung', 'Budgetposition', 'Bezahlt von', 'Betrag', 'Rückerstattet', 'Datei'] as $i => $h) {
            $b->zelle($i, $h, $i === 5 ? 'kopf_rechts' : 'kopf');
        }
        $start = $b->zeile + 1;
        foreach ($d['belege'] as $bl) {
            $b->neueZeile();
            $b->zelle(0, $bl['nr']);
            $b->zelle(1, $bl['datum']);
            $b->zelle(2, $bl['beschreibung']);
            $b->zelle(3, $bl['position']);
            $b->zelle(4, $bl['bezahlt_von']);
            $b->zelle(5, $bl['betrag'], 'zahl');
            $b->zelle(6, $bl['rueckerstattet'] ? 'ja' : 'offen');
            $b->zelle(7, $bl['datei'] !== '' ? $bl['datei'] : '(ohne Datei)', 'hinweis');
        }
        $ende = $b->zeile;
        $b->neueZeile(18);
        $b->zelle(0, 'Total', 'total_text');
        for ($i = 1; $i <= 4; $i++) { $b->zelle($i, '', 'total_text'); }
        $b->zelle(5, array_sum(array_column($d['belege'], 'betrag')), 'total_zahl', "SUM(F$start:F$ende)");
        $b->zelle(6, '', 'total_text');
        $b->zelle(7, '', 'total_text');

        // Rueckerstattungen pro Person
        $offen = [];
        foreach ($d['belege'] as $bl) {
            if (!$bl['rueckerstattet'] && $bl['bezahlt_von'] !== '') { $offen[$bl['bezahlt_von']] = ($offen[$bl['bezahlt_von']] ?? 0) + $bl['betrag']; }
        }
        if ($offen) {
            ksort($offen, SORT_NATURAL | SORT_FLAG_CASE);
            $b->neueZeile();
            $b->neueZeile(18);
            $b->zelle(0, 'Offene Rückerstattungen', 'gruppe');
            for ($i = 1; $i <= 5; $i++) { $b->zelle($i, '', 'gruppe'); }
            foreach ($offen as $wer => $summe) {
                $b->neueZeile();
                $b->zelle(2, $wer);
                $b->zelle(5, round($summe, 2), 'zahl');
            }
        }
        $blaetter['Belege'] = $b->xml(true);
    }

    return xlsx_paket($blaetter, $d['name']);
}

function xlsx_paket(array $blaetter, string $titel): string
{
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' .
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
        '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
        '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' .
        '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
    $wbSheets = '';
    $wbRels = '';
    $dateien = [];
    $i = 0;
    foreach ($blaetter as $name => $xml) {
        $i++;
        $ct .= "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $wbSheets .= '<sheet name="' . xlsx_esc(mb_substr($name, 0, 31)) . "\" sheetId=\"$i\" r:id=\"rId$i\"/>";
        $wbRels .= "<Relationship Id=\"rId$i\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$i.xml\"/>";
        $dateien["xl/worksheets/sheet$i.xml"] = $xml;
    }
    $ct .= '</Types>';
    $wbRels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $jetzt = gmdate('Y-m-d\TH:i:s\Z');
    return zip_bauen([
        '[Content_Types].xml' => $ct,
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>' .
            '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>',
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' .
            '<dc:title>' . xlsx_esc($titel) . '</dc:title><dc:creator>' . xlsx_esc(env('APP_NAME', 'Riko Budget')) . '</dc:creator>' .
            "<dcterms:created xsi:type=\"dcterms:W3CDTF\">$jetzt</dcterms:created><dcterms:modified xsi:type=\"dcterms:W3CDTF\">$jetzt</dcterms:modified></cp:coreProperties>",
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Riko Budget</Application></Properties>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
            "<bookViews><workbookView/></bookViews><sheets>$wbSheets</sheets><calcPr calcId=\"191029\" fullCalcOnLoad=\"1\"/></workbook>",
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>',
        'xl/styles.xml' => xlsx_styles(),
    ] + $dateien);
}

function xlsx_styles(): string
{
    // Farben: Dunkelgruen (Kopf), Hellgruen (Gruppe), Grau (Totale)
    $zahl = 164;
    $param = 165;
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
        '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00;[Red]-#,##0.00"/><numFmt numFmtId="165" formatCode="#,##0.##"/></numFmts>' .
        '<fonts count="7">' .
        '<font><sz val="10"/><name val="Arial"/></font>' .
        '<font><b/><sz val="10"/><name val="Arial"/></font>' .
        '<font><b/><sz val="15"/><color rgb="FF1F4E3D"/><name val="Arial"/></font>' .
        '<font><i/><sz val="9"/><color rgb="FF6B7280"/><name val="Arial"/></font>' .
        '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Arial"/></font>' .
        '<font><b/><sz val="11"/><color rgb="FF15803D"/><name val="Arial"/></font>' .
        '<font><b/><sz val="11"/><color rgb="FFB91C1C"/><name val="Arial"/></font>' .
        '</fonts>' .
        '<fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>' .
        '<fill><patternFill patternType="solid"><fgColor rgb="FFE6F0EA"/></patternFill></fill>' .
        '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E3D"/></patternFill></fill>' .
        '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2EF"/></patternFill></fill></fills>' .
        '<borders count="4"><border/>' .
        '<border><top style="thin"><color rgb="FF9CA3AF"/></top></border>' .
        '<border><bottom style="thin"><color rgb="FF9CA3AF"/></bottom></border>' .
        '<border><top style="thin"><color rgb="FF1F4E3D"/></top><bottom style="double"><color rgb="FF1F4E3D"/></bottom></border>' .
        '</borders>' .
        '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' .
        '<cellXfs count="16">' .
        '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' .                                                   // 0 standard
        '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="center"/></xf>' .   // 1 titel
        '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>' .                                     // 2 fett
        '<xf numFmtId="0" fontId="1" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>' . // 3 gruppe
        "<xf numFmtId=\"$zahl\" fontId=\"0\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\"/>" .              // 4 zahl
        "<xf numFmtId=\"$zahl\" fontId=\"1\" fillId=\"0\" borderId=\"1\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyBorder=\"1\"/>" . // 5 zwischentotal
        '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>' .                                     // 6 hinweis
        "<xf numFmtId=\"$zahl\" fontId=\"1\" fillId=\"4\" borderId=\"3\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\"/>" . // 7 total_zahl
        '<xf numFmtId="0" fontId="1" fillId="4" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>' .       // 8 total_text
        "<xf numFmtId=\"$zahl\" fontId=\"5\" fillId=\"4\" borderId=\"3\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\"/>" . // 9 saldo_pos
        "<xf numFmtId=\"$zahl\" fontId=\"6\" fillId=\"4\" borderId=\"3\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\"/>" . // 10 saldo_neg
        '<xf numFmtId="0" fontId="4" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment vertical="center"/></xf>' . // 11 kopf
        "<xf numFmtId=\"$param\" fontId=\"0\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\"/>" .             // 12 param
        '<xf numFmtId="0" fontId="4" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' . // 13 kopf_rechts
        '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>' .                     // 14 zwischentotal_text
        '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>' . // 15 umbruch
        '</cellXfs>' .
        '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>' .
        '</styleSheet>';
}

function export_pdf(array $d): string
{
    return pdf_bericht($d);
}
