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

/**
 * Processing state of a report, as stored in report_ai_analysis_reports.status.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
enum report_status: string {
    case PENDING = 'pending';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    /**
     * Get the state of a stored report.
     *
     * @param \stdClass $report Report record
     * @return self Report state
     */
    public static function of(\stdClass $report): self {
        return self::from($report->status);
    }

    /**
     * Whether a generation is queued or being processed.
     *
     * @return bool True for pending and running reports
     */
    public function is_active(): bool {
        return $this === self::PENDING || $this === self::RUNNING;
    }

    /**
     * Whether processing has ended, so the report may be run again.
     *
     * @return bool True for completed, failed and cancelled reports
     */
    public function is_terminal(): bool {
        return !$this->is_active();
    }

    /**
     * Whether the report has a final result or a safe failure description to export.
     *
     * @return bool True for completed and failed reports
     */
    public function is_exportable(): bool {
        return $this === self::COMPLETED || $this === self::FAILED;
    }

    /**
     * Get the Bootstrap colour of the status badge.
     *
     * @return string Contextual colour name
     */
    public function get_badge_colour(): string {
        return match ($this) {
            self::COMPLETED => 'success',
            self::RUNNING => 'info',
            self::FAILED => 'danger',
            self::CANCELLED => 'warning',
            self::PENDING => 'secondary',
        };
    }
}
