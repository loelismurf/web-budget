<?php
/**
 * Paritaetstest Server-Berechnung: php tests/paritaet.php > ausgabe_php.json
 * Vergleich mit JS: node tests/paritaet.mjs > ausgabe_js.json  (Ausgaben muessen identisch sein)
 */

declare(strict_types=1);

require __DIR__ . '/../includes/budget_logik.php';

$t = json_decode((string) file_get_contents(__DIR__ . '/testfaelle.json'), true);
$out = ['formeln' => [], 'fehler' => [], 'budget' => null, 'eingefroren' => null, 'alt' => null];
foreach ($t['formeln'] as [$f, $vars, $soll]) {
    $ist = formel_auswerten(formel_parsen($f), static fn ($n) => (float) ($vars[$n] ?? 0));
    $out['formeln'][] = [$f, round($ist, 6), abs($ist - $soll) < 1e-9];
}
foreach ($t['fehler'] as $f) {
    try { formel_parsen($f); $out['fehler'][] = [$f, false]; } catch (FormelFehler $e) { $out['fehler'][] = [$f, true]; }
}

$inhalt = json_decode((string) file_get_contents(__DIR__ . '/../vorlagen/pbs_lagerbudget.json'), true);
foreach ($inhalt['parameter'] as &$p) {
    $w = $t['budget']['parameter'][$p['key']] ?? null;
    if ($w === null) { continue; }
    if (is_array($w)) { $p['prov'] = $w[0]; $p['def'] = $w[1]; } else { $p['wert'] = $w; }
}
unset($p);
array_push($inhalt['parameter'], ...$t['budget']['zusatz_personen']);
foreach ($inhalt['gruppen'] as &$g) {
    foreach ($g['positionen'] as &$pos) {
        if (isset($t['budget']['werte'][$pos['key']])) { [$pos['budget'], $pos['ist']] = $t['budget']['werte'][$pos['key']]; }
    }
}
unset($g, $pos);
$inhalt = budget_inhalt_validieren($inhalt);
$r = budget_berechnen($inhalt, $t['budget']['belege']);
$out['budget'] = ['inhalt_parameter' => $inhalt['parameter'], 'total' => $r['total'], 'gruppen' => $r['gruppen'], 'positionen' => $r['positionen'], 'parameter' => $r['parameter'], 'fehler' => $r['fehler']];
$fix = budget_einfrieren($inhalt, $t['budget']['belege']);
foreach ($fix['parameter'] as &$p) { if ($p['key'] === 'tage') { $p['wert'] = 99; } } // Tage aendern darf eingefrorenes Budget nicht beeinflussen
unset($p);
$r2 = budget_berechnen($fix, $t['budget']['belege']);
$out['eingefroren'] = ['total_budget' => $r2['total']['budget'], 'unveraendert' => $r2['total']['budget'] == $r['total']['budget']];

// Altes Format (ohne Personen-Rollen) umwandeln
$alt = personen_normalisieren($t['alt']);
$ra = budget_berechnen($alt);
$out['alt'] = ['parameter' => $alt['parameter'], 'gruppen' => $alt['gruppen'], 'pruefen' => array_keys(personen_pruefen($alt)),
    'werte' => $ra['parameter'], 'positionen' => $ra['positionen'], 'fehler' => $ra['fehler'],
    'stabil' => personen_normalisieren($alt) == $alt];

echo json_encode($out, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE), "\n";
