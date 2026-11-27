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
 * Base of all plugin exceptions; the error code is a localised, user-safe report_ai_analysis string.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class analysis_exception extends \moodle_exception {
    /**
     * Create an exception with a report_ai_analysis error string.
     *
     * @param string $errorcode Language string identifier in report_ai_analysis
     * @param string|null $debuginfo Technical details, only shown to developers
     */
    public function __construct(string $errorcode, ?string $debuginfo = null) {
        parent::__construct($errorcode, 'report_ai_analysis', '', null, $debuginfo);
    }
}
