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

namespace report_ai_analysis\event;

/**
 * An AI analysis report was edited and queued again.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_updated extends report_base {
    /** @var string Create, read, update or delete. */
    protected const CRUD = 'u';

    #[\Override]
    public static function get_name() {
        return get_string('eventreportupdated', 'report_ai_analysis');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '{$this->userid}' edited and re-queued the AI analysis report with id '{$this->objectid}'.";
    }
}
