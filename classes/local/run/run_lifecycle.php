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

use Closure;
use core\clock;
use core\context;
use core\di;
use core\task\manager as task_manager;
use core_text;
use report_ai_analysis\data_collector;
use report_ai_analysis\error_info;
use report_ai_analysis\exception\source_forbidden_exception;
use report_ai_analysis\exception\task_changed_exception;
use report_ai_analysis\local\config;
use report_ai_analysis\local\participant_resolver;
use report_ai_analysis\local\report_manager;
use report_ai_analysis\local\report_status;
use report_ai_analysis\scope_builder;
use report_ai_analysis\task\process_analysis_task;
use stdClass;
use Throwable;

/**
 * State transitions of one report generation in the database.
 *
 * Every transition is generation- and attempt-checked and runs under the report lock in a short
 * delegated transaction; neither spans collection or an external request.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_lifecycle {
    /** @var participant_resolver|null Participants in scope, reused between the per-author snapshot checks. */
    private ?participant_resolver $participants = null;

    /**
     * Create the lifecycle of one attempt.
     *
     * @param stdClass $run Expected generation: id, runversion, retry_count and, after start, the report fields
     * @param actor_guard $guard Access check of the queuing user
     * @param float $starttime Start of this attempt
     */
    public function __construct(
        /** @var stdClass Expected generation and, after start, its immutable report fields. */
        private stdClass $run,
        /** @var actor_guard Access check of the queuing user. */
        private readonly actor_guard $guard,
        /** @var float Start of this attempt, so retried runs report their total execution time. */
        private readonly float $starttime
    ) {
    }

    /**
     * Get the report as loaded when the attempt started.
     *
     * @return stdClass Report record
     */
    public function get_report(): stdClass {
        return $this->run;
    }

    /**
     * Mark the generation as running and clear data of an earlier attempt.
     *
     * Finished individual results of the same generation are kept for a retry.
     */
    public function start(): void {
        $this->run = $this->transition(function (stdClass $report): stdClass {
            global $DB;

            $this->guard->assert_access($report);
            $this->clear_attempt_data((int) $report->id, (int) $report->retry_count > 0);
            $DB->update_record('report_ai_analysis_reports', (object) [
                'id' => $report->id,
                'status' => report_status::RUNNING->value,
                'error_message' => null,
                'error_details' => null,
                'error_code' => null,
                'truncated' => 0,
                'timemodified' => di::get(clock::class)->time(),
            ]);
            return $report;
        });
    }

    /**
     * Require that the queuing user still may perform the action on the current report.
     *
     * @return context Authorised course context
     */
    public function assert_access(): context {
        return $this->guard->assert_access($this->get_current_report());
    }

    /**
     * Restore only recognised scope fields and bind them to the real report context.
     *
     * @return scope_builder Validated scope definition
     * @throws source_forbidden_exception If the scope does not belong to the report course
     */
    public function restore_scope(): scope_builder {
        try {
            $scope = scope_builder::from_json($this->run->scope_details);
        } catch (Throwable $exception) {
            throw new source_forbidden_exception($exception->getMessage());
        }
        $context = context::instance_by_id($this->run->contextid);
        if ($context->contextlevel !== CONTEXT_COURSE || (int) $context->instanceid !== $scope->get_course_in_scope()) {
            throw new source_forbidden_exception('Stored scope does not belong to the report course');
        }
        return $scope;
    }

    /**
     * Revalidate the captured payload, not the current course as a whole.
     *
     * Check captured identities, content and current permissions only. New posts, requests and authors
     * do not invalidate an otherwise unchanged snapshot and never enter an already prepared prompt.
     *
     * @param scope_builder $scope Original scope
     * @param data_collector $collector Collector whose providers validate their own data
     * @param array $collected Original authorised payload, or the part of it about to be sent
     * @param bool $fresh Whether participants are reloaded instead of reused from an earlier check of this run
     */
    public function assert_snapshot(scope_builder $scope, data_collector $collector, array $collected, bool $fresh = true): void {
        $this->participants ??= new participant_resolver($scope);
        if ($fresh) {
            $this->participants->reset();
        }
        $this->assert_access();
        $scope->validate_sources();
        $collector->assert_snapshot($collected, $this->participants);
        $this->assert_access();
    }

    /**
     * Persist exact attribution before the first outbound request, even when raw storage is disabled.
     *
     * At most half the configured shared raw-copy budget is reserved for the parent; the remainder
     * is consumed by participant prefixes in request order. A depleted copy budget leaves null,
     * not another full copy per user. Raw-copy shortening does not imply an incomplete AI request.
     *
     * @param array $sources Included author strings
     * @param string|null $request Aggregated request source, or null in individual mode
     * @param bool $truncated Whether collection or request formatting was shortened
     * @return array Results of included authors kept from an earlier attempt of this generation, keyed by user ID
     */
    public function store_sources(array $sources, ?string $request, bool $truncated): array {
        $raw = null;
        $copies = array_fill_keys(array_keys($sources), null);
        $config = di::get(config::class);
        if ($config->stores_raw_data()) {
            $limit = $config->get_raw_data_limit();
            $parent = core_text::substr($request ?? implode("\n\n", $sources), 0, intdiv($limit, 2));
            $raw = $parent !== '' ? $parent : null;
            $remaining = $limit - core_text::strlen($parent);
            foreach ($sources as $userid => $source) {
                if ($remaining <= 0) {
                    break;
                }
                $copies[$userid] = core_text::substr($source, 0, $remaining);
                $remaining -= core_text::strlen($copies[$userid]);
            }
        }
        return $this->transition(function (stdClass $report) use ($copies, $raw, $truncated): array {
            global $DB;

            $this->guard->assert_access($report);
            $kept = array_intersect_key(array_filter(
                $DB->get_records_menu('report_ai_analysis_users', ['reportid' => $report->id], '', 'userid, ai_result'),
                static fn(?string $result): bool => $result !== null
            ), $copies);
            $DB->delete_records('report_ai_analysis_users', ['reportid' => $report->id]);
            $records = [];
            foreach ($copies as $userid => $source) {
                $records[] = (object) [
                    'reportid' => $report->id, 'userid' => $userid, 'source_data' => $source, 'ai_result' => $kept[$userid] ?? null,
                ];
            }
            $DB->insert_records('report_ai_analysis_users', $records);
            $DB->update_record('report_ai_analysis_reports', (object) [
                'id' => $report->id, 'raw_data' => $raw, 'truncated' => (int) $truncated,
            ]);
            return $kept;
        });
    }

    /**
     * Persist one finished individual result at once, so a retry of this generation does not request it again.
     *
     * @param int $userid Author of the analysed contributions
     * @param string $result Cleaned result HTML
     * @param int $tokens Tokens used for this result
     * @param string $model Model that produced this result
     */
    public function store_individual_result(int $userid, string $result, int $tokens, string $model): void {
        $this->transition(function (stdClass $report) use ($userid, $result, $tokens, $model): void {
            global $DB;

            $DB->set_field('report_ai_analysis_users', 'ai_result', $result, ['reportid' => $report->id, 'userid' => $userid]);
            $DB->update_record('report_ai_analysis_reports', (object) [
                'id' => $report->id,
                'token_usage' => (int) $report->token_usage + $tokens,
                'ai_model_name' => self::merge_models($report->ai_model_name, [$model]),
            ]);
        });
    }

    /**
     * Store the assembled result and mark the generation as completed.
     *
     * @param analysis_mode $mode Mode assembling the stored result
     * @param array $results Result HTML keyed like the requests
     * @param array $sources Included author strings
     * @param string[] $models Models of the responses of this attempt
     * @param int $tokens Tokens used in this attempt
     */
    public function complete(analysis_mode $mode, array $results, array $sources, array $models, int $tokens): void {
        $this->transition(function (stdClass $report) use ($mode, $results, $sources, $models, $tokens): void {
            global $DB;

            $this->guard->assert_access($report);
            [$html, $model, $tokens] = $mode->assemble($report, $results, $sources, $models, $tokens);
            $now = di::get(clock::class)->time();
            $DB->update_record('report_ai_analysis_reports', (object) [
                'id' => $report->id,
                'status' => report_status::COMPLETED->value,
                'ai_result' => $html,
                'resultformat' => FORMAT_HTML,
                'ai_model_name' => $model,
                'token_usage' => $tokens,
                'execution_time' => (int) $report->execution_time + $this->get_elapsed_seconds(),
                'timecompleted' => $now,
                'timemodified' => $now,
            ]);
        });
    }

    /**
     * Save failure or retry state atomically; a failed queue or write gets one separate terminal-state attempt.
     *
     * @param Throwable $exception Processing failure
     * @param failure_policy $policy Classification of the failure
     */
    public function store_failure(Throwable $exception, failure_policy $policy): void {
        try {
            $this->transition(function (stdClass $report) use ($exception, $policy): void {
                $this->write_failure($report, $exception, $policy, true);
            });
        } catch (Throwable $writeexception) {
            if ($policy->is_obsolete($writeexception)) {
                return;
            }
            try {
                $this->transition(function (stdClass $report) use ($writeexception, $policy): void {
                    $this->write_failure($report, $writeexception, $policy, false);
                });
            } catch (Throwable $finalexception) {
                if (!$policy->is_obsolete($finalexception)) {
                    // Database unavailability cannot be reported as a successfully persisted failure.
                    throw $finalexception;
                }
            }
        }
    }

    /**
     * Combine distinct model names into the bounded report field.
     *
     * @param string|null $existing Comma-separated models already stored for this generation
     * @param string[] $models Models of new responses
     * @return string Distinct model names, at most 100 characters
     */
    public static function merge_models(?string $existing, array $models): string {
        $all = array_merge($existing === null || $existing === '' ? [] : explode(', ', $existing), $models);
        return core_text::substr(implode(', ', array_unique($all)), 0, 100);
    }

    /**
     * Reject deleted, terminal, superseded and already retried work without writing any old state.
     *
     * @return stdClass Current report
     * @throws task_changed_exception If the generation is no longer current
     */
    public function get_current_report(): stdClass {
        global $DB;

        $report = $DB->get_record('report_ai_analysis_reports', ['id' => $this->run->id]);
        if (
            !$report || (int) $report->runversion !== (int) $this->run->runversion ||
                (int) $report->retry_count !== (int) $this->run->retry_count ||
            !(report_status::tryFrom((string) $report->status)?->is_active())
        ) {
            throw new task_changed_exception();
        }
        foreach (['contextid', 'userid', 'action', 'scope_details', 'prompt'] as $field) {
            if (isset($this->run->{$field}) && (string) $this->run->{$field} !== (string) $report->{$field}) {
                throw new task_changed_exception();
            }
        }
        return $report;
    }

    /**
     * Perform an atomic, generation- and attempt-checked transition under the manager's shared lock.
     *
     * @param Closure $callback Short database operation, never collection or a request
     * @return mixed Callback result
     */
    private function transition(Closure $callback): mixed {
        global $DB;

        $lock = di::get(report_manager::class)->get_lock((int) $this->run->id);
        try {
            $report = $this->get_current_report();
            $hadtransaction = $DB->is_transaction_started();
            $transaction = $DB->start_delegated_transaction();
            $result = $callback($report);
            $transaction->allow_commit();
            return $result;
        } catch (Throwable $exception) {
            try {
                if (isset($transaction) && !$transaction->is_disposed()) {
                    $transaction->rollback($exception);
                }
            } finally {
                // A driver can fail after core disposes the handle. Never unwind a caller-owned transaction.
                if (isset($hadtransaction) && !$hadtransaction && $DB->is_transaction_started()) {
                    $DB->force_transaction_rollback();
                }
            }
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * Write a minimal error object, never a partly populated success object. Caller owns the transaction.
     *
     * @param stdClass $report Current locked report
     * @param Throwable $exception Failure to classify
     * @param failure_policy $policy Classification of the failure
     * @param bool $allowretry Whether an explicitly typed transient error may schedule a retry
     */
    private function write_failure(stdClass $report, Throwable $exception, failure_policy $policy, bool $allowretry): void {
        global $DB;

        $retry = $allowretry && (int) $report->retry_count < di::get(config::class)->get_retry_limit() &&
            $policy->is_retryable($exception);
        if ($retry) {
            $this->guard->assert_access($report);
        }
        $this->clear_attempt_data((int) $report->id, $retry);
        $code = $policy->get_error_code($exception);
        $description = error_info::get_description($code);
        $now = di::get(clock::class)->time();
        $update = (object) [
            'id' => $report->id,
            'status' => ($retry ? report_status::PENDING : report_status::FAILED)->value,
            'error_code' => $code,
            'error_message' => $description,
            'error_details' => $policy->get_details($exception, $description),
            'timemodified' => $now,
            'timecompleted' => $retry ? null : $now,
        ];
        if ($retry) {
            $update->retry_count = (int) $report->retry_count + 1;
            $update->execution_time = (int) $report->execution_time + $this->get_elapsed_seconds();
        }
        $DB->update_record('report_ai_analysis_reports', $update);
        if ($retry) {
            $task = new process_analysis_task();
            $task->set_userid((int) $this->guard->get_userid());
            $task->set_custom_data([
                'reportid' => (int) $report->id,
                'contextid' => (int) $report->contextid,
                'runversion' => (int) $report->runversion,
                'retry_count' => $update->retry_count,
            ]);
            $task->set_next_run_time($now + $policy->get_retry_delay($update->retry_count));
            if (!task_manager::queue_adhoc_task($task)) {
                throw new \coding_exception('Could not queue the analysis retry');
            }
        }
    }

    /**
     * Clear attempt-local copies without removing privacy discovery or mutating a loaded report object.
     *
     * @param int $reportid Report protected by its lock and transaction
     * @param bool $keepresults Whether finished individual results and their usage are kept for a retry
     */
    private function clear_attempt_data(int $reportid, bool $keepresults): void {
        global $DB;

        $update = (object) [
            'id' => $reportid,
            'ai_result' => null,
            'raw_data' => null,
            'timecompleted' => null,
            'resultformat' => FORMAT_HTML,
        ];
        if (!$keepresults) {
            $update->ai_model_name = null;
            $update->token_usage = null;
            $update->execution_time = 0;
        }
        $DB->update_record('report_ai_analysis_reports', $update);
        $DB->set_field('report_ai_analysis_users', 'source_data', null, ['reportid' => $reportid]);
        if (!$keepresults) {
            $DB->set_field('report_ai_analysis_users', 'ai_result', null, ['reportid' => $reportid]);
        }
    }

    /**
     * Get the whole seconds since this attempt started.
     *
     * @return int Elapsed seconds, rounded up
     */
    private function get_elapsed_seconds(): int {
        return (int) ceil(max(0, microtime(true) - $this->starttime));
    }
}
