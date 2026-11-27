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
use report_ai_analysis\local\provider\base_provider;

/**
 * Typed and validated access to the plugin settings.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config {
    /** @var int Default maximum number of participants analysed individually in one report. */
    public const DEFAULT_MAX_INDIVIDUAL_SUBJECTS = 50;

    /** @var int Hard maximum number of explicitly scheduled retries. */
    public const MAX_RETRIES = 3;

    /** @var int Shared Unicode character budget for the parent and all participant source copies. */
    public const MAX_RAW_DATA_LENGTH = 500000;

    /**
     * Get the global post and request budget of one analysis; it is never multiplied by participants or providers.
     *
     * @return int Positive record limit, bounded by the hard limit
     * @throws source_exception If the setting is not a positive integer
     */
    public function get_record_limit(): int {
        $configured = get_config('report_ai_analysis', 'max_records_per_analysis');
        $limit = filter_var($configured === false ? 1000 : $configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            throw new source_exception('Invalid max_records_per_analysis: a positive integer is required');
        }
        return min($limit, base_provider::HARD_RECORD_LIMIT);
    }

    /**
     * Get the maximum number of participants analysed individually in one report.
     *
     * @return int Positive participant limit
     */
    public function get_max_individual_subjects(): int {
        $limit = (int) get_config('report_ai_analysis', 'max_individual_subjects');
        return $limit > 0 ? $limit : self::DEFAULT_MAX_INDIVIDUAL_SUBJECTS;
    }

    /**
     * Get the number of retries after transient AI service failures.
     *
     * @return int Retries from 0 to the hard maximum
     */
    public function get_retry_limit(): int {
        return min(self::MAX_RETRIES, max(0, (int) get_config('report_ai_analysis', 'retry_on_failure')));
    }

    /**
     * Whether copies of the analysed source data are stored with the report.
     *
     * @return bool True if raw data is stored
     */
    public function stores_raw_data(): bool {
        return (bool) get_config('report_ai_analysis', 'store_raw_data');
    }

    /**
     * Get the character budget shared by all stored source copies of one report.
     *
     * @return int Positive budget, bounded by the hard limit
     */
    public function get_raw_data_limit(): int {
        $limit = (int) get_config('report_ai_analysis', 'truncate_raw_data_length');
        return $limit > 0 ? min($limit, self::MAX_RAW_DATA_LENGTH) : self::MAX_RAW_DATA_LENGTH;
    }

    /**
     * Get the system prompt placed before the user's instructions.
     *
     * @return string Configured prompt, or the default when none is configured
     */
    public function get_system_prompt(): string {
        $system = get_config('report_ai_analysis', 'system_prompt');
        return $system !== false && trim($system) !== '' ? $system : get_string('system_prompt_default', 'report_ai_analysis');
    }

    /**
     * Whether users with the view capability may read other users' reports in the same course.
     *
     * @return bool True if reports are shared in the course
     */
    public function shares_reports_in_course(): bool {
        return (bool) get_config('report_ai_analysis', 'share_reports_in_course');
    }

    /**
     * Whether prompts and results are rendered as Markdown instead of plain text.
     *
     * @return bool True if Markdown is rendered
     */
    public function renders_markdown(): bool {
        return (bool) get_config('report_ai_analysis', 'enable_markdown_conversion');
    }
}
