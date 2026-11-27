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

use core\di;
use core\lock\lock_config;
use core\task\manager as task_manager;
use local_ai_manager\local\data_wiper;
use local_ai_manager\local\prompt_response;
use local_ai_manager\local\usage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use report_ai_analysis\local\ai_request_provider;
use report_ai_analysis\local\report_manager;
use report_ai_analysis\tests\analysis_task_testcase;

/**
 * Generation recovery and the lifecycle of AI manager logs.
 *
 * @package    report_ai_analysis
 * @category   test
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(process_analysis_task::class)]
#[Group('report_ai_analysis')]
#[Group('local_mbs')]
#[Group('mebis')]
final class process_analysis_task_lifecycle_test extends analysis_task_testcase {
    /**
     * Legacy, invalid and obsolete task metadata causes no state or attribution writes.
     *
     * @param string $kind Obsolete work variant
     */
    #[DataProvider('obsolete_provider')]
    public function test_obsolete_work_is_a_noop(string $kind): void {
        global $DB;

        $s = $this->scenario();
        $data = ['reportid' => (int) $s->report->id, 'runversion' => 1];
        switch ($kind) {
            case 'missing generation':
                unset($data['runversion']);
                break;
            case 'zero generation':
                $data['runversion'] = 0;
                break;
            case 'negative generation':
                $data['runversion'] = -1;
                break;
            case 'invalid generation':
                $data['runversion'] = '1 forged';
                break;
            case 'newer stored generation':
                $DB->set_field('report_ai_analysis_reports', 'runversion', 2, ['id' => $s->report->id]);
                break;
            case 'future queue generation':
                $data['runversion'] = 2;
                break;
            case 'old attempt':
                $DB->set_field('report_ai_analysis_reports', 'retry_count', 1, ['id' => $s->report->id]);
                break;
            case 'null data':
                $data = null;
                break;
            case 'array data':
                $data = [1, 2];
                break;
            default:
                $DB->set_field('report_ai_analysis_reports', 'status', $kind, ['id' => $s->report->id]);
        }
        $s->task->set_custom_data($data);
        $before = $this->snapshot($s);
        $s->task->execute();

        $this->assertEquals($before, $this->snapshot($s));
        $this->assertSame([], $s->provider->requests);
        $this->assertSame([], $s->provider->availabilitychecks);
        $this->assertSame([], $this->queued($s));
    }

    /**
     * An already deleted report cannot be recreated by its old task.
     */
    public function test_deleted_report_is_skipped(): void {
        global $DB;

        $s = $this->scenario();
        di::get(report_manager::class)->delete((int) $s->report->id);
        $s->task->execute();
        $this->assertFalse($DB->record_exists('report_ai_analysis_reports', ['id' => $s->report->id]));
        $this->assertSame([], $s->provider->requests);
        $this->assertSame([], $this->subjects($s));
    }

    /**
     * The generation lock prevents duplicate processing; releasing it allows crashed running work to resume.
     */
    public function test_duplicate_generation_lock_and_crash_recovery(): void {
        global $DB;

        $s = $this->scenario();
        $DB->set_field('report_ai_analysis_reports', 'status', 'running', ['id' => $s->report->id]);
        $before = $this->snapshot($s);
        $lock = lock_config::get_lock_factory('report_ai_analysis')->get_lock('run:' . $s->report->id . ':1', 0);
        $this->assertNotFalse($lock);
        try {
            try {
                $s->task->execute();
                $this->fail('A busy generation must be retried by the task runner, not silently dropped');
            } catch (\moodle_exception $exception) {
                $this->assertSame('locktimeout', $exception->errorcode);
            }
            $this->assertEquals($before, $this->snapshot($s));
            $this->assertSame([], $s->provider->requests);
            $this->assertSame([], $s->provider->availabilitychecks);
        } finally {
            $lock->release();
        }
        $s->task->execute();
        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $completed = $this->snapshot($s);
        $s->task->execute();
        $this->assertEquals($completed, $this->snapshot($s));
        $this->assertCount(1, $s->provider->requests);
        $this->assert_locks_released($s);
    }

    /**
     * Resuming clears old copies/results and old exact log IDs, without losing queued privacy subjects early.
     */
    public function test_resuming_clears_partial_attempt_data_and_logs(): void {
        global $DB;

        $s = $this->scenario('individual');
        $DB->update_record('report_ai_analysis_reports', (object) [
            'id' => $s->report->id, 'status' => 'running', 'raw_data' => 'OLD_RAW', 'ai_result' => 'OLD_RESULT',
            'ai_model_name' => 'old-model', 'token_usage' => 99, 'execution_time' => 999, 'timecompleted' => 123,
            'error_code' => 'error_unknown', 'error_message' => 'Old error', 'error_details' => 'Old details',
        ]);
        $DB->set_field('report_ai_analysis_users', 'source_data', 'OLD_SUBJECT_RAW', ['reportid' => $s->report->id]);
        $DB->set_field('report_ai_analysis_users', 'ai_result', 'OLD_SUBJECT_RESULT', ['reportid' => $s->report->id]);
        $oldlog = $this->analysis_log($s, 'OLD_LOG');
        $otherlog = $this->analysis_log($s, 'OTHER_REPORT', ['itemid' => $s->report->id + 100]);
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        foreach ($s->provider->requests as $request) {
            $this->assertNull($request['report']->ai_result);
            $this->assertNull($request['report']->error_code);
            $this->assertNull($request['report']->timecompleted);
            $this->assertSame(0, (int) $request['report']->execution_time);
            $this->assertStringNotContainsString('OLD_', json_encode($request, JSON_THROW_ON_ERROR));
        }
        $this->assertSame(
            data_wiper::ANONYMIZE_STRING,
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $oldlog->id], MUST_EXIST)
        );
        $this->assertSame(
            'OTHER_REPORT',
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $otherlog->id], MUST_EXIST)
        );
        $this->assert_logs($s, true);
    }

    /**
     * Cancellation, deletion and complete replacement generations are not overwritten by a late old response.
     *
     * @param string $operation Real manager mutation
     * @param string $mode Analysis mode
     * @param int $code Late old response code
     */
    #[DataProvider('lifecycle_provider')]
    public function test_late_response_preserves_current_lifecycle(string $operation, string $mode, int $code): void {
        global $DB;

        $s = $this->scenario($mode);
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $expected = null;
        $replacement = null;
        $s->provider->onrequest = function () use ($s, $operation, $code, &$expected, &$replacement): prompt_response {
            $id = (int) $s->report->id;
            if ($operation === 'delete') {
                di::get(report_manager::class)->delete($id);
            } else {
                di::get(report_manager::class)->cancel($id);
                if ($operation !== 'cancel') {
                    di::get(report_manager::class)->rerun($id);
                    if ($operation === 'replacement completes') {
                        $replacement = new request_provider();
                        $replacement->onrequest = static fn(): prompt_response =>
                            request_provider::success('<p>NEW GENERATION</p>');
                        di::set(ai_request_provider::class, $replacement);
                        $newtask = $this->queued($s)[0];
                        try {
                            $newtask->execute();
                            $this->fail('Replacement must wait for the old request to capture its log IDs');
                        } catch (\moodle_exception $exception) {
                            $this->assertSame('locktimeout', $exception->errorcode);
                        }
                        $this->assertSame([], $replacement->requests);
                        di::set(ai_request_provider::class, $s->provider);
                    }
                }
            }
            $expected = $this->snapshot($s);
            return $code === 200 ? request_provider::success('<p>OBSOLETE RESPONSE</p>') : request_provider::failure($code);
        };
        $s->task->execute();

        $this->assertNotNull($expected);
        $this->assertEquals($expected, $this->snapshot($s));
        $this->assertCount(1, $s->provider->requests);
        if ($operation === 'delete') {
            $this->assertFalse($DB->record_exists('report_ai_analysis_reports', ['id' => $s->report->id]));
        } else {
            $this->assertGreaterThan(1, (int) $this->report($s)->runversion);
            $this->assertStringNotContainsString('OBSOLETE RESPONSE', (string) $this->report($s)->ai_result);
        }
        if ($code === 200) {
            $this->assert_logs($s, true);
        }
        if ($replacement) {
            di::set(ai_request_provider::class, $replacement);
            $newtask = $this->queued($s)[0];
            task_manager::delete_adhoc_task($newtask->get_id());
            $newtask->execute();
            di::set(ai_request_provider::class, $s->provider);
            $this->assertSame('completed', $this->report($s)->status);
            $this->assertStringContainsString('NEW GENERATION', $this->report($s)->ai_result);
            $this->assertNotEmpty($replacement->logids);
            foreach ($replacement->logids as $id) {
                $log = $DB->get_record('local_ai_manager_request_log', ['id' => $id], '*', MUST_EXIST);
                $this->assertNull($log->userid);
                $this->assertSame(data_wiper::ANONYMIZE_STRING, $log->promptcompletion);
                $this->assertSame(12, (int) $log->value);
            }
            $this->assertGreaterThan(max($s->provider->logids), min($replacement->logids));
            $completed = $this->snapshot($s);
            $s->task->execute();
            $this->assertEquals($completed, $this->snapshot($s));
        }
        $this->assert_locks_released($s);
    }

    /**
     * Cancellation after multiple successful responses wipes every known ID and never requests the next author.
     */
    public function test_cancellation_cleans_all_earlier_response_ids(): void {
        $s = $this->scenario('individual');
        $this->post($s, $s->silent, 'THIRD_AUTHOR_SOURCE');
        $expected = null;
        $s->provider->onrequest = function (array $request, int $number) use ($s, &$expected): prompt_response {
            if ($number === 2) {
                di::get(report_manager::class)->cancel((int) $s->report->id);
                $expected = $this->snapshot($s);
            }
            return request_provider::success('<p>Late individual ' . $number . '</p>');
        };
        $s->task->execute();

        $this->assertSame('cancelled', $this->report($s)->status);
        $this->assertEquals($expected, $this->snapshot($s));
        $this->assertCount(2, $s->provider->requests);
        $this->assertCount(2, $s->provider->logids);
        $this->assert_logs($s, true);
    }

    /**
     * Absent response linkage must never fall back to wiping the replacement generation's whole report log.
     */
    public function test_late_response_without_log_id_preserves_new_generation_logs(): void {
        global $DB;

        $s = $this->scenario();
        $s->provider->createlogs = false;
        $newlogid = 0;
        $s->provider->onrequest = function () use ($s, &$newlogid): prompt_response {
            di::get(report_manager::class)->cancel((int) $s->report->id);
            di::get(report_manager::class)->rerun((int) $s->report->id);
            $newlogid = (int) $this->analysis_log($s, 'KEEP_NEW_GENERATION_LOG')->id;
            return prompt_response::create_from_result('unlinked-response', new usage(1), '<p>Old response without ID</p>');
        };
        $s->task->execute();

        $this->assertGreaterThan(0, $newlogid);
        $this->assertSame('pending', $this->report($s)->status);
        $this->assertSame(3, (int) $this->report($s)->runversion);
        $this->assertSame(
            'KEEP_NEW_GENERATION_LOG',
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $newlogid], MUST_EXIST)
        );
        $this->assertCount(1, $this->queued($s));
    }

    /**
     * Manager events/output formatting may throw after insertion but before returning the response ID.
     */
    public function test_exception_after_log_insert_cleans_unreturned_response(): void {
        $s = $this->scenario();
        $s->provider->onlogged = static function (): void {
            throw new \RuntimeException('Synthetic post-insert formatting failure');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_unknown');
        $this->assert_logs($s, true);
        $before = $this->snapshot($s);
        $s->task->execute();
        $this->assertEquals($before, $this->snapshot($s));
        $this->assert_logs($s, true);
        $this->assert_locks_released($s);
    }

    /**
     * A new generation waits for the previous request's log capture, without failing its report.
     */
    public function test_replacement_worker_does_not_log_concurrently(): void {
        $s = $this->scenario();
        $lock = lock_config::get_lock_factory('report_ai_analysis')->get_lock('requests:' . $s->report->id, 0);
        $this->assertNotFalse($lock);
        $before = $this->snapshot($s);
        try {
            try {
                $s->task->execute();
                $this->fail('The core runner must receive a retriable lock failure');
            } catch (\moodle_exception $exception) {
                $this->assertSame('locktimeout', $exception->errorcode);
            }
            $this->assertEquals($before, $this->snapshot($s));
            $this->assertSame([], $s->provider->requests);
        } finally {
            $lock->release();
        }
        $this->assert_locks_released($s);
    }

    /**
     * Terminal and deleted tasks recover residual logs without rewriting report state.
     *
     * @param string $state State left after a crash
     */
    #[DataProvider('cleanup_state_provider')]
    public function test_repeated_inactive_task_cleans_residual_logs(string $state): void {
        global $DB;

        $s = $this->scenario();
        $log = $this->analysis_log($s, 'RESIDUAL_PERSONAL_DATA');
        if ($state === 'deleted') {
            $DB->delete_records('report_ai_analysis_reports', ['id' => $s->report->id]);
        } else {
            $DB->set_field('report_ai_analysis_reports', 'status', $state, ['id' => $s->report->id]);
        }
        $before = $this->snapshot($s);
        $s->task->execute();
        $s->task->execute();

        $this->assertEquals($before, $this->snapshot($s));
        $this->assertSame([], $s->provider->requests);
        $this->assertSame(
            data_wiper::ANONYMIZE_STRING,
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $log->id], MUST_EXIST)
        );
        $this->assertNull($DB->get_field('local_ai_manager_request_log', 'userid', ['id' => $log->id], MUST_EXIST));
        $this->assert_locks_released($s);
    }

    /**
     * Superseded tasks must not wipe a replacement generation's outstanding log.
     */
    public function test_repeated_stale_task_preserves_new_generation_log(): void {
        global $DB;

        $s = $this->scenario();
        $DB->set_field('report_ai_analysis_reports', 'runversion', 2, ['id' => $s->report->id]);
        $log = $this->analysis_log($s, 'NEW_GENERATION_PERSONAL_COPY');
        $before = $this->snapshot($s);
        $s->task->execute();
        $s->task->execute();

        $this->assertEquals($before, $this->snapshot($s));
        $this->assertSame(
            'NEW_GENERATION_PERSONAL_COPY',
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $log->id], MUST_EXIST)
        );
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * A crashed worker's logged copy is also wiped when its actor can no longer resume.
     */
    public function test_crashed_attempt_log_is_cleaned_when_access_was_revoked(): void {
        global $DB;

        $s = $this->scenario();
        $DB->set_field('report_ai_analysis_reports', 'status', 'running', ['id' => $s->report->id]);
        $old = $this->analysis_log($s, 'CRASHED_ATTEMPT');
        $this->suspend_enrolment($s, (int) $s->teacher->id);
        $s->task->execute();

        $this->assert_failed($s, 'error_access_revoked');
        $this->assertSame([], $s->provider->requests);
        $this->assertSame(
            data_wiper::ANONYMIZE_STRING,
            $DB->get_field('local_ai_manager_request_log', 'prompttext', ['id' => $old->id], MUST_EXIST)
        );
    }

    /**
     * Metadata/status cases which may never restart a report.
     *
     * @return array Test cases
     */
    public static function obsolete_provider(): array {
        $cases = ['missing generation', 'zero generation', 'negative generation', 'invalid generation',
            'newer stored generation', 'future queue generation', 'old attempt', 'null data', 'array data',
            'completed', 'failed', 'cancelled'];
        return array_combine($cases, array_map(static fn(string $case): array => [$case], $cases));
    }

    /**
     * Real lifecycle mutations for successful and failed late responses in both modes.
     *
     * @return array Test cases
     */
    public static function lifecycle_provider(): array {
        $cases = [];
        foreach (['aggregated', 'individual'] as $mode) {
            foreach (['cancel', 'delete', 'rerun', 'replacement completes'] as $operation) {
                foreach ([200, 503] as $code) {
                    if ($operation === 'replacement completes' && $code !== 200) {
                        continue;
                    }
                    $cases["$mode $operation $code"] = [$operation, $mode, $code];
                }
            }
        }
        return $cases;
    }

    /**
     * States which stop processing, not recovery of residual personal copies.
     *
     * @return array Test states
     */
    public static function cleanup_state_provider(): array {
        return [['completed'], ['failed'], ['cancelled'], ['deleted']];
    }
}
