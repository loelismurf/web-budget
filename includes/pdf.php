<?php
/**
 * Minimaler PDF-Writer (Helvetica/Helvetica-Bold, WinAnsi, A4) und Budget-Bericht.
 * Koordinaten in mm ab oben links; Text-y = Grundlinie.
 */

declare(strict_types=1);

final class PdfDoc
{
    public const B = 210.0;
    public const H = 297.0;
    private const PT = 72 / 25.4;
    private array $seiten = [];
    private int $aktiv = -1;

    // Zeichenbreiten (1/1000 em) fuer ASCII 32..126
    private const W_REG = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
    private const W_BOLD = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584];

    public function seite(): void
    {
        $this->seiten[] = '';
        $this->aktiv = count($this->seiten) - 1;
    }

    public function anzahlSeiten(): int { return count($this->seiten); }
    public function aufSeite(int $i): void { $this->aktiv = $i; }

    private function farbe(array $rgb): string
    {
        return sprintf('%.3F %.3F %.3F', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    private static function kodieren(string $t): string
    {
        $t = str_replace(["\r", "\n", "\t", '→', '−', '’', '‘', '“', '”'], [' ', ' ', ' ', '->', '-', "'", "'", '"', '"'], $t);
        $b = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $t);
        if ($b === false) { $b = mb_convert_encoding($t, 'Windows-1252', 'UTF-8'); }
        return $b;
    }

    public function breite(string $text, bool $fett = false, float $groesse = 9): float
    {
        $tab = $fett ? self::W_BOLD : self::W_REG;
        $w = 0;
        $bytes = self::kodieren($text);
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $o = ord($bytes[$i]);
            if ($o >= 32 && $o <= 126) { $w += $tab[$o - 32]; }
            elseif (in_array($o, [0xC4, 0xD6, 0xDC, 0xC9, 0xC0], true)) { $w += 722; }   // Grossbuchstaben mit Akzent
            elseif ($o === 0xD7) { $w += 584; }                                             // ×
            elseif ($o === 0x96) { $w += 556; }                                             // –
            elseif ($o === 0xB7) { $w += 278; }                                             // ·
            else { $w += $fett ? 611 : 556; }
        }
        return $w / 1000 * $groesse / self::PT;
    }

    public function text(float $x, float $y, string $text, bool $fett = false, float $groesse = 9, array $rgb = [17, 24, 39], string $ausrichtung = 'L'): void
    {
        if ($text === '') { return; }
        if ($ausrichtung === 'R') { $x -= $this->breite($text, $fett, $groesse); }
        elseif ($ausrichtung === 'C') { $x -= $this->breite($text, $fett, $groesse) / 2; }
        $t = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::kodieren($text));
        $this->seiten[$this->aktiv] .= sprintf("BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $this->farbe($rgb), $fett ? 'F2' : 'F1', $groesse, $x * self::PT, (self::H - $y) * self::PT, $t);
    }

    /** Text auf Breite kuerzen (mit …). */
    public function kuerzen(string $text, float $max, bool $fett = false, float $groesse = 9): string
    {
        if ($this->breite($text, $fett, $groesse) <= $max) { return $text; }
        while (mb_strlen($text) > 1 && $this->breite($text . '...', $fett, $groesse) > $max) { $text = mb_substr($text, 0, -1); }
        return rtrim($text) . '...';
    }

    /** Zeilenumbruch; gibt Zeilen zurueck. */
    public function umbrechen(string $text, float $max, bool $fett = false, float $groesse = 9): array
    {
        $zeilen = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $absatz) {
            $z = '';
            foreach (preg_split('/\s+/', trim($absatz)) as $wort) {
                $k = $z === '' ? $wort : "$z $wort";
                if ($z !== '' && $this->breite($k, $fett, $groesse) > $max) { $zeilen[] = $z; $z = $wort; } else { $z = $k; }
            }
            $zeilen[] = $z;
        }
        return $zeilen;
    }

    public function rechteck(float $x, float $y, float $b, float $h, array $rgb): void
    {
        $this->seiten[$this->aktiv] .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $this->farbe($rgb), $x * self::PT, (self::H - $y - $h) * self::PT, $b * self::PT, $h * self::PT);
    }

    public function linie(float $x1, float $y1, float $x2, float $y2, float $staerke = 0.4, array $rgb = [156, 163, 175]): void
    {
        $this->seiten[$this->aktiv] .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $this->farbe($rgb), $staerke, $x1 * self::PT, (self::H - $y1) * self::PT, $x2 * self::PT, (self::H - $y2) * self::PT);
    }

    public function ausgabe(string $titel = ''): string
    {
        $obj = [];
        $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $seitenObj = [];
        foreach ($this->seiten as $inhalt) {
            $kids[] = "$n 0 R";
            $komp = gzcompress($inhalt, 6);
            $seitenObj[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $seitenObj[$n + 1] = '<< /Length ' . strlen($komp) . " /Filter /FlateDecode >>\nstream\n" . $komp . "\nendstream";
            $n += 2;
        }
        $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $obj[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $obj[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $obj += $seitenObj;
        $infoNr = $n;
        $t = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::kodieren($titel));
        $obj[$infoNr] = "<< /Title ($t) /Producer (Riko Budget) /CreationDate (D:" . gmdate('YmdHis') . "Z) >>";
        ksort($obj);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offs = [];
        foreach ($obj as $nr => $body) {
            $offs[$nr] = strlen($pdf);
            $pdf .= "$nr 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $max = max(array_keys($obj));
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) { $pdf .= sprintf("%010d 00000 n \n", $offs[$i]); }
        $pdf .= 'trailer << /Size ' . ($max + 1) . " /Root 1 0 R /Info $infoNr 0 R >>\nstartxref\n$xref\n%%EOF";
        return $pdf;
    }
}

function pdf_chf(float $x): string
{
    return ($x < 0 ? '-' : '') . number_format(abs($x), 2, '.', "'");
}

function pdf_zahl(float $x): string
{
    return rtrim(rtrim(number_format($x, 2, '.', "'"), '0'), '.');
}

function pdf_bericht(array $d): string
{
    $pdf = new PdfDoc();
    $mitIst = $d['mit_ist'];
    $L = 16.0;
    $R = PdfDoc::B - 16.0;
    $gruen = [31, 78, 61];
    $hell = [230, 240, 234];
    $grau = [107, 114, 128];
    $unten = PdfDoc::H - 20;
    // Spalten (rechte Kanten)
    $sp = $mitIst ? ['budget' => 130.0, 'ist' => 160.0, 'diff' => $R] : ['budget' => $R];
    $labelMax = ($mitIst ? 100.0 : 140.0) - $L;
    $y = 0.0;

    $kopfzeile = function () use ($pdf, $d, $L, $R, $gruen, $grau, &$y): void {
        $pdf->seite();
        $pdf->rechteck(0, 0, PdfDoc::B, 4, $gruen);
        $pdf->text($L, 13, $pdf->kuerzen($d['name'], 120, true, 9), true, 9, $gruen);
        $pdf->text($R, 13, $d['status_text'], false, 8, $grau, 'R');
        $pdf->linie($L, 15.5, $R, 15.5, 0.3);
        $y = 24;
    };
    $platz = function (float $hoehe) use (&$y, $unten, $kopfzeile, &$tabKopf): void {
        if ($y + $hoehe > $unten) { $kopfzeile(); if ($tabKopf) { ($tabKopf)(); } }
    };
    $tabKopf = null;

    // ---------------------------------------------------- Titelseite / Kopf
    $pdf->seite();
    $pdf->rechteck(0, 0, PdfDoc::B, 38, $gruen);
    $pdf->text($L, 15, $d['status'] === 'budget' ? 'BUDGET' : 'BUDGET & ABRECHNUNG', true, 9, [187, 222, 200]);
    foreach (array_slice($pdf->umbrechen($d['name'], $R - $L, true, 18), 0, 2) as $i => $z) {
        $pdf->text($L, 24 + $i * 7, $z, true, 18, [255, 255, 255]);
    }
    $info = trim(($d['zeitraum'] !== '' ? $d['zeitraum'] . '   ·   ' : '') . $d['status_text'] . '   ·   Stand ' . $d['stand']);
    $pdf->text($L, 47, $info, false, 9, $grau);
    $y = 54;
    if ($d['beschreibung'] !== '') {
        foreach (array_slice($pdf->umbrechen($d['beschreibung'], $R - $L, false, 9), 0, 6) as $z) { $pdf->text($L, $y, $z, false, 9); $y += 4.5; }
        $y += 3;
    }

    // ---------------------------------------------------- Kennzahlen-Kacheln
    $t = $d['total'];
    $spalte = $mitIst ? 'ist' : 'budget';
    $kacheln = [
        ['Ausgaben' . ($mitIst ? ' (Abrechnung)' : ''), pdf_chf($t[$spalte]['ausgaben']), [17, 24, 39]],
        ['Einnahmen' . ($mitIst ? ' (Abrechnung)' : ''), pdf_chf($t[$spalte]['einnahmen']), [17, 24, 39]],
        [$t[$spalte]['saldo'] < 0 ? 'Defizit' : 'Überschuss', pdf_chf($t[$spalte]['saldo']), $t[$spalte]['saldo'] < 0 ? [185, 28, 28] : [21, 128, 61]],
    ];
    $kb = ($R - $L - 8) / 3;
    foreach ($kacheln as $i => [$titel, $wert, $farbe]) {
        $x = $L + $i * ($kb + 4);
        $pdf->rechteck($x, $y, $kb, 17, [243, 246, 244]);
        $pdf->rechteck($x, $y, 1.2, 17, $farbe === [17, 24, 39] ? $gruen : $farbe);
        $pdf->text($x + 4, $y + 6, $titel, false, 8, $grau);
        $pdf->text($x + 4, $y + 13, 'CHF ' . $wert, true, 12, $farbe);
    }
    $y += 25;

    // ---------------------------------------------------- Eckdaten
    $pdf->text($L, $y, 'Eckdaten', true, 11, $gruen);
    $pdf->text(150, $y, 'provisorisch', true, 8, $grau, 'R');
    $pdf->text($R, $y, 'definitiv', true, 8, $grau, 'R');
    $y += 2;
    $pdf->linie($L, $y, $R, $y, 0.6, $gruen);
    $y += 5;
    foreach ($d['parameter'] as $p) {
        $platz(5);
        $fmt = $p['einheit'] === 'CHF' ? 'pdf_chf' : 'pdf_zahl';
        $pdf->text($L, $y, $pdf->kuerzen($p['label'] . ($p['einheit'] === 'CHF' ? ' (CHF)' : ''), 110), $p['formel']);
        $pdf->text(150, $y, $fmt($p['prov']), $p['formel'], 9, [17, 24, 39], 'R');
        if ($p['paar']) { $pdf->text($R, $y, $fmt($p['def']), $p['formel'], 9, [17, 24, 39], 'R'); }
        $y += 4.8;
    }
    $y += 6;

    // ---------------------------------------------------- Haupttabelle
    $tabKopf = function () use ($pdf, $L, $R, $sp, $mitIst, $gruen, &$y): void {
        $pdf->rechteck($L, $y - 4.5, $R - $L, 7, $gruen);
        $pdf->text($L + 2, $y, 'Position', true, 8.5, [255, 255, 255]);
        $pdf->text($sp['budget'] - 1, $y, 'Budget', true, 8.5, [255, 255, 255], 'R');
        if ($mitIst) {
            $pdf->text($sp['ist'] - 1, $y, 'Abrechnung', true, 8.5, [255, 255, 255], 'R');
            $pdf->text($sp['diff'] - 1, $y, 'Differenz', true, 8.5, [255, 255, 255], 'R');
        }
        $y += 7;
    };
    $platz(30);
    ($tabKopf)();

    $werte = function (float $b, float $i, bool $fett, array $farbe = [17, 24, 39]) use ($pdf, $sp, $mitIst, &$y): void {
        $pdf->text($sp['budget'] - 1, $y, pdf_chf($b), $fett, 9, $farbe, 'R');
        if ($mitIst) {
            $pdf->text($sp['ist'] - 1, $y, pdf_chf($i), $fett, 9, $farbe, 'R');
            $diff = $i - $b;
            $pdf->text($sp['diff'] - 1, $y, abs($diff) < 0.005 ? '–' : pdf_chf($diff), $fett, 9, abs($diff) < 0.005 ? [156, 163, 175] : $farbe, 'R');
        }
    };
    $gruppe = function (array $g) use ($pdf, $L, $R, $hell, $gruen, $grau, $labelMax, $werte, $platz, &$y): void {
        $platz(7 + 5 * min(3, count($g['zeilen'])) + 7);
        $y += 1.5;
        $pdf->rechteck($L, $y - 4.3, $R - $L, 6.5, $hell);
        $pdf->text($L + 2, $y, $g['label'], true, 9.5, $gruen);
        $y += 6.2;
        foreach ($g['zeilen'] as $z) {
            $platz(5);
            $pdf->text($L + 3, $y, $pdf->kuerzen($z['label'], $labelMax - 3));
            if ($z['formel']) { $pdf->text($L + 3 + min($labelMax - 3, $pdf->breite($z['label'])) + 1.5, $y, 'ƒ', false, 7, $grau); }
            $werte($z['budget'], $z['ist'], false);
            $y += 4.8;
        }
        $platz(6);
        $pdf->linie($L, $y - 3.2, $R, $y - 3.2, 0.3);
        $pdf->text($L + 3, $y + 0.6, 'Zwischentotal ' . $g['label'], true, 8.5);
        $y += 0.6;
        $werte($g['budget'], $g['ist'], true);
        $y += 6;
    };
    $total = function (string $label, array $budgetTotal, array $istTotal, string $feld, bool $saldo = false) use ($pdf, $L, $R, $werte, $platz, $gruen, &$y): void {
        $platz(10);
        $y += 1;
        $pdf->rechteck($L, $y - 4.6, $R - $L, 7, [238, 242, 239]);
        $pdf->linie($L, $y - 4.6, $R, $y - 4.6, 0.6, $gruen);
        $pdf->text($L + 2, $y, $label, true, 9.5);
        $b = $budgetTotal[$feld];
        $i = $istTotal[$feld];
        $farbe = [17, 24, 39];
        if ($saldo) { $farbe = ($istTotal === $budgetTotal ? $b : $i) < 0 ? [185, 28, 28] : [21, 128, 61]; }
        $werte($b, $i, true, $farbe);
        $y += 9;
    };

    $hatZuschlag = false;
    foreach ($d['gruppen'] as $g) {
        if ($g['typ'] !== 'ausgaben') { continue; }
        if ($g['zuschlag'] && !$hatZuschlag) { $total('Total Lagerausgaben', $t['budget'], $t['ist'], 'lagerausgaben'); $hatZuschlag = true; }
        $gruppe($g);
    }
    $total('Total Ausgaben', $t['budget'], $t['ist'], 'ausgaben');
    $y += 3;
    foreach ($d['gruppen'] as $g) {
        if ($g['typ'] === 'einnahmen') { $gruppe($g); }
    }
    $total('Total Einnahmen', $t['budget'], $t['ist'], 'einnahmen');
    $y += 3;

    // Bilanz
    $platz(30);
    $pdf->rechteck($L, $y - 4.3, $R - $L, 6.5, $hell);
    $pdf->text($L + 2, $y, 'Bilanz', true, 9.5, $gruen);
    $y += 6.2;
    $pdf->text($L + 3, $y, 'Total Einnahmen');
    $werte($t['budget']['einnahmen'], $t['ist']['einnahmen'], false);
    $y += 4.8;
    $pdf->text($L + 3, $y, 'Total Ausgaben');
    $werte($t['budget']['ausgaben'], $t['ist']['ausgaben'], false);
    $y += 6;
    $saldo = $mitIst ? $t['ist']['saldo'] : $t['budget']['saldo'];
    $total($saldo < 0 ? 'Defizit' : 'Überschuss', $t['budget'], $mitIst ? $t['ist'] : $t['budget'], 'saldo', true);

    // ---------------------------------------------------- Belege
    if ($mitIst && $d['belege']) {
        $tabKopf = null;
        $kopfzeile();
        $pdf->text($L, $y, 'Belegliste', true, 13, $gruen);
        $y += 8;
        $cols = [['Nr.', $L + 1, 'L'], ['Datum', $L + 14, 'L'], ['Beschreibung', $L + 34, 'L'], ['Position', $L + 96, 'L'], ['Bezahlt von', $L + 138, 'L'], ['Betrag', $R - 1, 'R']];
        $belegKopf = function () use ($pdf, $cols, $L, $R, $gruen, &$y): void {
            $pdf->rechteck($L, $y - 4.5, $R - $L, 7, $gruen);
            foreach ($cols as [$t, $x, $a]) { $pdf->text($x, $y, $t, true, 8.5, [255, 255, 255], $a); }
            $y += 7;
        };
        $tabKopf = $belegKopf;
        $belegKopf();
        $summe = 0.0;
        foreach ($d['belege'] as $i => $bl) {
            $platz(5);
            if ($i % 2 === 1) { $pdf->rechteck($L, $y - 3.6, $R - $L, 4.8, [248, 250, 249]); }
            $pdf->text($L + 1, $y, $bl['nr'], false, 8);
            $pdf->text($L + 14, $y, $bl['datum'], false, 8);
            $pdf->text($L + 34, $y, $pdf->kuerzen($bl['beschreibung'] . ($bl['datei'] === '' ? ' (ohne Datei)' : ''), 60, false, 8), false, 8);
            $pdf->text($L + 96, $y, $pdf->kuerzen($bl['position'], 40, false, 8), false, 8, $grau);
            $pdf->text($L + 138, $y, $pdf->kuerzen($bl['bezahlt_von'] . ($bl['rueckerstattet'] ? ' (erstattet)' : ''), 22, false, 8), false, 8);
            $pdf->text($R - 1, $y, pdf_chf($bl['betrag']), false, 8, [17, 24, 39], 'R');
            $summe += $bl['betrag'];
            $y += 4.8;
        }
        $platz(8);
        $pdf->linie($L, $y - 3, $R, $y - 3, 0.6, $gruen);
        $pdf->text($L + 1, $y + 1, 'Total Belege', true, 9);
        $pdf->text($R - 1, $y + 1, pdf_chf($summe), true, 9, [17, 24, 39], 'R');
        $y += 10;

        $offen = [];
        foreach ($d['belege'] as $bl) {
            if (!$bl['rueckerstattet'] && $bl['bezahlt_von'] !== '') { $offen[$bl['bezahlt_von']] = ($offen[$bl['bezahlt_von']] ?? 0) + $bl['betrag']; }
        }
        if ($offen) {
            ksort($offen, SORT_NATURAL | SORT_FLAG_CASE);
            $tabKopf = null;
            $platz(12 + 5 * count($offen));
            $pdf->text($L, $y, 'Offene Rückerstattungen', true, 11, $gruen);
            $y += 6;
            foreach ($offen as $wer => $s) {
                $platz(5);
                $pdf->text($L + 2, $y, $wer);
                $pdf->text($L + 90, $y, 'CHF ' . pdf_chf($s), true, 9, [17, 24, 39], 'R');
                $y += 4.8;
            }
        }
    }

    // ---------------------------------------------------- Fusszeilen
    $n = $pdf->anzahlSeiten();
    for ($i = 0; $i < $n; $i++) {
        $pdf->aufSeite($i);
        $pdf->linie($L, PdfDoc::H - 12, $R, PdfDoc::H - 12, 0.3);
        $pdf->text($L, PdfDoc::H - 8, $d['app'] . ' · Vorlage nach cudesch PBS.3055.05 · Stand ' . $d['stand'], false, 7, $grau);
        $pdf->text($R, PdfDoc::H - 8, 'Seite ' . ($i + 1) . ' / ' . $n, false, 7, $grau, 'R');
    }
    return $pdf->ausgabe($d['name']);
}
