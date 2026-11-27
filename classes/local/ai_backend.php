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

use core\context;

/**
 * AI service used by the analysis worker.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface ai_backend {
    /**
     * Check that the acting user may currently send a request.
     *
     * @param int $contextid Report course context
     * @throws \moodle_exception If the backend is not available
     */
    public function require_available(int $contextid): void;

    /**
     * Check that the remaining quota covers all requests of a run.
     *
     * @param int $contextid Report course context
     * @param int $requests Number of requests still to send
     * @throws \moodle_exception If the quota does not suffice
     */
    public function require_quota(int $contextid, int $requests): void;

    /**
     * Send one analysis request.
     *
     * @param string $prompt Complete, bounded prompt
     * @param context $context Report course context
     * @param int $reportid Report the request belongs to
     * @return ai_result Outcome, including typed failures of the service
     */
    public function request(string $prompt, context $context, int $reportid): ai_result;
}
