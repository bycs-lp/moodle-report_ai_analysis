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
 * A data source could not be collected or validated completely.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class source_exception extends analysis_exception {
    /**
     * Create the exception.
     *
     * @param string|null $debuginfo Technical details
     * @param string $errorcode Error string, set by more specific subclasses
     */
    public function __construct(?string $debuginfo = null, string $errorcode = 'error_source_failed') {
        parent::__construct($errorcode, $debuginfo);
    }

    /**
     * Wrap an unexpected failure of a source, keeping its message only as technical details.
     *
     * @param string $source Name of the failing source or step
     * @param \Throwable $previous Original failure
     * @return self Source failure
     */
    public static function wrap(string $source, \Throwable $previous): self {
        $debuginfo = $previous instanceof \moodle_exception ? (string) $previous->debuginfo : '';
        return new self($source . ': ' . $previous->getMessage() . "\n" . $debuginfo);
    }
}
