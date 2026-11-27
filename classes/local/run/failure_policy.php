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

use report_ai_analysis\error_info;
use report_ai_analysis\exception\retryable_exception;
use report_ai_analysis\exception\task_changed_exception;
use Throwable;

/**
 * Classifies failures of a run: retry decision, user-safe error code and technical details.
 *
 * Only typed exceptions are evaluated, never translated text or diagnostics.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class failure_policy {
    /**
     * Whether the failure is a transient AI service failure which may be retried.
     *
     * @param Throwable $exception Processing failure
     * @return bool True for typed transient failures
     */
    public function is_retryable(Throwable $exception): bool {
        return $exception instanceof retryable_exception;
    }

    /**
     * Whether the run was superseded, so no state of it may be written.
     *
     * @param Throwable $exception Processing failure
     * @return bool True if the generation was cancelled, replaced or deleted
     */
    public function is_obsolete(Throwable $exception): bool {
        return $exception instanceof task_changed_exception;
    }

    /**
     * Get the delay before a retry; it doubles with every attempt.
     *
     * @param int $retrycount Number of the retry, starting with 1
     * @return int Delay in seconds
     */
    public function get_retry_delay(int $retrycount): int {
        return 60 * (2 ** ($retrycount - 1));
    }

    /**
     * Return only allowlisted localised codes, including the manager's typed missing-purpose exception.
     *
     * @param Throwable $exception Processing failure
     * @return string Safe error code
     */
    public function get_error_code(Throwable $exception): string {
        if ($exception instanceof \moodle_exception) {
            if ($exception->errorcode === 'error_limitreached' && $exception->module === 'local_ai_manager') {
                return 'error_rate_limit';
            }
            if ($exception->errorcode === 'error_noaitoolassignedforpurpose') {
                return 'error_purposenotconfigured';
            }
            if (error_info::is_user_error_code($exception->errorcode)) {
                return $exception->errorcode;
            }
        }
        return 'error_unknown';
    }

    /**
     * Get technical details from an exception without exposing them to users.
     *
     * @param Throwable $exception Processing failure
     * @param string|null $description User-facing error description
     * @return string|null Technical diagnostics for the debug-gated presentation
     */
    public function get_details(Throwable $exception, ?string $description = null): ?string {
        $details = [];
        if ($exception instanceof \moodle_exception && !empty($exception->debuginfo)) {
            $details[] = $exception->debuginfo;
        }
        if ($exception->getMessage() !== '' && $exception->getMessage() !== $description) {
            $details[] = $exception->getMessage();
        }
        $details = array_unique($details);
        return $details ? implode("\n", $details) : null;
    }
}
