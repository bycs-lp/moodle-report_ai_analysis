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

namespace report_ai_analysis\task;

use core\context;
use core\di;
use core\lock\lock;
use core\lock\lock_config;
use core\task\adhoc_task;
use report_ai_analysis\data_collector;
use report_ai_analysis\local\ai_backend;
use report_ai_analysis\local\ai_request_provider;
use report_ai_analysis\local\config;
use report_ai_analysis\local\run\actor_guard;
use report_ai_analysis\local\run\analysis_mode;
use report_ai_analysis\local\run\failure_policy;
use report_ai_analysis\local\run\prompt_builder;
use report_ai_analysis\local\run\response_logs;
use report_ai_analysis\local\run\run_lifecycle;
use report_ai_analysis\scope_builder;
use stdClass;
use Throwable;

/**
 * Process one generation as its queued actor, never as the cron administrator.
 *
 * A run lock excludes concurrent attempts. Report locks protect short database transitions only;
 * neither those locks nor delegated transactions span collection or an external request.
 * The task orchestrates the steps; state transitions, access checks, prompt budgets, failure
 * classification and the analysis mode live in report_ai_analysis\local\run.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_analysis_task extends adhoc_task {
    #[\Override]
    public function get_name(): string {
        return get_string('task_process_analysis', 'report_ai_analysis');
    }

    /**
     * Execute a current generation; obsolete tasks are harmless no-ops, a busy generation is retried by core.
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        $run = self::get_run($data);
        if ($run === null) {
            return;
        }
        [$runlock, $requestlock] = $this->acquire_locks($run);
        $lifecycle = new run_lifecycle($run, new actor_guard($this->get_userid()), microtime(true));
        $logs = null;
        $scope = $collector = $collected = null;
        try {
            $logs = response_logs::recover($run, $data);
            $lifecycle->start();
            $scope = $lifecycle->restore_scope();
            $backend = di::get(ai_request_provider::class);
            [$collector, $collected, $prefix] = $this->collect($lifecycle, $scope, $backend);
            $this->analyse($lifecycle, $scope, $backend, $logs, $collector, $collected, $prefix);
        } catch (Throwable $exception) {
            $this->fail($lifecycle, $exception, $scope, $collector, $collected);
        } finally {
            try {
                $logs?->anonymize();
            } finally {
                $requestlock->release();
                $runlock->release();
            }
        }
    }

    /**
     * Read the expected generation from the task data; old tasks without a generation cannot be associated safely.
     *
     * @param mixed $data Task custom data
     * @return stdClass|null Generation with id, runversion and retry_count, or null for unusable data
     */
    private static function get_run(mixed $data): ?stdClass {
        if (!($data instanceof stdClass)) {
            return null;
        }
        $reportid = filter_var($data->reportid ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $runversion = filter_var($data->runversion ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $attempt = filter_var($data->retry_count ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($reportid === false || $runversion === false || $attempt === false) {
            return null;
        }
        return (object) ['id' => $reportid, 'runversion' => $runversion, 'retry_count' => $attempt];
    }

    /**
     * Take the run lock of the generation and the request lock of the report.
     *
     * The request lock keeps a replacement worker from logging concurrently, which makes the IDs of
     * logs written before an exception attributable without reading personal log text.
     *
     * @param stdClass $run Expected generation
     * @return lock[] Run lock and request lock
     * @throws \moodle_exception If a lock is busy; core retries the task
     */
    private function acquire_locks(stdClass $run): array {
        $factory = lock_config::get_lock_factory('report_ai_analysis');
        $runlock = $factory->get_lock("run:{$run->id}:{$run->runversion}", 0);
        if (!$runlock) {
            // Let the core task runner retry; a finished concurrent run makes the retry a harmless no-op.
            throw new \moodle_exception('locktimeout');
        }
        $requestlock = $factory->get_lock('requests:' . $run->id, 0);
        if (!$requestlock) {
            $runlock->release();
            throw new \moodle_exception('locktimeout');
        }
        return [$runlock, $requestlock];
    }

    /**
     * Check the backend and access before any source data is read, then collect within the record budget.
     *
     * @param run_lifecycle $lifecycle Lifecycle of the run
     * @param scope_builder $scope Restored scope
     * @param ai_backend $backend AI service
     * @return array Collector, collected payload and instruction prefix
     */
    private function collect(run_lifecycle $lifecycle, scope_builder $scope, ai_backend $backend): array {
        $report = $lifecycle->get_report();
        $backend->require_available((int) $report->contextid);
        $prefix = (new prompt_builder())->get_prefix($report);
        $collector = new data_collector($scope, di::get(config::class)->get_record_limit());
        $lifecycle->assert_access();
        return [$collector, $collector->collect(), $prefix];
    }

    /**
     * Attribute the data, send the requests of the analysis mode and complete the report.
     *
     * @param run_lifecycle $lifecycle Lifecycle of the run
     * @param scope_builder $scope Restored scope
     * @param ai_backend $backend AI service
     * @param response_logs $logs Logs to anonymise
     * @param data_collector $collector Collector of the run
     * @param array $collected Authorised payload
     * @param string $prefix Instruction prefix
     */
    private function analyse(
        run_lifecycle $lifecycle,
        scope_builder $scope,
        ai_backend $backend,
        response_logs $logs,
        data_collector $collector,
        array $collected,
        string $prefix
    ): void {
        $report = $lifecycle->get_report();
        $prompts = new prompt_builder();
        $mode = analysis_mode::for_scope($scope);
        $truncated = false;
        [$sources, $request] = $mode->prepare($collector, $collected, $prompts, $prompts->get_budget($prefix), $truncated);
        // Results of an earlier attempt of this generation were already paid for and are kept.
        $results = $lifecycle->store_sources($sources, $request, $truncated);
        $requests = $mode->get_requests($sources, $request, $results);
        $backend->require_quota((int) $report->contextid, count($requests));
        $context = context::instance_by_id($report->contextid);
        $models = [];
        $tokens = 0;
        foreach ($requests as $key => $source) {
            $backend->require_available((int) $report->contextid);
            // Each request is checked on its own payload; the final check covers the whole payload.
            $payload = $mode->get_request_payload($collector, $collected, (int) $key);
            $lifecycle->assert_snapshot($scope, $collector, $payload, !$mode->reuses_participants());
            $before = $logs->get_current_ids();
            try {
                $result = $backend->request($prefix . $source, $context, (int) $report->id);
            } catch (Throwable $exception) {
                $logs->add_written_since($before);
                throw $exception;
            }
            // Capture the ID before the result is inspected, so a failed response is still anonymised.
            $logs->add($result->logid);
            $results[$key] = $result->require_success();
            $models[] = $result->model;
            $tokens += $result->tokens;
            // Response data is now captured locally. The actor's manager export must never retain pupil data.
            $logs->anonymize();
            $mode->store_result($lifecycle, (int) $key, $results[$key], $result);
        }
        $lifecycle->assert_snapshot($scope, $collector, $collected);
        $lifecycle->complete($mode, $results, $sources, $models, $tokens);
    }

    /**
     * Store the failure unless the run was superseded.
     *
     * Typed connector exceptions must not schedule retries after a concurrent withdrawal, so a
     * collected payload is revalidated first and a failing check replaces the original failure.
     *
     * @param run_lifecycle $lifecycle Lifecycle of the run
     * @param Throwable $exception Processing failure
     * @param scope_builder|null $scope Restored scope, if the run got that far
     * @param data_collector|null $collector Collector, if the run got that far
     * @param array|null $collected Collected payload, if the run got that far
     */
    private function fail(
        run_lifecycle $lifecycle,
        Throwable $exception,
        ?scope_builder $scope,
        ?data_collector $collector,
        ?array $collected
    ): void {
        if ($scope !== null && $collector !== null && $collected !== null) {
            try {
                $lifecycle->assert_snapshot($scope, $collector, $collected);
            } catch (Throwable $currentexception) {
                $exception = $currentexception;
            }
        }
        $policy = new failure_policy();
        if (!$policy->is_obsolete($exception)) {
            $lifecycle->store_failure($exception, $policy);
        }
    }
}
