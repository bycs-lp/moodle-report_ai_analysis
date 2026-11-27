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

namespace report_ai_analysis\exception;

/**
 * A transient AI service failure which may be retried with backoff.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retryable_exception extends analysis_exception {
    /** @var string[] Error strings of transient failures. */
    public const ERROR_CODES = ['error_api_connection_error', 'error_api_timeout', 'error_rate_limit'];

    /**
     * Create the exception.
     *
     * @param string $errorcode One of {@see self::ERROR_CODES}
     * @param string|null $debuginfo Technical details
     */
    public function __construct(string $errorcode, ?string $debuginfo = null) {
        if (!in_array($errorcode, self::ERROR_CODES, true)) {
            throw new \coding_exception('Not a transient error code: ' . $errorcode);
        }
        parent::__construct($errorcode, $debuginfo);
    }
}
