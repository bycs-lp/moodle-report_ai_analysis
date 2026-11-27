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

use report_ai_analysis\exception\analysis_exception;

/**
 * Outcome of one analysis request, independent of the AI manager's response class.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ai_result {
    /**
     * Create a result.
     *
     * @param int $logid AI manager log entry of the request, zero when none was written
     * @param string|null $html Cleaned, nonempty result HTML, null on failure
     * @param string $model Model which answered, at most 100 characters
     * @param int $tokens Tokens used
     * @param analysis_exception|null $error Typed failure, null on success
     */
    public function __construct(
        /** @var int AI manager log entry of the request, zero when none was written. */
        public readonly int $logid,
        /** @var string|null Cleaned, nonempty result HTML, null on failure. */
        public readonly ?string $html,
        /** @var string Model which answered. */
        public readonly string $model = '',
        /** @var int Tokens used. */
        public readonly int $tokens = 0,
        /** @var analysis_exception|null Typed failure, null on success. */
        public readonly ?analysis_exception $error = null
    ) {
    }

    /**
     * Get the result HTML of a successful request.
     *
     * @return string Cleaned result HTML
     * @throws analysis_exception The typed failure of an unsuccessful request
     */
    public function require_success(): string {
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->html;
    }
}
