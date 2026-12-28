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
 * Unit tests for the dimensional-analysis renderer.
 *
 * @package    filter_dimanalysis
 * @category   test
 * @copyright  2026 Moodle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \filter_dimanalysis\local\renderer
 */
final class renderer_test extends \advanced_testcase {
    public function test_renders_track_with_role_and_aria_label(): void {
        $html = renderer::render(parser::parse('5 L x (1 mol / 22.4 L) x (46 g / 1 mol)'));

        $this->assertStringContainsString('class="filter-dimanalysis" role="img"', $html);
        $this->assertStringContainsString(
            'aria-label="5 L times 1 mol over 22.4 L times 46 g over 1 mol"',
            $html
        );
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString(
            '<span class="filter-dimanalysis-num">46 g</span>',
            $html
        );
        // A "×" between the given and each factor: given + 2 factors = 2.
        $this->assertSame(
            2,
            substr_count($html, '<span class="filter-dimanalysis-op">&#215;</span>')
        );
    }

    public function test_cancelled_units_are_wrapped_for_strike_through(): void {
        $html = renderer::render(parser::parse('5 L x (1 mol / 22.4 L) x (46 g / 1 mol)'));

        // Given L, factor-0 mol and L, factor-1 mol all cancel = 4 marks.
        $this->assertSame(4, substr_count($html, 'class="filter-dimanalysis-cancel"'));
    }

    public function test_nocancel_tree_has_no_strike_marks(): void {
        $html = renderer::render(parser::parse('5 L x (1 mol / 22.4 L)', true));

        $this->assertStringNotContainsString('filter-dimanalysis-cancel', $html);
    }

    public function test_scientific_notation_value_gets_a_superscript(): void {
        $html = renderer::render(parser::parse('2 mol x (6.02E23 molecules / 1 mol)'));

        $this->assertStringContainsString('10<sup>23</sup>', $html);
    }

    public function test_result_is_rendered_after_an_equals(): void {
        $html = renderer::render(parser::parse('2 mol x (58.44 g / 1 mol) = 116.9 g'));

        $this->assertStringContainsString(
            '<span class="filter-dimanalysis-op">=</span><span class="filter-dimanalysis-result">',
            $html
        );
        $this->assertStringContainsString('116.9 g', $html);
    }

    public function test_substance_label_uses_chemformula_when_available(): void {
        if (!class_exists('\\filter_chemformula\\local\\formatter')) {
            $this->markTestSkipped('filter_chemformula is not installed.');
        }
        $html = renderer::render(parser::parse('2.4 g H2 x (1 mol / 1.008 g)'));

        $this->assertStringContainsString('H<sub>2</sub>', $html);
    }

    public function test_compound_unit_given_renders_as_a_fraction(): void {
        $source = '65 mi/h × (1.609 km / 1 mi) × (1 h / 3600 s) = 0.447 km/s';
        $html = renderer::render(parser::parse($source));

        $this->assertStringContainsString(
            '<span class="filter-dimanalysis-factor filter-dimanalysis-given">'
                . '<span class="filter-dimanalysis-num">65 <span class="filter-dimanalysis-cancel">mi</span></span>'
                . '<span class="filter-dimanalysis-den">1 <span class="filter-dimanalysis-cancel">h</span></span></span>',
            $html
        );
        // The aria-label stays a literal reading of the source.
        $this->assertStringContainsString(
            'aria-label="65 mi over h times 1.609 km over 1 mi times 1 h over 3600 s equals 0.447 km over s"',
            $html
        );
        $this->assertStringContainsString('<span class="filter-dimanalysis-result">0.447 km/s</span>', $html);
    }

    public function test_times_ten_to_the_n_renders_like_e_notation(): void {
        $sci = renderer::render(parser::parse('1.20 × 10^24 atoms × (1 mol / 6.022 × 10^23 atoms)'));
        $enote = renderer::render(parser::parse('1.20E24 atoms × (1 mol / 6.022E23 atoms)'));

        $this->assertStringContainsString('1.20 &#215; 10<sup>24</sup>', $sci);
        $this->assertStringContainsString('6.022 &#215; 10<sup>23</sup>', $sci);
        // Same track markup as the E-notation form; only the aria-label differs.
        $strip = static fn($h) => preg_replace('/aria-label="[^"]*"/', '', $h);
        $this->assertSame($strip($enote), $strip($sci));
    }

    public function test_bare_power_of_ten_and_unicode_minus(): void {
        $html = renderer::render(parser::parse('5.00 × 10^−7 m × (10^9 nm / 1 m) = 500. nm'));

        $this->assertStringContainsString('5.00 &#215; 10<sup>−7</sup>', $html);
        $this->assertStringContainsString('<span class="filter-dimanalysis-num">10<sup>9</sup> nm</span>', $html);
        $this->assertStringContainsString('<span class="filter-dimanalysis-result">500. nm</span>', $html);
    }

    public function test_power_sits_outside_the_fraction(): void {
        $html = renderer::render(parser::parse('2.5 m^3 × (100 cm / 1 m)^3 × (1 mL / 1 cm^3)'));

        $this->assertStringContainsString(
            '<span class="filter-dimanalysis-powered"><span class="filter-dimanalysis-paren">(</span>'
                . '<span class="filter-dimanalysis-factor">',
            $html
        );
        $this->assertStringContainsString(
            '<span class="filter-dimanalysis-paren">)</span><sup class="filter-dimanalysis-power">3</sup></span>',
            $html
        );
        // Unit powers are real superscripts, struck through when they cancel.
        $this->assertStringContainsString('2.5 <span class="filter-dimanalysis-cancel">m<sup>3</sup></span>', $html);
        $this->assertStringContainsString('1 <span class="filter-dimanalysis-cancel">cm<sup>3</sup></span>', $html);
        // The literal reading keeps the brackets the power applies to.
        $this->assertStringContainsString('times (100 cm over 1 m)^3 times', $html);
    }
}
