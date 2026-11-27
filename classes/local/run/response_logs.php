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

use report_ai_analysis\local\log_store;
use stdClass;

/**
 * AI manager log entries of one run which still contain pupil data and must be anonymised.
 *
 * Only exact log IDs are cleaned, even after deletion of the report or new logs of a replacement generation.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class response_logs {
    /** @var int[] Log IDs of this attempt not yet anonymised. */
    private array $logids = [];

    /**
     * Create the log registry of one run.
     *
     * @param int $contextid Original report context
     * @param int $reportid Original report ID
     */
    public function __construct(
        /** @var int Original report context. */
        private readonly int $contextid,
        /** @var int Original report ID. */
        private readonly int $reportid
    ) {
    }

    /**
     * Create the registry and clean responses a crashed or terminal attempt of the same generation left behind.
     *
     * A replacement generation's logs are never swept.
     *
     * @param stdClass $run Expected generation
     * @param stdClass $data Task custom data
     * @return self Registry of the run
     */
    public static function recover(stdClass $run, stdClass $data): self {
        global $DB;

        $existing = $DB->get_record('report_ai_analysis_reports', ['id' => $run->id], 'id,contextid,runversion');
        $logs = new self((int) ($existing->contextid ?? $data->contextid ?? 0), (int) $run->id);
        if ($logs->contextid > 0 && (!$existing || (int) $existing->runversion === (int) $run->runversion)) {
            $logs->logids = $logs->get_current_ids();
            $logs->anonymize();
        }
        return $logs;
    }

    /**
     * Get all log IDs currently linked to the report.
     *
     * @return int[] Log IDs keyed by themselves
     */
    public function get_current_ids(): array {
        return log_store::get_report_log_ids($this->contextid, $this->reportid);
    }

    /**
     * Remember logs written since an earlier snapshot of the linked IDs.
     *
     * The manager logs before events and purpose formatting, both of which can throw.
     *
     * @param int[] $before Log IDs before the request
     */
    public function add_written_since(array $before): void {
        $this->logids += array_diff_key($this->get_current_ids(), $before);
    }

    /**
     * Remember the log of a response.
     *
     * @param int $logid Log ID, zero when the manager wrote none
     */
    public function add(int $logid): void {
        if ($logid > 0) {
            $this->logids[$logid] = $logid;
        }
    }

    /**
     * Anonymise all remembered logs; the actor's manager export must never retain pupil data.
     */
    public function anonymize(): void {
        log_store::anonymize_responses($this->contextid, $this->reportid, $this->logids);
        $this->logids = [];
    }
}
