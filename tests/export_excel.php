<?php
/**
 * Erzeugt Test-XLSX-Dateien mit Formeln und die von der App berechneten Sollwerte.
 *   php tests/export_excel.php <ausgabeordner>
 * Danach mit Excel nachrechnen und vergleichen (Windows):
 *   powershell -File tests/export_excel_pruefen.ps1 <ausgabeordner>
 */

declare(strict_types=1);

if (!function_exists('env')) {
    function env(string $k, ?string $default = null): ?string { return $default; }
}
require __DIR__ . '/../includes/export.php';

$ziel = rtrim($argv[1] ?? (__DIR__ . '/ausgabe'), '/\\');
if (!is_dir($ziel)) { mkdir($ziel, 0777, true); }

// ---- Fall 1: PBS-Vorlage mit den Werten aus testfaelle.json
$t = json_decode((string) file_get_contents(__DIR__ . '/testfaelle.json'), true);
$pbs = json_decode((string) file_get_contents(__DIR__ . '/../vorlagen/pbs_lagerbudget.json'), true);
foreach ($pbs['parameter'] as &$p) {
    $w = $t['budget']['parameter'][$p['key']] ?? null;
    if ($w === null) { continue; }
    if (is_array($w)) { $p['prov'] = $w[0]; $p['def'] = $w[1]; } else { $p['wert'] = $w; }
}
unset($p);
// weitere Personenkategorien (eine ohne Lagerbeitrag)
array_push($pbs['parameter'], ...$t['budget']['zusatz_personen']);
$pbs = personen_normalisieren($pbs);
foreach ($pbs['gruppen'] as &$g) {
    foreach ($g['positionen'] as &$pos) {
        if (isset($t['budget']['werte'][$pos['key']])) { [$pos['budget'], $pos['ist']] = $t['budget']['werte'][$pos['key']]; }
    }
}
unset($g, $pos);
$pbsBelege = [
    beleg(1, 'kurtaxe', 20.0, 'Anna', false),
    beleg(2, 'kurtaxe', 29.0, 'Ben', true),
    beleg(3, 'verbrauchsmaterial', 233.75, 'Anna', false),
    beleg(4, 'verpflegung', 2980.4, 'Küche', false),
    beleg(5, null, 12.5, 'Ben', false),
];

// ---- Fall 2: knifflige Formeln (Vorzeichen, Division durch 0, Rundung, Zirkelbezug, Sonderzeichen)
$knifflig = [
    'parameter' => [
        ['key' => 'a', 'label' => 'A (Paar)', 'paar' => true, 'prov' => 4, 'def' => 0],
        ['key' => 'b', 'label' => 'B (null)', 'wert' => 0],
        ['key' => 'f', 'label' => 'F (Formel)', 'formel' => 'a * 2 + gruppe_x'],
    ],
    'gruppen' => [
        ['key' => 'x', 'label' => 'Gruppe X', 'typ' => 'ausgaben', 'positionen' => [
            ['key' => 'p1', 'label' => 'P1', 'budget' => 100, 'ist' => 90],
            ['key' => 'p2', 'label' => 'P2', 'formel' => '-(p1 + 3) * -2 / b + (p1 - (2 - 1)) / 3'],
            ['key' => 'p3', 'label' => 'P3', 'formel' => 'ceil(p1 / 7) + floor(-1.5) + round(p1 / 3, 1) + min() + max(p1, 5) + ceil(-2.5)', 'formel_ist' => true],
            ['key' => 'p4', 'label' => 'P4', 'formel' => 'mround(-p1 * 0.013, 0.05) + mround(p1 / 3) + round(-2.5)', 'formel_ist' => true],
            ['key' => 'p5', 'label' => 'P5', 'formel' => 'mround(p1 + 1, a)', 'formel_ist' => true],
            ['key' => 'p6', 'label' => 'P6', 'formel' => 'p1 * a / a - -1 - f', 'formel_ist' => true],
            ['key' => 'c1', 'label' => 'Zirkel 1', 'formel' => 'c2 + 1'],
            ['key' => 'c2', 'label' => 'Zirkel 2', 'formel' => 'c1 + 1'],
            ['key' => 'u1', 'label' => 'Unbekannt', 'formel' => 'gibtsnicht * 2', 'budget' => 7],
        ]],
        ['key' => 'z', 'label' => 'Zuschlag', 'typ' => 'ausgaben', 'zuschlag' => true, 'positionen' => [
            ['key' => 'z1', 'label' => 'Reserve 10%', 'formel' => 'mround(0.1 * lagerausgaben, 1)', 'formel_ist' => true],
        ]],
        ['key' => 'y', 'label' => 'Gruppe Y (nach Zuschlag)', 'typ' => 'ausgaben', 'positionen' => [
            ['key' => 'y1', 'label' => 'Y1', 'budget' => 50],
            ['key' => 'y2', 'label' => 'weiteres', 'budget' => 5],
        ]],
        ['key' => 'leer', 'label' => 'Leere Gruppe', 'typ' => 'ausgaben', 'positionen' => []],
        ['key' => 'e', 'label' => 'Einnahmen', 'typ' => 'einnahmen', 'positionen' => [
            ['key' => 'e1', 'label' => 'E1', 'formel' => 'ausgaben - 10 + f / 4', 'formel_ist' => true],
            ['key' => 'e2', 'label' => 'Spende * "gross" ?', 'budget' => 30],
            ['key' => 'e3', 'label' => 'weiteres', 'budget' => 1],
            ['key' => 'e4', 'label' => '=Gleich', 'budget' => 2],
        ]],
    ],
];
$kniffligBelege = [
    beleg(1, 'e2', 40.0, 'Anna', false),
    beleg(2, 'e3', 3.0, 'Anna', false),
    beleg(3, 'y2', 4.0, 'Anna', true),
    beleg(4, 'e4', 6.5, 'Ben', false),
    beleg(5, 'y1', 55.55, 'Ben', false),
];

$soll = [];
foreach (['pbs' => [$pbs, $pbsBelege], 'knifflig' => [$knifflig, $kniffligBelege]] as $name => [$inhalt, $belege]) {
    $inhalt = budget_inhalt_validieren($inhalt);
    $summen = [];
    foreach ($belege as $bl) { if ($bl['position_key'] !== null) { $summen[$bl['position_key']] = ($summen[$bl['position_key']] ?? 0) + $bl['betrag']; } }
    $varianten = [
        'budget' => ['budget', $inhalt],
        'abrechnung_offen' => ['abrechnung', $inhalt],
        'abrechnung_eingefroren' => ['abrechnung', budget_einfrieren($inhalt, $summen)],
    ];
    foreach ($varianten as $v => [$status, $inh]) {
        $budget = ['name' => "Test $name $v", 'beschreibung' => '', 'datum_von' => '2026-07-01', 'datum_bis' => '2026-07-08', 'status' => $status, 'inhalt' => $inh];
        $xlsx = export_xlsx(bericht_daten($budget, $belege));
        $datei = "$name-$v.xlsx";
        file_put_contents("$ziel/$datei", $xlsx);
        $soll[$datei] = formelzellen($xlsx);
    }
}
file_put_contents("$ziel/soll.json", json_encode($soll, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$anzahl = array_sum(array_map(static fn ($d) => array_sum(array_map('count', $d)), $soll));
echo count($soll) . " Dateien, $anzahl Formelzellen nach $ziel\n";

function beleg(int $nr, ?string $pos, float $betrag, string $wer, bool $zurueck): array
{
    return ['nr' => $nr, 'datum' => '2026-07-0' . min(9, $nr), 'beschreibung' => "Beleg $nr", 'position_key' => $pos, 'bezahlt_von' => $wer,
        'betrag' => $betrag, 'rueckerstattet' => $zurueck, 'datei_name' => ''];
}

/** Formelzellen mit dem von der App berechneten Wert pro Blatt: ['Budget' => ['B12' => ['f' => ..., 'v' => ...]]] */
function formelzellen(string $xlsx): array
{
    $dateien = zip_lesen($xlsx);
    preg_match_all('/<sheet name="([^"]+)"/', $dateien['xl/workbook.xml'], $namen);
    $out = [];
    foreach ($namen[1] as $i => $blatt) {
        $xml = $dateien['xl/worksheets/sheet' . ($i + 1) . '.xml'];
        preg_match_all('#<c r="([A-Z]+\d+)"[^>]*><f>(.*?)</f>(?:<v>(.*?)</v>)?</c>#', $xml, $m, PREG_SET_ORDER);
        foreach ($m as $z) { $out[html_entity_decode($blatt)][$z[1]] = ['f' => html_entity_decode($z[2], ENT_XML1 | ENT_QUOTES), 'v' => (float) ($z[3] ?? 0)]; }
    }
    return $out;
}

/** Minimaler Leser fuer die von zip_bauen() erzeugten Archive (ZipArchive fehlt evtl.). */
function zip_lesen(string $zip): array
{
    $out = [];
    $pos = 0;
    while (substr($zip, $pos, 4) === "PK\x03\x04") {
        $k = unpack('Vsig/vver/vflag/vmeth/vzeit/vdatum/Vcrc/Vkomp/Vgross/vnlen/vxlen', substr($zip, $pos, 30));
        $name = substr($zip, $pos + 30, $k['nlen']);
        $daten = substr($zip, $pos + 30 + $k['nlen'] + $k['xlen'], $k['komp']);
        $out[$name] = $k['meth'] === 8 ? gzinflate($daten) : $daten;
        $pos += 30 + $k['nlen'] + $k['xlen'] + $k['komp'];
    }
    return $out;
}
