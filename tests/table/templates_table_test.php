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

namespace report_ai_analysis\table;

/**
 * Tests for the prompt template table.
 *
 * @package    report_ai_analysis
 * @category   test
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(templates_table::class)]
final class templates_table_test extends \advanced_testcase {
    /**
     * The prompt preview is shortened by characters, never inside a multibyte character, and escaped.
     */
    public function test_prompt_preview_is_unicode_safe(): void {
        $table = new templates_table('report_ai_analysis_templates_test');

        $long = (object) ['prompt' => str_repeat('ä', 79) . '😀 & more'];
        $this->assertSame(str_repeat('ä', 79) . '😀...', $table->col_prompt_preview($long));

        $short = (object) ['prompt' => 'Compare <A> & B'];
        $this->assertSame('Compare &lt;A&gt; &amp; B', $table->col_prompt_preview($short));
    }
}
