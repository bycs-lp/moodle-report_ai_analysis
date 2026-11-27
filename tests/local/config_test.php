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

namespace report_ai_analysis\local;

use report_ai_analysis\exception\source_exception;

/**
 * Tests for the typed plugin settings.
 *
 * @package    report_ai_analysis
 * @category   test
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(config::class)]
final class config_test extends \advanced_testcase {
    /**
     * Limits are bounded by their hard maximum and fall back to safe defaults.
     */
    public function test_limits_are_bounded(): void {
        $this->resetAfterTest();
        $config = new config();

        set_config('max_records_per_analysis', 50000, 'report_ai_analysis');
        set_config('truncate_raw_data_length', 0, 'report_ai_analysis');
        set_config('retry_on_failure', 9, 'report_ai_analysis');
        set_config('max_individual_subjects', 0, 'report_ai_analysis');
        set_config('system_prompt', ' ', 'report_ai_analysis');
        $this->assertSame(\report_ai_analysis\local\provider\base_provider::HARD_RECORD_LIMIT, $config->get_record_limit());
        $this->assertSame(config::MAX_RAW_DATA_LENGTH, $config->get_raw_data_limit());
        $this->assertSame(config::MAX_RETRIES, $config->get_retry_limit());
        $this->assertSame(config::DEFAULT_MAX_INDIVIDUAL_SUBJECTS, $config->get_max_individual_subjects());
        $this->assertSame(get_string('system_prompt_default', 'report_ai_analysis'), $config->get_system_prompt());
    }

    /**
     * An invalid record limit is never treated as unlimited.
     */
    public function test_invalid_record_limit_fails(): void {
        $this->resetAfterTest();
        set_config('max_records_per_analysis', 'unlimited', 'report_ai_analysis');

        $this->expectException(source_exception::class);
        (new config())->get_record_limit();
    }
}
