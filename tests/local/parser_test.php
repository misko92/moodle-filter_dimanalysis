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
 * Unit tests for the dimensional-analysis shorthand parser.
 *
 * @package    filter_dimanalysis
 * @category   test
 * @copyright  2026 Moodle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \filter_dimanalysis\local\parser
 */
final class parser_test extends \advanced_testcase {
    public function test_parses_a_three_factor_chain(): void {
        $tree = parser::parse('5 L x (1 mol / 22.4 L) x (46 g / 1 mol)');

        $this->assertNotNull($tree);
        $this->assertSame(
            ['value' => '5', 'unit' => 'L', 'label' => '', 'cancel' => true],
            $tree['given']
        );
        $this->assertCount(2, $tree['factors']);
        $this->assertSame(
            ['value' => '1', 'unit' => 'mol', 'label' => '', 'cancel' => true],
            $tree['factors'][0]['num']
        );
        $this->assertSame(
            ['value' => '22.4', 'unit' => 'L', 'label' => '', 'cancel' => true],
            $tree['factors'][0]['den']
        );
        $this->assertSame(
            ['value' => '46', 'unit' => 'g', 'label' => '', 'cancel' => false],
            $tree['factors'][1]['num']
        );
        $this->assertSame(
            ['value' => '1', 'unit' => 'mol', 'label' => '', 'cancel' => true],
            $tree['factors'][1]['den']
        );
        $this->assertNull($tree['result']);
    }

    public function test_flattens_grouping_parentheses_and_reads_labels(): void {
        $tree = parser::parse('(2.4 g H2 x (1 mol / 1.008 g)) x (6.02E23 molecules / 1 mol)');

        $this->assertNotNull($tree);
        $this->assertSame(
            ['value' => '2.4', 'unit' => 'g', 'label' => 'H2', 'cancel' => true],
            $tree['given']
        );
        $this->assertSame(
            ['value' => '6.02E23', 'unit' => 'molecules', 'label' => '', 'cancel' => false],
            $tree['factors'][1]['num']
        );
        $this->assertTrue($tree['factors'][0]['num']['cancel']);
        $this->assertTrue($tree['factors'][0]['den']['cancel']);
        $this->assertTrue($tree['factors'][1]['den']['cancel']);
    }

    public function test_x_separator_without_surrounding_spaces_against_parens(): void {
        // A ")x(" run is unambiguous, so it separates just like " x ".
        $tree = parser::parse('1200 s x (1 min / 60 s) x (1 hr / 60 min)x(1 day / 24 hr)');

        $this->assertNotNull($tree);
        $this->assertSame('1200', $tree['given']['value']);
        $this->assertCount(3, $tree['factors']);
        $this->assertSame('1', $tree['factors'][2]['num']['value']);
        $this->assertSame('day', $tree['factors'][2]['num']['unit']);
    }

    public function test_find_all_spans_a_glued_x_between_factors(): void {
        $text = 'time: 1200 s x (1 min / 60 s)x(1 hr / 60 min) elapsed';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame(
            '1200 s x (1 min / 60 s)x(1 hr / 60 min)',
            substr($text, $matches[0]['offset'], $matches[0]['length'])
        );
    }

    public function test_optional_result_after_equals(): void {
        $tree = parser::parse('2 mol x (58.44 g / 1 mol) = 116.9 g');

        $this->assertNotNull($tree);
        $this->assertSame(
            ['value' => '116.9', 'unit' => 'g', 'label' => '', 'cancel' => false],
            $tree['result']
        );
    }

    public function test_labelled_units_do_not_cross_cancel(): void {
        $tree = parser::parse('3 mol Na x (1 mol Cl / 1 mol Na)');

        // Units "mol Na" cancel "mol Na"; the "mol Cl" is left standing.
        $this->assertTrue($tree['given']['cancel']);
        $this->assertTrue($tree['factors'][0]['den']['cancel']);
        $this->assertFalse($tree['factors'][0]['num']['cancel']);
    }

    public function test_nocancel_suppresses_all_strike_marks(): void {
        $tree = parser::parse('5 L x (1 mol / 22.4 L)', true);

        $this->assertFalse($tree['given']['cancel']);
        $this->assertFalse($tree['factors'][0]['den']['cancel']);
    }

    public function test_rejects_non_expressions(): void {
        $this->assertNull(parser::parse(''));
        $this->assertNull(parser::parse('just some words'));
        $this->assertNull(parser::parse('(1 mol / 22.4 L)'));           // No given quantity.
        $this->assertNull(parser::parse('5 L x 3 mol'));                // No factor.
        $this->assertNull(parser::parse('5 L x 6 g x (1 mol / 22.4 L)')); // Two givens.
    }

    public function test_find_all_detects_expression_inside_prose(): void {
        $text = 'At STP: 5 L x (1 mol / 22.4 L) x (46 g / 1 mol) of ethanol.';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame(
            '5 L x (1 mol / 22.4 L) x (46 g / 1 mol)',
            substr($text, $matches[0]['offset'], $matches[0]['length'])
        );
    }

    public function test_find_all_reads_explicit_block_with_nocancel(): void {
        $matches = parser::find_all('Result: [da nocancel] 5 L x (1 mol / 22.4 L) [/da] done');

        $this->assertCount(1, $matches);
        $this->assertFalse($matches[0]['tree']['factors'][0]['den']['cancel']);
    }

    public function test_find_all_respects_autodetect_off(): void {
        $text = 'Bare: 5 L x (1 mol / 22.4 L) and block: [da] 2 mol x (18 g / 1 mol) [/da]';
        $matches = parser::find_all($text, false);

        // Only the [da] block is picked up; the bare expression is ignored.
        $this->assertCount(1, $matches);
        $this->assertSame('2', $matches[0]['tree']['given']['value']);
    }

    public function test_find_all_ignores_plain_fractions(): void {
        $this->assertSame([], parser::find_all('Mix in a 3/4 to 1/2 ratio, see note (p. 3).'));
    }

    public function test_find_all_given_label_may_start_with_x(): void {
        // A label of Xe used to stop detection because X doubles as a separator.
        $text = 'So 14.1 mol Xe × (6.022E23 atoms / 1 mol) = 8.49E24 atoms';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame(
            '14.1 mol Xe × (6.022E23 atoms / 1 mol) = 8.49E24 atoms',
            substr($text, $matches[0]['offset'], $matches[0]['length'])
        );
        $this->assertSame('Xe', $matches[0]['tree']['given']['label']);
    }

    public function test_find_all_given_label_may_contain_a_formula_group(): void {
        // A given of Ba(OH)2 used to be cut at the bracket, leaving 2 as the given.
        $text = 'Ratio: 0.931 mol Ba(OH)2 × (2 mol H2O / 1 mol Ba(OH)2) = 1.86 mol H2O';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame(
            ['value' => '0.931', 'unit' => 'mol', 'label' => 'Ba(OH)2', 'cancel' => true],
            $matches[0]['tree']['given']
        );
        $text2 = 'Use 2.50 g Al2(SO4)3 x (1 mol / 342.17 g) here.';
        $m2 = parser::find_all($text2);
        $this->assertCount(1, $m2);
        $this->assertSame('Al2(SO4)3', $m2[0]['tree']['given']['label']);
    }

    public function test_find_all_lone_x_is_still_a_separator(): void {
        $text = 'Then 5 L X (1 mol / 22.4 L) x (46 g / 1 mol).';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame('5', $matches[0]['tree']['given']['value']);
        $this->assertCount(2, $matches[0]['tree']['factors']);
    }

    /**
     * The literal source text of each expression find_all() picks out.
     *
     * @param string $text
     * @return string[]
     */
    private function hits(string $text): array {
        return array_map(
            static fn($m) => substr($text, $m['offset'], $m['length']),
            parser::find_all($text)
        );
    }

    public function test_compound_unit_given_is_a_fraction_over_one(): void {
        $text = 'The whole chain: 65 mi/h × (1.609 km / 1 mi) × (1000 m / 1 km) × (1 h / 3600 s) = 29.05 m/s';
        $matches = parser::find_all($text);

        $this->assertCount(1, $matches);
        $this->assertSame(substr($text, strlen('The whole chain: ')), $this->hits($text)[0]);
        $tree = $matches[0]['tree'];
        $this->assertSame(['value' => '65', 'unit' => 'mi', 'label' => '', 'cancel' => true], $tree['given']);
        $this->assertSame(['value' => '1', 'unit' => 'h', 'label' => '', 'cancel' => true], $tree['givenden']);
        $this->assertCount(3, $tree['factors']);
        // The h on top of the last factor cancels the given's denominator.
        $this->assertTrue($tree['factors'][2]['num']['cancel']);
        $this->assertFalse($tree['factors'][2]['den']['cancel']);
        $this->assertSame('m/s', $tree['result']['unit']);
        // The tree keeps the literal source for the aria-label.
        $this->assertSame(substr($text, strlen('The whole chain: ')), $tree['source']);
    }

    public function test_compound_unit_given_per_mole(): void {
        $text = '196.97 g/mol × (1 mol / 6.022E23 atoms) = 3.271E-22 g per atom';
        $matches = parser::find_all($text);

        $this->assertSame([$text], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertSame('g', $tree['given']['unit']);
        $this->assertTrue($tree['givenden']['cancel']);
        $this->assertTrue($tree['factors'][0]['num']['cancel']);
        $this->assertSame(
            ['value' => '3.271E-22', 'unit' => 'g', 'label' => 'per atom', 'cancel' => false],
            $tree['result']
        );
    }

    public function test_given_written_as_a_leading_fraction(): void {
        $text = '(65 mi / 1 h) × (1.609 km / 1 mi) × (1000 m / 1 km) × (1 h / 3600 s) = 29.05 m/s';
        $matches = parser::find_all($text);

        $this->assertSame([$text], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertSame('65', $tree['given']['value']);
        $this->assertSame(['value' => '1', 'unit' => 'h', 'label' => '', 'cancel' => true], $tree['givenden']);
        $this->assertCount(3, $tree['factors']);
    }

    public function test_prose_ratios_are_not_chains(): void {
        // Formula prose: no number leads the first ratio, and the "1" of
        // "V1" is not a given quantity.
        $this->assertSame([], parser::find_all('V2 = V1 × (P1 / P2) × (T2 / T1)'));
        $this->assertSame([], parser::find_all('(P1 / P2) × (T2 / T1)'));
        $this->assertNull(parser::parse('(P1 / P2) × (T2 / T1)'));
    }

    public function test_slash_word_in_running_prose_is_not_swallowed(): void {
        $text = 'The density is 0.788 g/mL. A common slip is 5 L × (1 mol / 22.4 L) here.';
        $this->assertSame(['5 L × (1 mol / 22.4 L)'], $this->hits($text));

        $text = 'So 2.00 mol × (46.07 g / 1 mol) = 92.1 g/mol. A common slip is to stop.';
        $this->assertSame(['2.00 mol × (46.07 g / 1 mol) = 92.1 g/mol'], $this->hits($text));

        $this->assertSame([], parser::find_all('The density is 0.788 g/mL. A common slip × (1 mol / 2 g)'));
    }

    public function test_times_ten_to_the_n_is_one_number(): void {
        $text = '1.20 × 10^24 atoms × (1 mol / 6.022 × 10^23 atoms) = 1.99 mol He';
        $matches = parser::find_all($text);

        $this->assertSame([$text], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertSame(
            ['value' => '1.20 × 10^24', 'unit' => 'atoms', 'label' => '', 'cancel' => true],
            $tree['given']
        );
        $this->assertSame(
            ['value' => '6.022 × 10^23', 'unit' => 'atoms', 'label' => '', 'cancel' => true],
            $tree['factors'][0]['den']
        );
        $this->assertSame('He', $tree['result']['label']);

        $text = 'Moles to molecules: 0.313 mol H2O × (6.022 × 10^23 molecules / 1 mol) = 1.88 × 10^23 molecules H2O';
        $this->assertSame([substr($text, strlen('Moles to molecules: '))], $this->hits($text));
        $tree = parser::find_all($text)[0]['tree'];
        $this->assertSame('1.88 × 10^23', $tree['result']['value']);
    }

    public function test_unicode_minus_and_bare_power_of_ten(): void {
        $text = 'The question asks for nanometers, so convert: 5.00 × 10^−7 m × (10^9 nm / 1 m) = 500. nm.';
        $matches = parser::find_all($text);

        // The full stop after "nm" ends the sentence and stays outside.
        $this->assertSame(['5.00 × 10^−7 m × (10^9 nm / 1 m) = 500. nm'], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertSame('5.00 × 10^−7', $tree['given']['value']);
        $this->assertTrue($tree['given']['cancel']);
        $this->assertSame(['value' => '10^9', 'unit' => 'nm', 'label' => '', 'cancel' => false], $tree['factors'][0]['num']);
        $this->assertSame(['value' => '500.', 'unit' => 'nm', 'label' => '', 'cancel' => false], $tree['result']);

        // An ASCII hyphen works the same way, and so does an "x" joiner.
        $tree = parser::parse('5.00 x 10^-7 m x (10^9 nm / 1 m)');
        $this->assertSame('5.00 x 10^-7', $tree['given']['value']);
        $this->assertCount(1, $tree['factors']);
    }

    public function test_power_on_a_factor_cancels_powered_units(): void {
        $text = 'The whole chain: 2.5 m^3 × (100 cm / 1 m)^3 × (1 mL / 1 cm^3) × (1 L / 1000 mL) = 2.5E3 L';
        $matches = parser::find_all($text);

        $this->assertSame([substr($text, strlen('The whole chain: '))], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertSame('m^3', $tree['given']['unit']);
        $this->assertSame('3', $tree['factors'][0]['power']);
        $this->assertSame('', $tree['factors'][1]['power']);
        // Given m^3 against (1 m)^3, (100 cm)^3 against cm^3, mL against mL.
        $this->assertTrue($tree['given']['cancel']);
        $this->assertTrue($tree['factors'][0]['den']['cancel']);
        $this->assertTrue($tree['factors'][0]['num']['cancel']);
        $this->assertTrue($tree['factors'][1]['den']['cancel']);
        $this->assertTrue($tree['factors'][1]['num']['cancel']);
        $this->assertTrue($tree['factors'][2]['den']['cancel']);
        $this->assertFalse($tree['factors'][2]['num']['cancel']);

        // A power written without a caret, "m3", is the same unit.
        $tree = parser::parse('2.5 m3 × (100 cm / 1 m)^3 × (1 mL / 1 cm3)');
        $this->assertSame('m3', $tree['given']['unit']);
        $this->assertTrue($tree['given']['cancel']);
        $this->assertTrue($tree['factors'][1]['den']['cancel']);

        // Without the power, m^3 does not cancel a plain m.
        $tree = parser::parse('2.5 m^3 × (100 cm / 1 m)');
        $this->assertFalse($tree['given']['cancel']);
        $this->assertFalse($tree['factors'][0]['den']['cancel']);
    }

    public function test_arithmetic_and_formulas_are_not_chains(): void {
        $this->assertSame([], parser::find_all('(a) The equation is doubled: 2 × (−890 kJ) = −1780 kJ.'));
        $this->assertSame([], parser::find_all('PV = (m / M) × RT'));
        $this->assertSame([], parser::find_all('E = (6.626 × 10^−34 J·s) × (3.00 × 108 m/s) / (5.00 × 10^−7 m)'));
        $this->assertSame([], parser::find_all('Percent ionization = 100% × (1.3 × 10^−3 / 0.100) = 1.3%.'));
        $this->assertSame([], parser::find_all('Check: (6.3 × 10^−4 / 0.20) × 100% = 0.32%'));
    }

    public function test_bracketed_compound_unit_stays_a_factor(): void {
        $text = 'q = 0.500 mol × (−6.01 kJ/mol) = −3.01 kJ';
        $matches = parser::find_all($text);

        $this->assertSame(['0.500 mol × (−6.01 kJ/mol) = −3.01 kJ'], $this->hits($text));
        $tree = $matches[0]['tree'];
        $this->assertNull($tree['givenden']);
        $this->assertSame(['value' => '−6.01', 'unit' => 'kJ', 'label' => '', 'cancel' => false], $tree['factors'][0]['num']);
        $this->assertTrue($tree['factors'][0]['den']['cancel']);
        $this->assertTrue($tree['given']['cancel']);
    }

    public function test_unitless_ratios_are_not_factors(): void {
        $this->assertSame([], parser::find_all('Check: (0.014 / 0.50) × 100% = 2.8%, which is less than 5%'));
        $this->assertSame([], parser::find_all('0.080 M/s × (2/4) = 0.040 M/s consumed.'));
    }

    public function test_middle_dot_inside_a_unit_is_not_a_separator(): void {
        // Constants given in brackets are not a chain.
        $this->assertSame([], parser::find_all(
            'What is the energy of one photon of 500. nm light? (h = 6.626 × 10^−34 J·s, c = 3.00 × 10^8 m/s)'
        ));
        $this->assertSame([], parser::find_all(
            'Find it. (h = 6.626 × 10^−34 J·s, c = 3.00 × 10^8 m/s, NA = 6.022 × 10^23 mol^−1)'
        ));
        $this->assertSame([], parser::find_all(
            "Here h is Planck's constant, h = 6.626 × 10^−34 J·s. A packet of light (a photon) has energy."
        ));

        // A dotted unit stays one unit, and still cancels.
        $tree = parser::parse('2.0 L·atm × (101.3 J / 1 L·atm) = 203 J');
        $this->assertSame(['value' => '2.0', 'unit' => 'L·atm', 'label' => '', 'cancel' => true], $tree['given']);
        $this->assertTrue($tree['factors'][0]['den']['cancel']);
        $this->assertCount(1, $tree['factors']);
        // A spaced dot is still a separator.
        $this->assertCount(2, parser::parse('5 L · (1 mol / 22.4 L) · (46 g / 1 mol)')['factors']);
    }

    public function test_formula_with_subscripted_symbols_is_not_a_chain(): void {
        $this->assertSame([], parser::find_all('Boyle: (P1V1 = P2V2, so P2 = P1 × V1 / V2)'));
        $this->assertNull(parser::parse('P1 × V1 / V2'));
    }

    public function test_result_stops_at_a_sentence_break(): void {
        $text = 'q = 0.277 mol × (−40.7 kJ/mol) = −11.3 kJ. A common slip here is to use +40.7 kJ/mol and call it heat absorbed.';
        $matches = parser::find_all($text);

        $this->assertSame(['0.277 mol × (−40.7 kJ/mol) = −11.3 kJ'], $this->hits($text));
        $this->assertSame(['value' => '−11.3', 'unit' => 'kJ', 'label' => '', 'cancel' => false], $matches[0]['tree']['result']);
        // A point before a lower-case word, "500. nm", is not a sentence break.
        $nm = '5.00 × 10^−7 m × (10^9 nm / 1 m) = 500. nm';
        $this->assertSame([$nm], $this->hits($nm));
        $this->assertSame(['2 mol × (18 g / 1 mol) = 36 g'], $this->hits('So 2 mol × (18 g / 1 mol) = 36 g, which is right.'));
    }

    public function test_word_factors_after_a_percentage_still_render(): void {
        // Rendered since v1.0; kept on purpose.
        $this->assertSame(
            ['100% × (actual yield / theoretical yield)'],
            $this->hits('% = 100% × (actual yield / theoretical yield)')
        );
    }

    public function test_gas_law_substitution_is_not_a_chain(): void {
        $this->assertSame([], parser::find_all(
            'Substitute: n = (2.00 atm × 5.00 L) / (0.08206 L·atm/(mol·K) × 300. K) = 10.0 / 24.6 = 0.406 mol.'
        ));
        $this->assertSame([], parser::find_all(
            'n = PV / RT = (1.00 atm × 11.2 L) / (0.08206 L·atm/(mol·K) × 273 K) = 0.500 mol.'
        ));
    }
}
