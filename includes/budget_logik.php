<?php
/**
 * Budgetberechnung (Server-Seite). Identisch zu js/budget.js:berechneBudget()
 * - Aenderungen IMMER in beiden Dateien nachziehen.
 *
 * Spalten: 'budget' (verwendet provisorische Personenzahlen) und 'ist'
 * (Abrechnung, verwendet definitive Personenzahlen).
 *
 * Wert einer Position:
 *   budget: formel && !budget_manuell -> Formel, sonst budget
 *   ist:    formel && formel_ist && !ist_manuell -> Formel
 *           sonst ist (manuell erfasst), falls gesetzt
 *           sonst Summe der zugeordneten Belege
 */

declare(strict_types=1);

require_once __DIR__ . '/formel.php';

function budget_zahl($v): float
{
    if ($v === null || $v === '') { return 0.0; }
    return is_numeric($v) ? (float) $v : 0.0;
}

function budget_berechnen(array $inhalt, array $belegSummen = []): array
{
    $params = [];
    foreach ($inhalt['parameter'] ?? [] as $p) { $params[$p['key']] = $p; }
    $positionen = [];
    $posGruppe = [];
    $gruppen = [];
    foreach ($inhalt['gruppen'] ?? [] as $g) {
        $gruppen[$g['key']] = $g;
        foreach ($g['positionen'] ?? [] as $pos) {
            $positionen[$pos['key']] = $pos;
            $posGruppe[$pos['key']] = $g['key'];
        }
    }

    $memo = ['budget' => [], 'ist' => []];
    $laufend = ['budget' => [], 'ist' => []];
    $quellen = ['budget' => [], 'ist' => []];
    $fehler = [];
    // Ab Start der Abrechnung ist die Budgetspalte als feste Werte (budget_fix) eingefroren
    $eingefroren = !empty($inhalt['eingefroren']);

    $wert = null; // rekursive Closure
    $wert = function (string $name, string $spalte) use (&$wert, &$memo, &$laufend, &$quellen, &$fehler, $params, $positionen, $gruppen, $belegSummen, $eingefroren): float {
        if (array_key_exists($name, $memo[$spalte])) { return $memo[$spalte][$name]; }
        if (isset($laufend[$spalte][$name])) {
            throw new FormelFehler("Zirkelbezug bei '$name'");
        }
        $laufend[$spalte][$name] = true;
        try {
            $formelAuswerten = function (string $formel) use (&$wert, $spalte): float {
                return formel_auswerten(formel_parsen($formel), static fn (string $n) => $wert($n, $spalte));
            };

            if (isset($params[$name])) {
                $p = $params[$name];
                if (!empty($p['formel'])) {
                    $r = $formelAuswerten($p['formel']);
                } elseif (!empty($p['paar'])) {
                    $r = budget_zahl($spalte === 'budget' ? ($p['prov'] ?? null) : ($p['def'] ?? null));
                } else {
                    $r = budget_zahl($p['wert'] ?? null);
                }
            } elseif (isset($positionen[$name])) {
                $pos = $positionen[$name];
                $formel = trim((string) ($pos['formel'] ?? ''));
                $r = 0.0;
                if ($spalte === 'budget') {
                    if ($eingefroren) {
                        $quellen['budget'][$name] = 'eingefroren';
                        $r = budget_zahl($pos['budget_fix'] ?? null);
                    } elseif ($formel !== '' && empty($pos['budget_manuell'])) {
                        $quellen['budget'][$name] = 'formel';
                        try { $r = $formelAuswerten($formel); }
                        catch (FormelFehler $e) { $fehler[$name] = $e->getMessage(); $r = 0.0; }
                    } else {
                        $quellen['budget'][$name] = 'manuell';
                        $r = budget_zahl($pos['budget'] ?? null);
                    }
                } else {
                    if ($formel !== '' && !empty($pos['formel_ist']) && empty($pos['ist_manuell'])) {
                        $quellen['ist'][$name] = 'formel';
                        try { $r = $formelAuswerten($formel); }
                        catch (FormelFehler $e) { $fehler[$name] = $e->getMessage(); $r = 0.0; }
                    } elseif (isset($pos['ist']) && $pos['ist'] !== null && $pos['ist'] !== '') {
                        $quellen['ist'][$name] = 'manuell';
                        $r = budget_zahl($pos['ist']);
                    } else {
                        $quellen['ist'][$name] = 'belege';
                        $r = (float) ($belegSummen[$name] ?? 0.0);
                    }
                }
                $r = formel_rund($r, 2);
            } elseif (str_starts_with($name, 'gruppe_') && isset($gruppen[substr($name, 7)])) {
                $r = 0.0;
                foreach ($gruppen[substr($name, 7)]['positionen'] ?? [] as $pos) { $r += $wert($pos['key'], $spalte); }
            } elseif ($name === 'lagerausgaben' || $name === 'ausgaben' || $name === 'einnahmen') {
                $r = 0.0;
                foreach ($gruppen as $g) {
                    $typ = $g['typ'] ?? 'ausgaben';
                    if ($name === 'einnahmen' && $typ !== 'einnahmen') { continue; }
                    if ($name !== 'einnahmen' && $typ !== 'ausgaben') { continue; }
                    if ($name === 'lagerausgaben' && !empty($g['zuschlag'])) { continue; }
                    $r += $wert('gruppe_' . $g['key'], $spalte);
                }
            } else {
                throw new FormelFehler("Unbekannter Name '$name'");
            }
        } finally {
            unset($laufend[$spalte][$name]);
        }
        return $memo[$spalte][$name] = formel_rund($r, 2);
    };

    $sicher = function (string $name, string $spalte) use ($wert, &$fehler): float {
        try { return $wert($name, $spalte); }
        catch (FormelFehler $e) { $fehler[$name] = $e->getMessage(); return 0.0; }
    };

    $ergebnis = ['parameter' => [], 'positionen' => [], 'gruppen' => [], 'total' => [], 'fehler' => []];
    foreach ($params as $k => $p) {
        $ergebnis['parameter'][$k] = ['budget' => $sicher($k, 'budget'), 'ist' => $sicher($k, 'ist')];
    }
    foreach ($positionen as $k => $pos) {
        $b = $sicher($k, 'budget');
        $i = $sicher($k, 'ist');
        $ergebnis['positionen'][$k] = [
            'budget' => $b,
            'ist' => $i,
            'budget_quelle' => $quellen['budget'][$k] ?? 'manuell',
            'ist_quelle' => $quellen['ist'][$k] ?? 'manuell',
            'belege' => (float) ($belegSummen[$k] ?? 0.0),
        ];
    }
    foreach ($gruppen as $k => $g) {
        $ergebnis['gruppen'][$k] = ['budget' => $sicher('gruppe_' . $k, 'budget'), 'ist' => $sicher('gruppe_' . $k, 'ist')];
    }
    foreach (['budget', 'ist'] as $s) {
        $aus = $sicher('ausgaben', $s);
        $ein = $sicher('einnahmen', $s);
        $ergebnis['total'][$s] = [
            'lagerausgaben' => $sicher('lagerausgaben', $s),
            'ausgaben' => $aus,
            'einnahmen' => $ein,
            'saldo' => formel_rund($ein - $aus, 2),
        ];
    }
    $ergebnis['fehler'] = $fehler;
    return $ergebnis;
}

/**
 * Personenkategorien in den Eckdaten (identisch zu js/budget.js:personenNormalisieren).
 *
 * Parameter mit `rolle`:
 *   person    Kategorie (paar), beliebig viele, `tn` immer vorhanden. `kein_beitrag` = zahlt keinen Lagerbeitrag.
 *   js        J+S-angemeldete Personen (paar), immer vorhanden, zaehlt nicht zum Total.
 *   total     Total Personen = Summe der Kategorien (Formel wird hier erzeugt).
 *   beitrag   Lagerbeitrag pro Person einer Kategorie (`fuer` = Kategorie), nur ohne `kein_beitrag`.
 *   beitraege Total Lagerbeitraege = Summe Beitrag × Anzahl (Formel wird hier erzeugt).
 * Inhalte im alten Format (tn/js/leitung/personen/beitrag_tn ohne `rolle`) werden umgewandelt.
 * Reihenfolge danach: Kategorien, Total, J+S, Beitraege, Total Beitraege, uebrige Eckdaten.
 */
function personen_normalisieren(array $inhalt): array
{
    $params = array_values($inhalt['parameter'] ?? []);
    $gruppen = $inhalt['gruppen'] ?? [];
    $hatRollen = false;
    foreach ($params as $p) { if (!empty($p['rolle'])) { $hatRollen = true; break; } }

    if (!$hatRollen) {
        $altKeys = [];
        foreach ($params as $p) { $altKeys[$p['key'] ?? ''] = true; }
        foreach ($params as &$p) {
            $k = $p['key'] ?? '';
            if ($k === 'tn' || $k === 'leitung') { $p['rolle'] = 'person'; $p['label'] = preg_replace('/^Anzahl +/', '', (string) ($p['label'] ?? $k)); }
            elseif ($k === 'js') { $p['rolle'] = 'js'; }
            elseif ($k === 'personen') { $p['rolle'] = 'total'; }
            elseif (preg_match('/^beitrag_(tn|leitung)$/', $k, $m)) { $p['rolle'] = 'beitrag'; $p['fuer'] = $m[1]; }
        }
        unset($p);
        foreach ($params as &$p) {
            if (($p['rolle'] ?? '') === 'person' && !isset($altKeys['beitrag_' . $p['key']])) { $p['kein_beitrag'] = true; }
        }
        unset($p);
    }
    // Bisherige Standardformel der Lagerbeitraege spaeter durch das neue Total ersetzen
    $ersetzen = [];
    if (!$hatRollen) {
        $alt = ['beitrag_tn*tn+beitrag_leitung*leitung', 'beitrag_tn*tn'];
        foreach ($gruppen as $gi => $g) {
            foreach ($g['positionen'] ?? [] as $pi => $pos) {
                if (in_array(preg_replace('/\s+/', '', (string) ($pos['formel'] ?? '')), $alt, true)) { $ersetzen[] = [$gi, $pi]; }
            }
        }
    }

    $belegt = [];
    foreach ($params as $p) { $belegt[$p['key'] ?? ''] = true; }
    foreach ($gruppen as $g) { foreach ($g['positionen'] ?? [] as $pos) { $belegt[$pos['key'] ?? ''] = true; } }
    $frei = static function (string $basis) use (&$belegt): string {
        $k = $basis;
        for ($i = 2; isset($belegt[$k]); $i++) { $k = $basis . '_' . $i; }
        $belegt[$k] = true;
        return $k;
    };

    $personen = [];
    $js = null;
    $total = null;
    $beitraegeTotal = null;
    $beitrag = [];
    $uebrige = [];
    foreach ($params as $p) {
        $rolle = ($p['key'] ?? '') === 'tn' ? 'person' : (string) ($p['rolle'] ?? '');
        if ($rolle === 'js' && $js !== null) { $rolle = 'person'; }
        if ($rolle === 'person') { $personen[] = $p; }
        elseif ($rolle === 'js') { $js = $p; }
        elseif ($rolle === 'total' && $total === null) { $total = $p; }
        elseif ($rolle === 'beitraege' && $beitraegeTotal === null) { $beitraegeTotal = $p; }
        elseif ($rolle === 'beitrag') { $beitrag[(string) ($p['fuer'] ?? '')] ??= $p; }
        elseif ($rolle === '') { $uebrige[] = $p; }
    }
    $hatTn = false;
    foreach ($personen as $p) { if ($p['key'] === 'tn') { $hatTn = true; } }
    if (!$hatTn) {
        $belegt['tn'] = true;
        array_unshift($personen, ['key' => 'tn', 'label' => 'Teilnehmende (TN)']);
    }
    $js ??= ['key' => $frei('js'), 'label' => 'J+S-angemeldete Personen'];
    $total ??= ['key' => $frei('personen'), 'label' => 'Total Personen'];
    $beitraegeTotal ??= ['key' => $frei('beitraege'), 'label' => 'Total Lagerbeiträge'];

    $paar = static function (array $p, string $rolle): array {
        $n = ['key' => $p['key'], 'label' => $p['label'] ?? $p['key'], 'paar' => true, 'prov' => $p['prov'] ?? null, 'def' => $p['def'] ?? null, 'rolle' => $rolle];
        if ($rolle === 'person' && !empty($p['kein_beitrag'])) { $n['kein_beitrag'] = true; }
        return $n;
    };
    $outPersonen = [];
    $outBeitrag = [];
    $summe = [];
    $produkte = [];
    foreach ($personen as $p) {
        $n = $paar($p, 'person');
        $outPersonen[] = $n;
        $summe[] = $n['key'];
        if (!empty($n['kein_beitrag'])) { continue; }
        $b = $beitrag[$n['key']] ?? ['key' => $frei('beitrag_' . $n['key']), 'wert' => null];
        $outBeitrag[] = ['key' => $b['key'], 'label' => 'Lagerbeitrag ' . $n['label'], 'einheit' => 'CHF', 'wert' => $b['wert'] ?? null, 'rolle' => 'beitrag', 'fuer' => $n['key']];
        $produkte[] = $b['key'] . ' * ' . $n['key'];
    }
    $outTotal = ['key' => $total['key'], 'label' => $total['label'] ?? 'Total Personen', 'paar' => true, 'formel' => implode(' + ', $summe), 'rolle' => 'total'];
    $outBeitraege = ['key' => $beitraegeTotal['key'], 'label' => $beitraegeTotal['label'] ?? 'Total Lagerbeiträge', 'einheit' => 'CHF', 'paar' => true,
        'formel' => $produkte ? implode(' + ', $produkte) : '0', 'rolle' => 'beitraege'];

    foreach ($ersetzen as [$gi, $pi]) { $gruppen[$gi]['positionen'][$pi]['formel'] = $outBeitraege['key']; }
    $inhalt['parameter'] = array_merge($outPersonen, [$outTotal, $paar($js, 'js')], $outBeitrag, [$outBeitraege], $uebrige);
    $inhalt['gruppen'] = $gruppen;
    return $inhalt;
}

/**
 * J+S-angemeldete Personen duerfen nicht mehr sein als Total Personen.
 * @return array<string,string> Spalte ('prov'|'def') => Fehlermeldung
 */
function personen_pruefen(array $inhalt): array
{
    $summe = ['prov' => 0.0, 'def' => 0.0];
    $js = ['prov' => 0.0, 'def' => 0.0];
    foreach ($inhalt['parameter'] ?? [] as $p) {
        $rolle = $p['rolle'] ?? '';
        if ($rolle !== 'person' && $rolle !== 'js') { continue; }
        foreach (['prov', 'def'] as $s) {
            if ($rolle === 'person') { $summe[$s] += budget_zahl($p[$s] ?? null); } else { $js[$s] += budget_zahl($p[$s] ?? null); }
        }
    }
    $fehler = [];
    foreach (['prov' => 'provisorisch', 'def' => 'definitiv'] as $s => $titel) {
        if ($js[$s] > $summe[$s] + 1e-9) {
            $fehler[$s] = sprintf('J+S-angemeldete Personen (%s: %s) dürfen nicht mehr sein als Total Personen (%s)', $titel, budget__zahltext($js[$s]), budget__zahltext($summe[$s]));
        }
    }
    return $fehler;
}

function budget__zahltext(float $x): string
{
    return rtrim(rtrim(number_format($x, 2, '.', "'"), '0'), '.');
}

/**
 * Prueft und normalisiert einen vom Client gesendeten Budget-Inhalt.
 * Wirft InvalidArgumentException mit verstaendlicher Meldung.
 */
function budget_inhalt_validieren(array $inhalt): array
{
    $keys = [];
    $merke = function (string $key, string $wo) use (&$keys): void {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,60}$/', $key)) {
            throw new InvalidArgumentException("Ungültiger Schlüssel '$key' ($wo) - erlaubt: a-z, 0-9, _");
        }
        if (in_array($key, ['lagerausgaben', 'ausgaben', 'einnahmen'], true) || str_starts_with($key, 'gruppe_')) {
            throw new InvalidArgumentException("Schlüssel '$key' ist reserviert");
        }
        if (isset($keys[$key])) {
            throw new InvalidArgumentException("Schlüssel '$key' ist doppelt vergeben");
        }
        $keys[$key] = true;
    };
    $num = static function ($v): ?float {
        if ($v === null || $v === '') { return null; }
        if (!is_numeric($v)) { throw new InvalidArgumentException('Ungültige Zahl: ' . (string) $v); }
        return round((float) $v, 4);
    };
    $text = static fn ($v, int $max = 300): string => mb_substr(trim((string) ($v ?? '')), 0, $max);

    $out = [
        'vorlage' => $text($inhalt['vorlage'] ?? '', 80),
        'parameter' => [],
        'gruppen' => [],
    ];
    if (!empty($inhalt['eingefroren'])) { $out['eingefroren'] = true; }
    foreach ($inhalt['parameter'] ?? [] as $p) {
        $key = (string) ($p['key'] ?? '');
        if (!preg_match('/^[a-z_][a-z0-9_]{0,60}$/', $key)) {
            throw new InvalidArgumentException("Ungültiger Schlüssel '$key' (Parameter) - erlaubt: a-z, 0-9, _");
        }
        $np = ['key' => $key, 'label' => $text($p['label'] ?? $key)];
        $rolle = (string) ($p['rolle'] ?? '');
        if (in_array($rolle, ['person', 'js', 'total', 'beitrag', 'beitraege'], true)) {
            $np['rolle'] = $rolle;
            if ($rolle === 'person' && !empty($p['kein_beitrag'])) { $np['kein_beitrag'] = true; }
            if ($rolle === 'beitrag') { $np['fuer'] = mb_substr((string) ($p['fuer'] ?? ''), 0, 61); }
        }
        if (!empty($p['einheit'])) { $np['einheit'] = $text($p['einheit'], 20); }
        if (!empty($p['formel'])) { $np['formel'] = $text($p['formel'], 500); }
        if (!empty($p['paar'])) {
            $np['paar'] = true;
            $np['prov'] = $num($p['prov'] ?? null);
            $np['def'] = $num($p['def'] ?? null);
        } else {
            $np['wert'] = $num($p['wert'] ?? null);
        }
        $out['parameter'][] = $np;
    }
    $gruppenKeys = [];
    foreach ($inhalt['gruppen'] ?? [] as $g) {
        $gk = (string) ($g['key'] ?? '');
        if (!preg_match('/^[a-z_][a-z0-9_]{0,60}$/', $gk) || isset($gruppenKeys[$gk])) {
            throw new InvalidArgumentException("Ungültiger oder doppelter Gruppenschlüssel '$gk'");
        }
        $gruppenKeys[$gk] = true;
        $ng = [
            'key' => $gk,
            'label' => $text($g['label'] ?? $gk),
            'typ' => ($g['typ'] ?? '') === 'einnahmen' ? 'einnahmen' : 'ausgaben',
            'positionen' => [],
        ];
        if (!empty($g['zuschlag'])) { $ng['zuschlag'] = true; }
        foreach ($g['positionen'] ?? [] as $pos) {
            $pk = (string) ($pos['key'] ?? '');
            $merke($pk, 'Position');
            $np = ['key' => $pk, 'label' => $text($pos['label'] ?? $pk)];
            if (!empty($pos['formel'])) {
                $np['formel'] = $text($pos['formel'], 500);
                if (!empty($pos['formel_ist'])) { $np['formel_ist'] = true; }
                if (!empty($pos['budget_manuell'])) { $np['budget_manuell'] = true; }
                if (!empty($pos['ist_manuell'])) { $np['ist_manuell'] = true; }
            }
            $np['budget'] = $num($pos['budget'] ?? null);
            $np['ist'] = $num($pos['ist'] ?? null);
            if (array_key_exists('budget_fix', $pos) && $pos['budget_fix'] !== null) { $np['budget_fix'] = $num($pos['budget_fix']); }
            if (!empty($pos['notiz'])) { $np['notiz'] = $text($pos['notiz'], 1000); }
            $ng['positionen'][] = $np;
        }
        $out['gruppen'][] = $ng;
    }
    $out = personen_normalisieren($out);
    foreach ($out['parameter'] as $p) { $merke($p['key'], 'Parameter'); }
    $jsFehler = personen_pruefen($out);
    if ($jsFehler) { throw new InvalidArgumentException(implode('. ', $jsFehler) . '.'); }
    // Syntax aller Formeln pruefen
    foreach ($out['parameter'] as $p) {
        if (!empty($p['formel'])) { budget__formel_syntax($p['formel'], $p['label']); }
    }
    foreach ($out['gruppen'] as $g) {
        foreach ($g['positionen'] as $pos) {
            if (!empty($pos['formel'])) { budget__formel_syntax($pos['formel'], $pos['label']); }
        }
    }
    return $out;
}

/** Budgetspalte als feste Werte einfrieren (beim Start der Abrechnung). */
function budget_einfrieren(array $inhalt, array $belegSummen = []): array
{
    unset($inhalt['eingefroren']);
    $calc = budget_berechnen($inhalt, $belegSummen);
    foreach ($inhalt['gruppen'] as &$g) {
        foreach ($g['positionen'] as &$p) { $p['budget_fix'] = $calc['positionen'][$p['key']]['budget'] ?? 0.0; }
    }
    unset($g, $p);
    $inhalt['eingefroren'] = true;
    return $inhalt;
}

/**
 * Beim Speichern darf niemand das Einfrieren umgehen oder selbst setzen:
 * Flag und budget_fix-Werte aus der gespeicherten Version uebernehmen.
 * Neue Positionen erhalten budget_fix = 0. Oeffnen/Einfrieren nur ueber aktion=budget_sperre bzw. status.
 */
function budget_einfrieren_erzwingen(array $alt, array $neu): array
{
    if (empty($alt['eingefroren'])) { unset($neu['eingefroren']); return $neu; }
    $fix = [];
    foreach ($alt['gruppen'] as $g) { foreach ($g['positionen'] as $p) { $fix[$p['key']] = $p['budget_fix'] ?? 0.0; } }
    foreach ($neu['gruppen'] as &$g) {
        foreach ($g['positionen'] as &$p) { $p['budget_fix'] = $fix[$p['key']] ?? 0.0; }
    }
    unset($g, $p);
    $neu['eingefroren'] = true;
    return $neu;
}

function budget__formel_syntax(string $formel, string $wo): void
{
    try { formel_parsen($formel); }
    catch (FormelFehler $e) { throw new InvalidArgumentException("Formel bei «{$wo}»: " . $e->getMessage()); }
}

/** Liste der verfuegbaren Vorlagen (Dateien + DB). */
function budget_vorlage_laden(string $id): ?array
{
    if (preg_match('/^datei:([a-z0-9_]+)$/', $id, $m)) {
        $pfad = APP_ROOT . '/vorlagen/' . $m[1] . '.json';
        if (!is_file($pfad)) { return null; }
        $json = json_decode((string) file_get_contents($pfad), true);
        return is_array($json) ? $json : null;
    }
    if (preg_match('/^db:(\d+)$/', $id, $m)) {
        $st = db()->prepare('SELECT inhalt FROM vorlagen WHERE id = ?');
        $st->execute([(int) $m[1]]);
        $row = $st->fetchColumn();
        $json = $row ? json_decode((string) $row, true) : null;
        return is_array($json) ? $json : null;
    }
    return null;
}
