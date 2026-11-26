<?php
/**
 * MiData-Weiterleitung fuer Riko Budget
 *
 * Wofuer: Die MiData-OAuth-App kennt nur eine Redirect-URI auf der Hauptdomain
 * (z.B. https://pfadiriko.ch/oauth/midata.php) und kann gerade nicht angepasst werden.
 * Diese Datei wird GENAU an diesem Pfad auf der Hauptdomain abgelegt und reicht die
 * MiData-Antwort (code/state bzw. error) unveraendert an das Budget-Tool weiter.
 *
 * Einrichtung:
 *  1. Diese Datei auf der Hauptdomain unter dem in MiData hinterlegten Pfad ablegen
 *     (Dateiname/Ordner so anpassen, dass die URL exakt der Redirect-URI entspricht).
 *  2. In der .env des Budget-Tools: MIDATA_REDIRECT_URI=<exakt die Redirect-URI aus MiData>
 *  3. ZIEL unten pruefen.
 *
 * Sicherheit: Das Ziel ist fest eingetragen (keine offene Weiterleitung). Der Code allein
 * nuetzt niemandem etwas: Das Budget-Tool prueft den state gegen die eigene Session und
 * tauscht den Code nur mit dem geheimen Client-Secret ein.
 */

const ZIEL = 'https://budget.pfadiriko.ch/oauth/midata.php';

$erlaubt = array_intersect_key($_GET, array_flip(['code', 'state', 'error', 'error_description']));
if (!$erlaubt) {
    http_response_code(400);
    exit('Ungültiger Aufruf');
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ' . ZIEL . '?' . http_build_query($erlaubt), true, 302);
exit;
