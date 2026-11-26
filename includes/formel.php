<?php
/**
 * Kleine, sichere Formelsprache fuer Budgetpositionen (kein eval()).
 * Identisch implementiert in js/formel.js - Aenderungen IMMER in beiden Dateien
 * nachziehen (tests/formel_test.php + tests/formel_test.mjs vergleichen beide).
 *
 * Grammatik:
 *   ausdruck = term (('+'|'-') term)*
 *   term     = faktor (('*'|'/') faktor)*
 *   faktor   = ('+'|'-') faktor | zahl | name | name '(' [ausdruck (',' ausdruck)*] ')' | '(' ausdruck ')'
 * Funktionen: mround(x, schritt), round(x[, stellen]), min(...), max(...), sum(...), abs(x), ceil(x), floor(x)
 */

declare(strict_types=1);

final class FormelFehler extends RuntimeException {}

const FORMEL_FUNKTIONEN = ['mround', 'round', 'min', 'max', 'sum', 'abs', 'ceil', 'floor'];

function formel_tokens(string $quelle): array
{
    $tokens = [];
    $i = 0;
    $n = strlen($quelle);
    while ($i < $n) {
        $c = $quelle[$i];
        if (ctype_space($c)) { $i++; continue; }
        if (ctype_digit($c) || ($c === '.' && $i + 1 < $n && ctype_digit($quelle[$i + 1]))) {
            $j = $i;
            while ($j < $n && (ctype_digit($quelle[$j]) || $quelle[$j] === '.')) { $j++; }
            $tokens[] = ['zahl', (float) substr($quelle, $i, $j - $i)];
            $i = $j;
            continue;
        }
        if (ctype_alpha($c) || $c === '_') {
            $j = $i;
            while ($j < $n && (ctype_alnum($quelle[$j]) || $quelle[$j] === '_')) { $j++; }
            $tokens[] = ['name', strtolower(substr($quelle, $i, $j - $i))];
            $i = $j;
            continue;
        }
        if (strpos('+-*/(),', $c) !== false) {
            $tokens[] = ['op', $c];
            $i++;
            continue;
        }
        throw new FormelFehler("Unerwartetes Zeichen '$c'");
    }
    return $tokens;
}

function formel_parsen(string $quelle): array
{
    static $cache = [];
    if (isset($cache[$quelle])) { return $cache[$quelle]; }
    $tokens = formel_tokens($quelle);
    $pos = 0;
    $ast = formel__ausdruck($tokens, $pos);
    if ($pos < count($tokens)) {
        throw new FormelFehler('Unerwartetes Ende der Formel');
    }
    return $cache[$quelle] = $ast;
}

function formel__ist_op(array $tokens, int $pos, string $op): bool
{
    return isset($tokens[$pos]) && $tokens[$pos][0] === 'op' && $tokens[$pos][1] === $op;
}

function formel__ausdruck(array $tokens, int &$pos): array
{
    $links = formel__term($tokens, $pos);
    while (formel__ist_op($tokens, $pos, '+') || formel__ist_op($tokens, $pos, '-')) {
        $op = $tokens[$pos++][1];
        $links = ['bin', $op, $links, formel__term($tokens, $pos)];
    }
    return $links;
}

function formel__term(array $tokens, int &$pos): array
{
    $links = formel__faktor($tokens, $pos);
    while (formel__ist_op($tokens, $pos, '*') || formel__ist_op($tokens, $pos, '/')) {
        $op = $tokens[$pos++][1];
        $links = ['bin', $op, $links, formel__faktor($tokens, $pos)];
    }
    return $links;
}

function formel__faktor(array $tokens, int &$pos): array
{
    $t = $tokens[$pos] ?? null;
    if ($t === null) { throw new FormelFehler('Formel unvollständig'); }
    if ($t[0] === 'op' && ($t[1] === '-' || $t[1] === '+')) {
        $pos++;
        $inner = formel__faktor($tokens, $pos);
        return $t[1] === '-' ? ['neg', $inner] : $inner;
    }
    if ($t[0] === 'zahl') { $pos++; return ['zahl', $t[1]]; }
    if ($t[0] === 'op' && $t[1] === '(') {
        $pos++;
        $inner = formel__ausdruck($tokens, $pos);
        if (!formel__ist_op($tokens, $pos, ')')) { throw new FormelFehler("')' fehlt"); }
        $pos++;
        return $inner;
    }
    if ($t[0] === 'name') {
        $pos++;
        if (formel__ist_op($tokens, $pos, '(')) {
            $pos++;
            $args = [];
            if (!formel__ist_op($tokens, $pos, ')')) {
                $args[] = formel__ausdruck($tokens, $pos);
                while (formel__ist_op($tokens, $pos, ',')) { $pos++; $args[] = formel__ausdruck($tokens, $pos); }
            }
            if (!formel__ist_op($tokens, $pos, ')')) { throw new FormelFehler("')' fehlt nach Funktionsargumenten"); }
            $pos++;
            if (!in_array($t[1], FORMEL_FUNKTIONEN, true)) { throw new FormelFehler("Unbekannte Funktion '{$t[1]}'"); }
            return ['fn', $t[1], $args];
        }
        return ['var', $t[1]];
    }
    throw new FormelFehler("Unerwartetes Zeichen '" . $t[1] . "'");
}

/** Kaufmaennisches Runden (symmetrisch, identisch zu JS rund()). */
function formel_rund(float $x, int $stellen = 2): float
{
    $f = 10 ** $stellen;
    $s = $x < 0 ? -1 : 1;
    return $s * floor(abs($x) * $f + 0.5 + 1e-9) / $f;
}

function formel_mround(float $x, float $schritt): float
{
    if ($schritt == 0.0) { return 0.0; }
    $s = $x < 0 ? -1 : 1;
    return formel_rund($s * floor(abs($x) / abs($schritt) + 0.5 + 1e-9) * abs($schritt), 6);
}

/** @param callable(string):float $aufloesen */
function formel_auswerten(array $ast, callable $aufloesen): float
{
    switch ($ast[0]) {
        case 'zahl': return (float) $ast[1];
        case 'var': return (float) $aufloesen($ast[1]);
        case 'neg': return -formel_auswerten($ast[1], $aufloesen);
        case 'bin':
            $a = formel_auswerten($ast[2], $aufloesen);
            $b = formel_auswerten($ast[3], $aufloesen);
            switch ($ast[1]) {
                case '+': return $a + $b;
                case '-': return $a - $b;
                case '*': return $a * $b;
                case '/': return $b == 0.0 ? 0.0 : $a / $b;
            }
            break;
        case 'fn':
            $args = array_map(static fn ($x) => formel_auswerten($x, $aufloesen), $ast[2]);
            switch ($ast[1]) {
                case 'mround': return formel_mround($args[0] ?? 0.0, $args[1] ?? 0.05);
                case 'round': return formel_rund($args[0] ?? 0.0, (int) ($args[1] ?? 0));
                case 'min': return $args ? min($args) : 0.0;
                case 'max': return $args ? max($args) : 0.0;
                case 'sum': return array_sum($args);
                case 'abs': return abs($args[0] ?? 0.0);
                case 'ceil': return ceil($args[0] ?? 0.0);
                case 'floor': return floor($args[0] ?? 0.0);
            }
            throw new FormelFehler("Unbekannte Funktion '{$ast[1]}'");
    }
    throw new FormelFehler('Ungültige Formel');
}

/** Alle in einer Formel verwendeten Variablennamen. */
function formel_variablen(array $ast, array &$liste = []): array
{
    if ($ast[0] === 'var') { $liste[$ast[1]] = true; }
    elseif ($ast[0] === 'neg') { formel_variablen($ast[1], $liste); }
    elseif ($ast[0] === 'bin') { formel_variablen($ast[2], $liste); formel_variablen($ast[3], $liste); }
    elseif ($ast[0] === 'fn') { foreach ($ast[2] as $a) { formel_variablen($a, $liste); } }
    return $liste;
}
