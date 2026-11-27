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

namespace report_ai_analysis;

/**
 * Tests for source_registry class.
 *
 * @package    report_ai_analysis
 * @copyright  2026 ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(source_registry::class)]
final class source_registry_test extends \advanced_testcase {
    /**
     * Only the AI chat block and the forum may be analysed; other components fail closed.
     */
    public function test_allowed_sources(): void {
        $this->assertTrue(source_registry::is_allowed('block_ai_chat'));
        $this->assertTrue(source_registry::is_allowed('mod_forum'));
        $this->assertFalse(source_registry::is_allowed('block_html'));
        $this->assertFalse(source_registry::is_allowed('aiplacement_courseassist'));
        $this->assertFalse(source_registry::is_allowed('block'));
    }
}
