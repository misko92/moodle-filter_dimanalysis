# filter_dimanalysis

Renders dimensional-analysis (factor-label) working the way it is taught:
a given quantity, a horizontal train of fractions joined by "×" signs,
and a diagonal strike through any unit that cancels.

Self-contained HTML + CSS (`styles.css`), no JavaScript, no MathJax
dependency. If `filter_chemformula` is installed, substance labels
(`H2O`, `NaCl`, …) are passed through its formatter for subscripts.

## Syntax

```
GIVEN  x  ( NUM / DEN )  x  ( NUM / DEN )  …  [ = RESULT ]
```

- **Separator** between terms: `x` (space on both sides), or `×`, `*`,
  `·`, `⋅`, `∙` (no spaces needed).
- **Fraction bar**: `/` inside parentheses.
- **Grouping parentheses** are flattened: `(a x (b/c)) x (d/e)` ==
  `a x (b/c) x (d/e)`.
- **Each slot** is `value? unit? label?`, e.g. `2.4 g H2`, `6.02E23 molecules`,
  `1 mol`, `1.008 g`. `6.02E23`, `6.02x10^23` and `6.02 × 10^23` render as
  `6.02 × 10²³`; the `×` inside such a number is never a separator. A bare
  `10^9` is a number too, and exponents take `-` or `−` (U+2212). Unit
  powers (`cm^3`, `cm3`, `mol^-1`) render as superscripts.
- **Compound-unit given**: `65 mi/h x (…)` is laid out as the fraction
  65 mi over 1 h, so a later `(1 h / 3600 s)` cancels the h. A given may
  also be written as a first fraction, `(65 mi / 1 h) x (…)`, when its
  numerator starts with a number (`(P1 / P2) x (T2 / T1)` is left alone).
- **Power on a factor**: `(100 cm / 1 m)^3` renders in brackets with the
  exponent outside; it cancels `m^3` / `m3` and its cm³ cancels `cm^3`.
- **Unit dots**: a `·` / `⋅` / `∙` with a unit letter on both sides and no
  spaces (`J·s`, `L·atm`, `g·°C`) is part of the unit, never a separator.
- **The given starts with a number**, and no term may contain `=` or open a
  slot with a bracket, so constants lists `(h = 6.626 × 10^-34 J·s, c = …)`,
  formulas `P2 = P1 × V1 / V2` and gas-law substitutions
  `(0.08206 L·atm/(mol·K) × 300. K)` stay text. A `= result` also ends at
  a sentence or clause break (`= −11.3 kJ. A common slip…` stops at `kJ`).
- **Every factor needs a unit** on at least one side, so plain arithmetic
  such as `100% x (1.3 × 10^-3 / 0.100)` or `0.80 M x (1/2)^3` stays text.
- **Result** after `=` is optional and never participates in cancellation.

Examples that render:

```
5 L x (1 mol / 22.4 L) x (46 g / 1 mol)
(2.4 g H2 x (1 mol / 1.008 g)) x (6.02E23 molecules / 1 mol)
2 mol x (58.44 g / 1 mol) = 116.9 g
65 mi/h × (1.609 km / 1 mi) × (1000 m / 1 km) × (1 h / 3600 s) = 29.05 m/s
1.20 × 10^24 atoms × (1 mol / 6.022 × 10^23 atoms) = 1.99 mol He
2.5 m^3 × (100 cm / 1 m)^3 × (1 mL / 1 cm^3) × (1 L / 1000 mL) = 2.5E3 L
```

### Explicit block

Wrap anything the auto-detector would miss (a single factor, unusual
units) in `[da] … [/da]`. Add `nocancel` to suppress the strike-through
for that one expression:

```
[da] 8.0 g NaOH x (1 mol / 40.00 g) [/da]
[da nocancel] 5 L x (1 mol / 22.4 L) [/da]
```

## Cancellation

A numerator quantity (the given, or any factor numerator) cancels a
denominator quantity when the **units match exactly** (case sensitive:
`mg` ≠ `Mg`) and their **substance labels either match or at least one is
absent** — so `mol Na` cancels `mol Na` and `mol` cancels `mol Cu`, but
`mol Na` does **not** cancel `mol Cl`. Pairing is greedy, left to right,
one denominator per numerator.

## Settings

| Setting | Default | Effect |
|---|---|---|
| `autodetect` | on | Format undelimited expressions anywhere. Off ⇒ only `[da] … [/da]` blocks. |
| `defaultcancel` | on | Strike cancelled units unless a block says `nocancel`. |

## Known limitations (deliberate, v1)

- Parentheses nest **one level** deep.
- A bare (unparenthesised) quantity may not contain the ASCII letter `x`.
- The whole expression must sit in a **single text node** — do not split
  factors across editor line breaks; keep it on one line/paragraph. This
  includes HTML superscripts: write `10^23`, `m^3` and `(…)^3`, not
  `10<sup>23</sup>` — a `<sup>` tag splits the chain and it stays text.
- A **compound-unit given** (`65 mi/h`) is recognised only as the first
  term before the factors, written with no spaces round the `/`, and with
  one unit word on each side (`J/(g·°C)` is not one). Inside brackets,
  `(−6.01 kJ/mol)` is an ordinary conversion factor. A compound unit is
  not drawn in from the right of a chain (it could run into prose).
- A `= result` with a compound unit (`= 29.05 m/s`) ends at that unit, and
  sentence punctuation after a word (`= 0.500 mol.`) stays outside.
- A power may follow a bracketed **conversion factor** only (`(a / b)^n`),
  written with a caret; `(2 g)^2`, `(a / b)²` and `<sup>` powers are not
  read. A caret-less power (`m3`) is read only on length units (m, cm, mm,
  dm, km, nm, pm, µm), so a unit like `O2` is never taken as a power.
- A single-factor expression written fully wrapped, `(a x (b/c))`, needs
  `[da]` or no outer parentheses. Multi-factor chains auto-detect fine.
- The aria-label is a **literal reading** of the source
  (`"5 L times 1 mol over 22.4 L …"`), not expanded to words like "litres".

## Tests

```
php public/admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --filter filter_dimanalysis
vendor/bin/behat --tags @filter_dimanalysis
```
