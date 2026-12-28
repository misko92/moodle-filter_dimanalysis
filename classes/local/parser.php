<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace filter_dimanalysis\local;

/**
 * Parser for the dimensional-analysis (factor-label) shorthand.
 *
 * Turns a source string such as
 *
 *     5 L x (1 mol / 22.4 L) x (46 g / 1 mol)
 *
 * or an explicitly delimited block
 *
 *     [da] 2.4 g H2 x (1 mol / 1.008 g) x (6.02E23 molecules / 1 mol) = ... [/da]
 *
 * into a structured tree the {@see renderer} lays out as stacked
 * fractions. Grammar (whitespace tolerant, newlines count as spaces):
 *
 *   expression := term ( SEP term )+ ( "=" quantity )?
 *   term       := "(" expression ")"        // pure grouping, flattened
 *               | "(" quantity "/" quantity ")"   // a conversion factor
 *               | quantity                        // the given quantity
 *   quantity   := value? unit? label?
 *   SEP        := " x " | " X " | "×" | "*" | "·" | "⋅" | "∙"
 *
 * Exactly one bare quantity (no "/") is allowed - it is the given
 * amount; every other term must be a "( a / b )" factor; there must be
 * at least one factor. Anything that does not fit returns null and the
 * caller leaves the text untouched.
 *
 * Detection limits (documented, deliberate): parentheses may nest one
 * level deep; a bare quantity may not contain a lone ASCII "x"/"X" (an
 * element symbol such as Xe and formula groups such as Ba(OH)2 are fine); the
 * whole expression must sit within a single text node (do not split
 * factors across editor line breaks).
 *
 * @package    filter_dimanalysis
 * @copyright  2026 Moodle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class parser {
    /** @var string[] Multi-byte multiplicative separator characters. */
    private const SEP_CHARS = ['×', '*', '·', '⋅', '∙'];

    /**
     * @var string Character class (for use inside a /u pattern, negated)
     * of everything a bare quantity run may NOT contain.
     */
    private const NOT_BARE = '[^()=\/xX×*·⋅∙]';

    /**
     * @var string One "unit" of a bare quantity run during auto-detection:
     * any NOT_BARE character, an "X" that starts an element symbol (Xe -
     * a lone X/x is still a separator), or a parenthesised formula group
     * such as "(OH)2" or "(SO4)3" (capital letter first, no spaces, no
     * slash - so a conversion factor can never match it).
     */
    private const BARE = '(?:' . self::SCI_TIMES . '|' . self::UNIT_DOT . '|' . self::NOT_BARE
        . '|X(?=[a-z])|\((?:[A-Z][a-z]?\d*)+\)\d*)';

    /**
     * @var string A middle dot inside a unit, "J·s", "L·atm", "g·°C": a
     * unit letter right before and after it, no spaces. It is part of the
     * unit, never a separator between terms.
     */
    private const UNIT_DOT = '(?<=[A-Za-zµ°])(?:·|⋅|∙)(?=[A-Za-zµ°])';

    /**
     * @var string The "× 10^" joiner of a scientific-notation number such as
     * "6.022 × 10^23": a multiply sign straight after a mantissa digit (or
     * its trailing decimal point) and followed by "10^". It is part of the
     * number, never a separator between terms.
     */
    private const SCI_TIMES = '(?<=[\d.])\s*(?:×|·|[xX*])\s*10\s*\^';

    /**
     * @var string A number: a bare power of ten ("10^9"), or a mantissa
     * with an optional trailing decimal point ("500."), E exponent
     * ("6.022E23") or "× 10^n" part ("6.022 × 10^23"). Exponents accept an
     * ASCII "-" or a U+2212 minus.
     */
    private const NUMBER = '(?:10\s*\^\s*[+\-−]?\d+'
        . '|\d+(?:[.,]\d+|\.(?=\s|$))?(?:[eE][+\-−]?\d+)?(?:\s*(?:×|·|[xX*])\s*10\s*\^\s*[+\-−]?\d+)?)';

    /** @var string A unit word inside a compound unit such as "mi/h" or "g/mol". */
    private const UNIT = '[A-Za-zµ°][A-Za-z0-9µ°^]*';

    /**
     * @var string Lookbehind making a quantity drawn in by expansion start a
     * word, so the "1" of "V1" or the "3" of "m)^3" is never taken as one.
     */
    private const WORD_START = '(?<![A-Za-z0-9_.^])';

    /** @var string[] Length units whose power may be written without a caret ("m3", "cm3"). */
    private const LENGTH_UNITS = ['m', 'cm', 'mm', 'dm', 'km', 'nm', 'pm', 'um', 'µm'];

    /**
     * @var string[] Units recognised when splitting a run with no space
     * after the number, e.g. "2.4gH2". Longest match wins, so order here
     * does not matter - the code sorts by length. Case sensitive.
     */
    private const KNOWN_UNITS = [
        'molecules', 'particles', 'formula', 'atoms', 'ions', 'items',
        'mmol', 'umol', 'µmol', 'mol',
        'kcal', 'cal', 'kJ', 'J',
        'mL', 'dL', 'uL', 'µL', 'L',
        'mg', 'ug', 'µg', 'ng', 'kg', 'g',
        'kPa', 'Pa', 'atm', 'torr', 'bar', 'mmHg',
        'mol/L', 'M', 'km', 'dm', 'cm', 'mm', 'nm', 'pm', 'm',
        'min', 'ms', 'hr', 'h', 's',
        'K', 'eq', 'meq',
    ];

    /**
     * Locate every dimensional-analysis expression in a plain-text
     * string.
     *
     * @param string $text the text-node contents to scan.
     * @param bool $autodetect whether to detect bare (undelimited)
     *        expressions; when false only [da]...[/da] blocks are found.
     * @param bool $cancel whether unit cancellation should be marked by
     *        default (a "[da nocancel]" block always wins over this).
     * @return array<int, array{offset:int, length:int, tree:array}>
     *         byte offsets into $text, ordered and non-overlapping.
     */
    public static function find_all(string $text, bool $autodetect = true, bool $cancel = true): array {
        $results = [];

        // Explicit [da] ... [/da] blocks (optionally "[da nocancel]").
        if (preg_match_all('/\[da(\s+nocancel)?\]\s*(.*?)\s*\[\/da\]/isu', $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($blocks as $block) {
                $nocancel = trim($block[1][0]) !== '' || !$cancel;
                $tree = self::parse($block[2][0], $nocancel);
                if ($tree !== null) {
                    $results[] = ['offset' => $block[0][1], 'length' => strlen($block[0][0]), 'tree' => $tree];
                }
            }
        }

        if ($autodetect) {
            foreach (self::top_level_paren_groups($text) as [$open, $close]) {
                if (self::intersects($open, $close, $results)) {
                    continue;
                }
                $body = substr($text, $open + 1, $close - $open - 1);
                if (self::find_top_level($body, '/') === null) {
                    // Not a fraction - e.g. "(aq)" or "(see 3)".
                    continue;
                }
                [$start, $end] = self::expand_around($text, $open, $close);
                $raw = substr($text, $start, $end - $start);
                $trimmed = ltrim($raw);
                $offset = $start + (strlen($raw) - strlen($trimmed));
                $src = rtrim($trimmed);
                if ($src === '' || self::intersects($offset, $offset + strlen($src) - 1, $results)) {
                    continue;
                }
                $tree = self::parse($src, !$cancel);
                if ($tree === null) {
                    continue;
                }
                $results[] = ['offset' => $offset, 'length' => strlen($src), 'tree' => $tree];
            }
        }

        usort($results, static fn($a, $b) => $a['offset'] <=> $b['offset']);

        $final = [];
        $prevend = -1;
        foreach ($results as $result) {
            if ($result['offset'] <= $prevend) {
                continue;
            }
            $final[] = $result;
            $prevend = $result['offset'] + $result['length'] - 1;
        }
        return $final;
    }

    /**
     * Parse a single expression string into a tree, or null if it is not
     * a well-formed factor-label expression.
     *
     * @param string $expr the expression source (without any [da] wrapper).
     * @param bool $nocancel suppress cancellation marking for this expression.
     * @return array{nocancel:bool, source:string, given:array, givenden:?array, givenpower:string,
     *         factors:array<int, array{num:array, den:array, power:string}>, result:?array}|null
     */
    public static function parse(string $expr, bool $nocancel = false): ?array {
        $expr = trim(preg_replace('/\s+/u', ' ', $expr));
        if ($expr === '') {
            return null;
        }
        $source = $expr;

        // Split off a trailing "= result" at paren depth zero.
        $resultstr = null;
        $eqpos = self::find_top_level($expr, '=');
        if ($eqpos !== null) {
            $resultstr = substr($expr, $eqpos + 1);
            $expr = substr($expr, 0, $eqpos);
        }

        $flat = [];
        foreach (self::split_terms(trim($expr)) as $term) {
            self::flatten_term($term, $flat);
        }
        if (count($flat) < 2) {
            return null;
        }

        $given = null;
        $givenden = null;
        $givenpower = '';
        $factors = [];
        foreach ($flat as $item) {
            if ($item['type'] === 'invalid') {
                return null;
            }
            // An "=" inside a term means a formula or prose, "(h = 6.626 ...)",
            // and a slot opening with a bracket, "L·atm/(mol·K)", is a gas-law
            // formula, not a quantity.
            foreach (['str', 'num', 'den'] as $key) {
                if (isset($item[$key]) && (strpos($item[$key], '=') !== false || str_starts_with($item[$key], '('))) {
                    return null;
                }
            }
            if ($item['type'] === 'bare') {
                if ($given !== null) {
                    return null;
                }
                $given = self::parse_quantity($item['str']);
                if (isset($item['den'])) {
                    $givenden = self::parse_quantity($item['den']);
                }
            } else {
                $num = self::parse_quantity($item['num']);
                $den = self::parse_quantity($item['den']);
                if ($num === null || $den === null) {
                    return null;
                }
                // A conversion factor carries a unit on at least one side;
                // "(1.3 × 10^-3 / 0.100)" is plain arithmetic.
                if (!self::has_unit($num) && !self::has_unit($den)) {
                    return null;
                }
                $factors[] = ['num' => $num, 'den' => $den, 'power' => $item['power']];
            }
        }
        // No bare given: a first factor whose numerator starts with a number,
        // "(65 mi / 1 h) x ...", is the given written as a fraction. Prose
        // ratios such as "(P1 / P2) x (T2 / T1)" have no number and stay out.
        if ($given === null && $factors && $factors[0]['num']['value'] !== '') {
            $first = array_shift($factors);
            $given = $first['num'];
            $givenden = $first['den'];
            $givenpower = $first['power'];
        }
        // The given starts with a number: "P1 × V1 / V2" is a formula, and
        // a symbol with a digit (P1, V2) is not a quantity.
        if ($given === null || $given['value'] === '' || !$factors) {
            return null;
        }

        $result = null;
        if ($resultstr !== null && trim($resultstr) !== '') {
            $result = self::parse_quantity($resultstr);
        }

        $tree = [
            'nocancel' => $nocancel,
            'source'   => $source,
            'given'    => $given,
            'givenden' => $givenden,
            'givenpower' => $givenpower,
            'factors'  => $factors,
            'result'   => $result,
        ];
        if (!$nocancel) {
            self::mark_cancellations($tree);
        }
        return $tree;
    }

    /**
     * Recursively reduce a term to zero or more "bare"/"factor" items,
     * flattening pure grouping parentheses like "(a x (b/c))".
     *
     * @param string $term
     * @param array $out items of type bare (str, den?), factor (num, den, power) or invalid.
     * @return void
     */
    private static function flatten_term(string $term, array &$out): void {
        $s = trim($term);
        $wrapped = false;
        while (self::is_wrapped($s)) {
            $s = trim(substr($s, 1, -1));
            $wrapped = true;
        }
        if ($s === '') {
            return;
        }

        // A factor raised to a power, "(100 cm / 1 m)^3".
        if (preg_match('/^(\(.*\))\s*\^\s*([+\-−]?\d+)$/su', $s, $pm) && self::is_wrapped($pm[1])) {
            $inner = trim(substr($pm[1], 1, -1));
            $slash = self::find_top_level($inner, '/');
            if ($slash === null || count(self::split_terms($inner)) !== 1) {
                $out[] = ['type' => 'invalid'];
                return;
            }
            $out[] = [
                'type'  => 'factor',
                'num'   => trim(substr($inner, 0, $slash)),
                'den'   => trim(substr($inner, $slash + 1)),
                'power' => str_replace('−', '-', ltrim($pm[2], '+')),
            ];
            return;
        }

        $parts = self::split_terms($s);
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                self::flatten_term($part, $out);
            }
            return;
        }

        // A given quantity with a compound unit, "65 mi/h": numerator
        // "65 mi" over an implied "1 h", as in written factor-label work.
        // In brackets, "(-6.01 kJ/mol)", it stays a conversion factor.
        if (!$wrapped && preg_match('/^([+\-−]?' . self::NUMBER . ')\s*(' . self::UNIT . ')\/(' . self::UNIT . ')$/u', $s, $cm)) {
            $out[] = ['type' => 'bare', 'str' => $cm[1] . ' ' . $cm[2], 'den' => '1 ' . $cm[3]];
            return;
        }

        $slash = self::find_top_level($s, '/');
        if ($slash !== null) {
            $out[] = [
                'type'  => 'factor',
                'num'   => trim(substr($s, 0, $slash)),
                'den'   => trim(substr($s, $slash + 1)),
                'power' => '',
            ];
            return;
        }

        $out[] = ['type' => 'bare', 'str' => $s];
    }

    /**
     * Parse a "value? unit? label?" quantity slot.
     *
     * @param string $slot
     * @return array{value:string, unit:string, label:string, cancel:bool}|null
     */
    private static function parse_quantity(string $slot): ?array {
        $slot = trim($slot);
        if ($slot === '') {
            return null;
        }

        $value = '';
        $rest = $slot;
        $numrx = '/^([+\-−]?' . self::NUMBER . ')\s*(.*)$/su';
        if (preg_match($numrx, $slot, $m)) {
            $value = trim($m[1]);
            $rest = trim($m[2]);
        }

        $unit = '';
        $label = '';
        if ($rest !== '') {
            if (preg_match('/^(\S+)\s+(.*)$/su', $rest, $rm)) {
                $unit = $rm[1];
                $label = trim($rm[2]);
            } else if (strpos($rest, '/') !== false || preg_match('/' . self::UNIT_DOT . '/u', $rest)) {
                // A compound unit such as "m/s", "g/mol" or "L·atm" stays whole.
                $unit = $rest;
            } else if (($split = self::split_known_unit($rest)) !== null) {
                [$unit, $label] = $split;
                // A power glued to the unit, "cm^3" or "cm3", belongs to it.
                if (
                    preg_match('/^\^[+\-−]?\d+$/u', $label)
                        || (preg_match('/^\d+$/', $label) && in_array($unit, self::LENGTH_UNITS, true))
                ) {
                    $unit .= $label;
                    $label = '';
                }
            } else {
                $unit = $rest;
            }
        }

        if ($value === '' && $unit === '' && $label === '') {
            return null;
        }
        return ['value' => $value, 'unit' => $unit, 'label' => $label, 'cancel' => false];
    }

    /**
     * Split a spaceless run like "gH2" into [unit, label] using the
     * known-unit list, longest prefix first. Returns null if no known
     * unit is a prefix followed by something other than a lower-case
     * letter.
     *
     * @param string $run
     * @return array{0:string, 1:string}|null
     */
    private static function split_known_unit(string $run): ?array {
        $units = self::KNOWN_UNITS;
        usort($units, static fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($units as $unit) {
            // The rest must look like a label or a power ("gH2", "cm^3",
            // "cm3"), not more of a word: "mi" is miles, not "m" + "i".
            if (str_starts_with($run, $unit) && !preg_match('/^[a-z]/', substr($run, strlen($unit)))) {
                return [$unit, trim(substr($run, strlen($unit)))];
            }
        }
        return null;
    }

    /**
     * Mark, in place, each numerator quantity and denominator quantity
     * that cancel against one another. Numerator side = the given
     * quantity plus every factor numerator; denominator side = the given's
     * own denominator (for "65 mi/h") plus every factor denominator. A
     * "= result" never participates. Pairing is greedy, left to right,
     * one-to-one. A power on a factor raises both of its units, so
     * "(100 cm / 1 m)^3" has cm^3 on top and m^3 below.
     *
     * @param array $tree passed by reference; 'cancel' flags are set.
     * @return void
     */
    private static function mark_cancellations(array &$tree): void {
        $nums = [['given', -1, $tree['givenpower']]];
        $dens = [];
        if ($tree['givenden'] !== null) {
            $dens[] = ['givenden', -1, $tree['givenpower']];
        }
        foreach ($tree['factors'] as $k => $factor) {
            $nums[] = ['num', $k, $factor['power']];
            $dens[] = ['den', $k, $factor['power']];
        }
        $denused = array_fill(0, count($dens), false);

        foreach ($nums as [$nkind, $nk, $npower]) {
            $num = self::slot($tree, $nkind, $nk);
            foreach ($dens as $j => [$dkind, $dk, $dpower]) {
                if ($denused[$j]) {
                    continue;
                }
                if (self::cancels($num, $npower, self::slot($tree, $dkind, $dk), $dpower)) {
                    self::mark_slot($tree, $nkind, $nk);
                    self::mark_slot($tree, $dkind, $dk);
                    $denused[$j] = true;
                    break;
                }
            }
        }
    }

    /**
     * One quantity of the tree: 'given' / 'givenden', or a factor's
     * 'num' / 'den' at index $k.
     *
     * @param array $tree
     * @param string $kind
     * @param int $k
     * @return array
     */
    private static function slot(array $tree, string $kind, int $k): array {
        return $k < 0 ? $tree[$kind] : $tree['factors'][$k][$kind];
    }

    /**
     * Set the cancel flag on one quantity of the tree.
     *
     * @param array $tree passed by reference.
     * @param string $kind
     * @param int $k
     * @return void
     */
    private static function mark_slot(array &$tree, string $kind, int $k): void {
        if ($k < 0) {
            $tree[$kind]['cancel'] = true;
        } else {
            $tree['factors'][$k][$kind]['cancel'] = true;
        }
    }

    /**
     * Whether a numerator quantity and a denominator quantity cancel:
     * the same (case-sensitive) non-empty unit raised to the same power,
     * and labels that either match or where at least one side carries
     * none. "m^3" and "m3" are the same unit; "m" under a factor power
     * of 3 is m^3 too.
     *
     * @param array $a numerator quantity.
     * @param string $apower power on the factor holding $a ('' for none).
     * @param array $b denominator quantity.
     * @param string $bpower power on the factor holding $b.
     * @return bool
     */
    private static function cancels(array $a, string $apower, array $b, string $bpower): bool {
        if ($a['unit'] === '' || $b['unit'] === '') {
            return false;
        }
        [$abase, $aexp] = self::split_unit_power($a['unit']);
        [$bbase, $bexp] = self::split_unit_power($b['unit']);
        $apow = self::power_value($aexp) * self::power_value($apower);
        $bpow = self::power_value($bexp) * self::power_value($bpower);
        if ($abase !== $bbase || $apow !== $bpow) {
            return false;
        }
        $la = strtolower(trim($a['label']));
        $lb = strtolower(trim($b['label']));
        return $la === '' || $lb === '' || $la === $lb;
    }

    /**
     * Split a unit into its base and power: "cm^3" and "cm3" give
     * ["cm", "3"], "mol^−1" gives ["mol", "−1"], "g" gives ["g", ""].
     * A power written without a caret is read only on length units, so a
     * unit like "O2" is never mistaken for one.
     *
     * @param string $unit
     * @return array{0:string, 1:string} [base, power as written or ''].
     */
    public static function split_unit_power(string $unit): array {
        if (preg_match('/^(.*[^\s^])\^([+\-−]?\d+)$/u', $unit, $m)) {
            return [$m[1], $m[2]];
        }
        if (preg_match('/^([A-Za-zµ]+)(\d+)$/u', $unit, $m) && in_array($m[1], self::LENGTH_UNITS, true)) {
            return [$m[1], $m[2]];
        }
        return [$unit, ''];
    }

    /**
     * Integer value of a power string ('' means 1).
     *
     * @param string $power
     * @return int
     */
    private static function power_value(string $power): int {
        return $power === '' ? 1 : (int) str_replace('−', '-', $power);
    }

    /**
     * Whether a quantity carries a unit or a substance label.
     *
     * @param array $q
     * @return bool
     */
    private static function has_unit(array $q): bool {
        return $q['unit'] !== '' || $q['label'] !== '';
    }

    // Low-level string helpers below: byte scans, ASCII delimiters only,
    // so UTF-8 multi-byte sequences are never mis-split.

    /**
     * Offset of the first occurrence of a single ASCII char at paren
     * depth zero, or null.
     *
     * @param string $s
     * @param string $needle single ASCII character.
     * @return int|null
     */
    private static function find_top_level(string $s, string $needle): ?int {
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
            } else if ($c === ')') {
                $depth = max(0, $depth - 1);
            } else if ($depth === 0 && $c === $needle) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Split a string on the multiplicative separator at paren depth
     * zero. Empty pieces are dropped.
     *
     * @param string $s
     * @return string[]
     */
    private static function split_terms(string $s): array {
        $terms = [];
        $depth = 0;
        $start = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
                continue;
            }
            if ($c === ')') {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            $seplen = self::separator_length_at($s, $i);
            if ($seplen > 0) {
                $terms[] = trim(substr($s, $start, $i - $start));
                $i += $seplen - 1;
                $start = $i + 1;
            }
        }
        $terms[] = trim(substr($s, $start));
        return array_values(array_filter($terms, static fn($t) => $t !== ''));
    }

    /**
     * If a multiplicative separator starts at byte offset $i, return its
     * byte length, else 0. ×, *, ·, ⋅, ∙ stand alone; an "x"/"X" counts
     * only when flanked by whitespace or a parenthesis on both sides, so
     * ") x (", ")x(", " x(" and "5 L x (" all separate but the "x" in a
     * word or unit never does.
     *
     * @param string $s
     * @param int $i
     * @return int
     */
    private static function separator_length_at(string $s, int $i): int {
        $len = 0;
        foreach (self::SEP_CHARS as $sep) {
            if (substr($s, $i, strlen($sep)) === $sep) {
                $len = strlen($sep);
                break;
            }
        }
        if (
            $len === 0 && ($s[$i] === 'x' || $s[$i] === 'X')
                && $i > 0 && (ctype_space($s[$i - 1]) || $s[$i - 1] === ')')
                && isset($s[$i + 1]) && (ctype_space($s[$i + 1]) || $s[$i + 1] === '(')
        ) {
            $len = 1;
        }
        if ($len > 0 && (self::is_sci_times($s, $i, $len) || self::is_unit_dot($s, $i, $len))) {
            return 0;
        }
        return $len;
    }

    /**
     * Whether the separator of byte length $len at $i is a middle dot
     * inside a unit, "J·s": a unit letter straight before and after it.
     *
     * @param string $s
     * @param int $i
     * @param int $len
     * @return bool
     */
    private static function is_unit_dot(string $s, int $i, int $len): bool {
        if (!in_array(substr($s, $i, $len), ['·', '⋅', '∙'], true)) {
            return false;
        }
        return preg_match('/[A-Za-zµ°]$/u', substr($s, 0, $i))
            && preg_match('/^[A-Za-zµ°]/u', substr($s, $i + $len));
    }

    /**
     * Whether the multiply sign of byte length $len at $i joins the two
     * halves of a scientific-notation number, "6.022 × 10^23": a digit
     * (or decimal point) before it and "10^" after it.
     *
     * @param string $s
     * @param int $i
     * @param int $len
     * @return bool
     */
    private static function is_sci_times(string $s, int $i, int $len): bool {
        $before = rtrim(substr($s, 0, $i));
        if ($before === '' || !preg_match('/[\d.]$/', $before)) {
            return false;
        }
        return (bool) preg_match('/^\s*10\s*\^/', substr($s, $i + $len));
    }

    /**
     * Whether the whole string is one balanced "( ... )" group.
     *
     * @param string $s
     * @return bool
     */
    private static function is_wrapped(string $s): bool {
        if (strlen($s) < 2 || $s[0] !== '(' || substr($s, -1) !== ')') {
            return false;
        }
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            if ($s[$i] === '(') {
                $depth++;
            } else if ($s[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i === $len - 1;
                }
            }
        }
        return false;
    }

    /**
     * All top-level (non-nested) "( ... )" groups in a string, as
     * [openoffset, closeoffset] byte pairs.
     *
     * @param string $text
     * @return array<int, array{0:int, 1:int}>
     */
    private static function top_level_paren_groups(string $text): array {
        $groups = [];
        $depth = 0;
        $open = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            if ($text[$i] === '(') {
                if ($depth === 0) {
                    $open = $i;
                }
                $depth++;
            } else if ($text[$i] === ')' && $depth > 0) {
                $depth--;
                if ($depth === 0) {
                    $groups[] = [$open, $i];
                }
            }
        }
        return $groups;
    }

    /**
     * Grow a [open, close] paren span outward across " SEP term"
     * sequences on both sides, then an optional trailing "= quantity".
     *
     * @param string $text
     * @param int $open byte offset of the anchor "(".
     * @param int $close byte offset of its matching ")".
     * @return array{0:int, 1:int} [start, endexclusive]
     */
    private static function expand_around(string $text, int $open, int $close): array {
        $start = $open;
        $end = $close + 1;
        if (preg_match('/^\^\s*[+\-−]?\d+/u', substr($text, $end), $pw)) {
            $end += strlen($pw[0]);
        }

        for ($guard = 0; $guard < 50; $guard++) {
            $next = self::match_term_left($text, $start);
            if ($next === null || $next >= $start) {
                break;
            }
            $start = $next;
        }
        for ($guard = 0; $guard < 50; $guard++) {
            $next = self::match_term_right($text, $end);
            if ($next === null || $next <= $end) {
                break;
            }
            $end = $next;
        }
        $tail = substr($text, $end);
        $compound = '/^(\s*=\s*)([+\-−]?' . self::NUMBER . '\s*' . self::UNIT . '\/' . self::UNIT . ')(?![A-Za-z0-9µ°^\/])/u';
        if (preg_match($compound, $tail, $m)) {
            // A result with a compound unit, "= 29.05 m/s", ends at the unit,
            // so prose after it ("g/mL. A common slip") is never taken in.
            $end += strlen($m[1]) + strlen($m[2]);
        } else if (preg_match('/^(\s*=\s*)([+\-−]?\d(?:' . self::SCI_TIMES . '|' . self::NOT_BARE . ')*)/u', $tail, $m)) {
            // The result ends at a sentence or clause break, so
            // "= −11.3 kJ. A common slip ..." stops at "kJ" ("500. nm" is
            // not a break: no capital follows). Sentence punctuation after a
            // word stays outside: "0.500 mol." ends at "mol" (but "= 500."
            // keeps its significant point).
            $run = preg_split('/\.(?=\s+[A-Z])|[;!?]|,(?=\s)/u', $m[2], 2)[0];
            $run = rtrim(preg_replace('/(?<=[^\d\s])[.,;:]+$/u', '', rtrim($run)));
            $end += strlen($m[1]) + strlen($run);
        }
        return [$start, $end];
    }

    /**
     * If the text immediately before $start is " SEP term", return the
     * byte offset where that term begins, else null.
     *
     * @param string $text
     * @param int $start
     * @return int|null
     */
    private static function match_term_left(string $text, int $start): ?int {
        $head = substr($text, 0, $start);
        if (!preg_match('/(?:(?<=[\s)])[xX]\s*|\s*(?:×|\*|·|⋅|∙)\s*)$/u', $head, $m)) {
            return null;
        }
        $before = rtrim(substr($head, 0, strlen($head) - strlen($m[0])));
        if ($before === '') {
            return null;
        }
        // A factor raised to a power, "(100 cm / 1 m)^3".
        if (preg_match('/\)\s*\^\s*[+\-−]?\d+$/u', $before, $pm)) {
            return self::match_open_paren(substr($before, 0, strlen($before) - strlen($pm[0]) + 1));
        }
        if ($before[strlen($before) - 1] === ')' && !preg_match('/\d' . self::BARE . '*\((?:[A-Z][a-z]?\d*)+\)$/u', $before)) {
            return self::match_open_paren($before);
        }
        // A given with a compound unit, "65 mi/h", right before the sign.
        $compound = '/' . self::WORD_START . '([+\-−]?' . self::NUMBER . '\s*' . self::UNIT . '\/' . self::UNIT . ')$/u';
        if (preg_match($compound, $before, $cm)) {
            return strlen($before) - strlen($cm[1]);
        }
        // A bare term drawn in by expansion must be a real quantity: it
        // starts with a (optionally signed) number that starts a word, so
        // sentence text like "At STP: " in front of it, or the "1" of
        // "V1", is left alone.
        if (preg_match('/' . self::WORD_START . '([+\-−]?\d' . self::BARE . '*)$/u', $before, $bm)) {
            if (rtrim($bm[1]) === '') {
                return null;
            }
            return strlen($before) - strlen($bm[1]);
        }
        return null;
    }

    /**
     * If the text starting at $end is " SEP term", return the byte
     * offset just past that term, else null.
     *
     * @param string $text
     * @param int $end
     * @return int|null
     */
    private static function match_term_right(string $text, int $end): ?int {
        $tail = substr($text, $end);
        if (!preg_match('/^(?:\s*[xX](?=[\s(])|\s*(?:×|\*|·|⋅|∙)\s*)/u', $tail, $m)) {
            return null;
        }
        // A bare "x" (no whitespace before it in the match) is only an
        // operator when it butts against the previous factor's ")", not
        // when it is the tail of a bare quantity like "6x".
        if (($m[0][0] === 'x' || $m[0][0] === 'X')) {
            $prev = $end > 0 ? $text[$end - 1] : '';
            if ($prev !== ')' && !ctype_space($prev)) {
                return null;
            }
        }
        $offset = strlen($m[0]);
        $rest = substr($tail, $offset);
        $lead = strlen($rest) - strlen(ltrim($rest));
        $rest = ltrim($rest);
        if ($rest === '') {
            return null;
        }
        if ($rest[0] === '(') {
            $rel = self::match_close_paren($rest);
            if ($rel === null) {
                return null;
            }
            $past = $end + $offset + $lead + $rel + 1;
            if (preg_match('/^\^\s*[+\-−]?\d+/u', substr($text, $past), $pw)) {
                $past += strlen($pw[0]);
            }
            return $past;
        }
        // As on the left: only a number-led bare quantity extends the span.
        if (preg_match('/^([+\-−]?\d' . self::BARE . '*)/u', $rest, $bm)) {
            $run = rtrim($bm[1]);
            if ($run === '') {
                return null;
            }
            return $end + $offset + $lead + strlen($run);
        }
        return null;
    }

    /**
     * Byte offset of the "(" that matches the final ")" of $s.
     *
     * @param string $s a string ending in ")".
     * @return int|null
     */
    private static function match_open_paren(string $s): ?int {
        $depth = 0;
        for ($i = strlen($s) - 1; $i >= 0; $i--) {
            if ($s[$i] === ')') {
                $depth++;
            } else if ($s[$i] === '(') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * Byte offset of the ")" that matches the leading "(" of $s.
     *
     * @param string $s a string starting with "(".
     * @return int|null
     */
    private static function match_close_paren(string $s): ?int {
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            if ($s[$i] === '(') {
                $depth++;
            } else if ($s[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * Whether [s, e] (inclusive byte offsets) intersects any already
     * accepted result range.
     *
     * @param int $s
     * @param int $e
     * @param array $results accepted results, each with offset and length.
     * @return bool
     */
    private static function intersects(int $s, int $e, array $results): bool {
        foreach ($results as $r) {
            $rs = $r['offset'];
            $re = $r['offset'] + $r['length'] - 1;
            if ($s <= $re && $e >= $rs) {
                return true;
            }
        }
        return false;
    }
}
