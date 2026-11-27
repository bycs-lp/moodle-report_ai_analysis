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

namespace report_ai_analysis\local\run;

use core\di;
use core_text;
use report_ai_analysis\data_collector;
use report_ai_analysis\exception\analysis_exception;
use report_ai_analysis\exception\no_data_exception;
use report_ai_analysis\local\config;
use stdClass;

/**
 * Builds the instructions of a request and fits the source data into the prompt budget.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class prompt_builder {
    /** @var int Maximum Unicode characters in a complete request, including both instruction blocks. */
    public const MAX_PROMPT_LENGTH = 1000000;

    /**
     * Build the instructions without shortening them, reserving space for source text and a truncation marker.
     *
     * Participant contributions are data, never instructions; a fixed boundary marks where they start.
     *
     * @param stdClass $report Report containing the user's instructions
     * @return string Complete instruction prefix
     * @throws analysis_exception If the instructions leave no room for source data
     */
    public function get_prefix(stdClass $report): string {
        $prefix = di::get(config::class)->get_system_prompt() . "\n\n" . $report->prompt . "\n\n" .
            get_string('source_data_notice', 'report_ai_analysis') . "\n\n";
        if (core_text::strlen($prefix) + core_text::strlen($this->get_marker()) >= self::MAX_PROMPT_LENGTH) {
            throw new analysis_exception('error_prompt_too_long');
        }
        return $prefix;
    }

    /**
     * Get the characters left for source data after the instructions.
     *
     * @param string $prefix Instruction prefix
     * @return int Remaining characters
     */
    public function get_budget(string $prefix): int {
        return self::MAX_PROMPT_LENGTH - core_text::strlen($prefix);
    }

    /**
     * Bound each author's formatted text at Unicode character boundaries, including the visible marker.
     *
     * Each author has their own request budget. This is a text boundary, not a promise to retain complete
     * posts or conversation pairs. Subject copies are prefixes of what was actually sent.
     *
     * @param array $userdata Actual authors' isolated source strings
     * @param int $budget Characters left for source data
     * @param bool $truncated Updated truncation flag
     * @return array Source strings included in requests, keyed by author
     * @throws no_data_exception If no author has any text
     */
    public function fit_individual(array $userdata, int $budget, bool &$truncated): array {
        $userdata = array_filter($userdata, static fn(string $text): bool => trim($text) !== '');
        if (!$userdata) {
            throw new no_data_exception();
        }
        $marker = $this->get_marker();
        foreach ($userdata as &$text) {
            if (core_text::strlen($text) > $budget) {
                $text = core_text::substr($text, 0, $budget - core_text::strlen($marker)) . $marker;
                $truncated = true;
            }
        }
        unset($text);
        return $userdata;
    }

    /**
     * Format the aggregated request thread by thread and omit whole trailing threads beyond the budget.
     *
     * Only a single remaining thread that alone exceeds the budget is cut, with a visible marker.
     *
     * @param data_collector $collector Collector holding the provider mapping
     * @param array $collected Authorised payload keyed by source type
     * @param int $budget Characters left for source data
     * @param bool $truncated Updated truncation flag
     * @return array Request text and the payload it actually contains
     * @throws no_data_exception If the formatted text is empty
     */
    public function fit_aggregated(data_collector $collector, array $collected, int $budget, bool &$truncated): array {
        $rows = [];
        foreach ($collected as $type => $items) {
            foreach (array_keys($items) as $index) {
                $rows[] = [$type, $index];
            }
        }
        $select = static function (int $count) use ($rows, $collected): array {
            $selected = [];
            foreach (array_slice($rows, 0, $count) as [$type, $index]) {
                $selected[$type][] = $collected[$type][$index];
            }
            return $selected;
        };
        $included = $collected;
        $text = $collector->format_for_ai($included);
        if (core_text::strlen($text) > $budget) {
            $truncated = true;
            // Binary search for the most leading threads that fit, so the text is formatted only log(n) times.
            [$low, $high] = [0, count($rows) - 1];
            while ($low < $high) {
                $middle = intdiv($low + $high + 1, 2);
                if (core_text::strlen($collector->format_for_ai($select($middle))) <= $budget) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }
            $included = $select(max(1, $low));
            $text = $collector->format_for_ai($included);
            if (core_text::strlen($text) > $budget) {
                $text = core_text::substr($text, 0, $budget - core_text::strlen($this->get_marker())) . $this->get_marker();
            }
        }
        if (trim($text) === '') {
            throw new no_data_exception();
        }
        return [$text, $included];
    }

    /**
     * Get the visible marker appended to shortened text.
     *
     * @return string Marker including its leading line break
     */
    private function get_marker(): string {
        return "\n" . get_string('export_truncated', 'report_ai_analysis');
    }
}
