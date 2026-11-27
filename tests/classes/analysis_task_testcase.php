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

namespace report_ai_analysis\tests;

use context_block;
use context_course;
use core\di;
use core\lock\db_record_lock_factory;
use core\lock\lock_config;
use core\task\manager as task_manager;
use core_text;
use local_ai_manager\local\data_wiper;
use report_ai_analysis\error_info;
use report_ai_analysis\local\ai_log_provider;
use report_ai_analysis\local\ai_request_provider;
use report_ai_analysis\scope_builder;
use report_ai_analysis\task\process_analysis_task;
use report_ai_analysis\task\request_provider;
use stdClass;

/**
 * Shared scenario and assertions for the worker tests of process_analysis_task.
 *
 * PostgreSQL runs deliberately do not wrap each test in a reset transaction: network boundaries,
 * delegated rollback and non-reentrant record locks must behave as they do in a real worker.
 * These are deterministic single-process interleavings, not a claim of multiprocess verification.
 *
 * @package    report_ai_analysis
 * @category   test
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class analysis_task_testcase extends \advanced_testcase {
    /**
     * Load test-only collaborators without adding production autoloading hooks.
     */
    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        require_once(__DIR__ . '/../task/fixtures/request_provider.php');
        require_once(__DIR__ . '/../task/fixtures/database_fault.php');
    }

    /**
     * Release injected request/source objects before the next test.
     */
    protected function tearDown(): void {
        di::reset_container();
        parent::tearDown();
    }

    /**
     * Create an explicit per-test fixture; no common setUp creates data or grants an administrator to the worker.
     *
     * @param string $mode Analysis mode
     * @return stdClass Course, real actors/sources, queued-generation fixture and request boundary
     */
    protected function scenario(string $mode = 'aggregated'): stdClass {
        global $CFG, $DB;

        // Isolate injected services between the sub-scenarios that share one test method.
        di::reset_container();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->forceclean = false;
        // PostgreSQL advisory locks are reentrant on one connection; record locks make this test deterministic.
        $CFG->lock_factory = db_record_lock_factory::class;
        foreach (
            ['system_prompt' => 'SYSTEM INSTRUCTIONS', 'store_raw_data' => 1, 'truncate_raw_data_length' => 500000,
            'max_records_per_analysis' => 1000, 'retry_on_failure' => 0] as $name => $value
        ) {
            set_config($name, $value, 'report_ai_analysis');
        }
        $generator = $this->getDataGenerator();
        $s = new stdClass();
        $s->course = $generator->create_course();
        $s->context = context_course::instance($s->course->id);
        $s->teacher = $generator->create_user(['firstname' => 'Worker', 'lastname' => 'Teacher']);
        $s->alpha = $generator->create_user(['firstname' => 'Alpha', 'lastname' => 'Author']);
        $s->beta = $generator->create_user(['firstname' => 'Beta', 'lastname' => 'Author']);
        $s->silent = $generator->create_user(['firstname' => 'Silent', 'lastname' => 'Participant']);
        $generator->enrol_user($s->teacher->id, $s->course->id, 'editingteacher');
        foreach ([$s->alpha, $s->beta, $s->silent] as $author) {
            $generator->enrol_user($author->id, $s->course->id, 'student');
        }
        $s->teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $s->forum = $generator->create_module('forum', ['course' => $s->course->id]);
        /** @var \mod_forum_generator $forumgenerator */
        $forumgenerator = $generator->get_plugin_generator('mod_forum');
        $s->discussion = $forumgenerator->create_discussion([
            'course' => $s->course->id, 'forum' => $s->forum->id, 'userid' => $s->alpha->id,
            'name' => 'ALPHA_ROOT_TITLE', 'message' => 'ALPHA_SOURCE', 'messageformat' => FORMAT_PLAIN,
        ]);
        $s->reply = $this->post($s, $s->beta, 'BETA_SOURCE');
        $s->scope = (new scope_builder($s->course->id))->set_analysis_mode($mode)->with_sources(['cm_' . $s->forum->cmid])
            ->filter_by_participants([$s->alpha->id, $s->beta->id, $s->silent->id]);
        /** @var \report_ai_analysis_generator $reportgenerator */
        $reportgenerator = $generator->get_plugin_generator('report_ai_analysis');
        $s->report = $reportgenerator->create_report([
            'courseid' => $s->course->id, 'userid' => $s->teacher->id, 'status' => 'pending',
            'scope_details' => $s->scope->build(), 'runversion' => 1, 'action' => 'create',
            'subjects' => [$s->alpha->id, $s->beta->id, $s->silent->id],
        ]);
        $this->setUser($s->teacher);
        $s->task = $this->task($s->report, (int) $s->teacher->id);
        $s->provider = new request_provider();
        di::set(ai_request_provider::class, $s->provider);
        return $s;
    }

    /**
     * Create a generation- and attempt-aware task without an unrelated queue row to complete manually.
     *
     * @param stdClass $report Persisted report
     * @param int $userid Actual actor
     * @return process_analysis_task Executable task
     */
    protected function task(stdClass $report, int $userid): process_analysis_task {
        $task = new process_analysis_task();
        $task->set_userid($userid);
        $task->set_custom_data(['reportid' => (int) $report->id, 'runversion' => (int) $report->runversion,
            'retry_count' => (int) $report->retry_count, 'contextid' => (int) $report->contextid]);
        return $task;
    }

    /**
     * Create a real reply with its own subject, not an artificial quote of another author's root.
     *
     * @param stdClass $s Scenario
     * @param stdClass $author Author
     * @param string $message Message text
     * @return stdClass Forum post
     */
    protected function post(stdClass $s, stdClass $author, string $message): stdClass {
        /** @var \mod_forum_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        return $generator->create_post([
            'discussion' => $s->discussion->id, 'parent' => $s->discussion->firstpost,
            'userid' => $author->id, 'subject' => 'Own subject', 'message' => $message, 'messageformat' => FORMAT_PLAIN,
        ]);
    }

    /**
     * Update stored selection for a deliberate queued fixture, without mocking scope resolution.
     *
     * @param stdClass $s Scenario
     * @param scope_builder $scope Replacement scope
     */
    protected function scope(stdClass $s, scope_builder $scope): void {
        global $DB;
        $s->scope = $scope;
        $DB->set_field('report_ai_analysis_reports', 'scope_details', $scope->build(), ['id' => $s->report->id]);
    }

    /**
     * Create real block/log data; only purpose presentation avoids dependence on an AI connector configuration.
     *
     * @param stdClass $s Scenario
     * @param stdClass $author Chat author
     * @param string $prompt Prompt marker
     * @param array $overrides Real log field overrides
     * @return stdClass Created log
     */
    protected function chat(stdClass $s, stdClass $author, string $prompt, array $overrides = []): stdClass {
        if (!isset($s->chatcontext)) {
            $block = $this->getDataGenerator()->create_block('ai_chat', ['parentcontextid' => $s->context->id]);
            $s->chatcontext = context_block::instance($block->id);
            foreach (['local/ai_manager:viewprompts', 'local/ai_manager:viewpromptsdates'] as $capability) {
                assign_capability($capability, CAP_ALLOW, $s->teacherrole, $s->chatcontext->id, true);
            }
            $reader = $this->getMockBuilder(ai_log_provider::class)->onlyMethods(['format_purpose_output'])->getMock();
            $reader->method('format_purpose_output')->willReturnCallback(
                static fn(string $purpose, string $content): string => '<p>' . s($content) . '</p>'
            );
            di::set(ai_log_provider::class, $reader);
        }
        /** @var \local_ai_manager_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_ai_manager');
        return $generator->create_request_log_entry(array_merge([
            'userid' => $author->id, 'component' => 'block_ai_chat', 'contextid' => $s->chatcontext->id,
            'coursecontextid' => $s->context->id, 'purpose' => 'chat', 'itemid' => 55, 'timecreated' => 2000,
            'prompttext' => $prompt, 'promptcompletion' => 'Chat response',
            'requestoptions' => '{"conversationcontext":[{"role":"user","content":"SECRET_HISTORY"}]}',
        ], $overrides));
    }

    /**
     * Create an actual manager log for exact-ID cleanup assertions.
     *
     * @param stdClass $s Scenario
     * @param string $prompt Marker
     * @param array $overrides Field overrides
     * @return stdClass Log record
     */
    protected function analysis_log(stdClass $s, string $prompt, array $overrides = []): stdClass {
        /** @var \local_ai_manager_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_ai_manager');
        return $generator->create_request_log_entry(array_merge([
            'userid' => $s->teacher->id, 'contextid' => $s->context->id, 'coursecontextid' => $s->context->id,
            'component' => 'report_ai_analysis', 'purpose' => 'singleprompt', 'itemid' => $s->report->id,
            'prompttext' => $prompt,
        ], $overrides));
    }

    /**
     * Make a real actor permission/account change, preserving the stale global user object deliberately.
     *
     * @param stdClass $s Scenario
     * @param string $change Mutation kind
     */
    protected function revoke_actor(stdClass $s, string $change): void {
        global $DB;

        switch ($change) {
            case 'suspended':
            case 'deleted':
                $DB->set_field('user', $change, 1, ['id' => $s->teacher->id]);
                break;
            case 'unconfirmed':
                $DB->set_field('user', 'confirmed', 0, ['id' => $s->teacher->id]);
                break;
            case 'enrolment':
                $this->suspend_enrolment($s, (int) $s->teacher->id);
                break;
            case 'unenrolled':
                $instance = $DB->get_record('enrol', ['courseid' => $s->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
                enrol_get_plugin('manual')->unenrol_user($instance, $s->teacher->id);
                break;
            case 'course':
                $DB->set_field('course', 'visible', 0, ['id' => $s->course->id]);
                assign_capability('moodle/course:viewhiddencourses', CAP_PROHIBIT, $s->teacherrole, $s->context->id, true);
                rebuild_course_cache($s->course->id, true);
                break;
            default:
                $DB->set_field('report_ai_analysis_reports', 'action', $change, ['id' => $s->report->id]);
                assign_capability('report/ai_analysis:' . $change, CAP_PROHIBIT, $s->teacherrole, $s->context->id, true);
        }
    }

    /**
     * Suspend an actual course enrolment through its plugin API.
     *
     * @param stdClass $s Scenario
     * @param int $userid Enrolled user
     */
    protected function suspend_enrolment(stdClass $s, int $userid): void {
        global $DB;
        $instance = $DB->get_record('enrol', ['courseid' => $s->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);
    }

    /**
     * Reload the persisted report, without retaining a mutable success object from the worker.
     *
     * @param stdClass $s Scenario
     * @return stdClass Report
     */
    protected function report(stdClass $s): stdClass {
        global $DB;
        return $DB->get_record('report_ai_analysis_reports', ['id' => $s->report->id], '*', MUST_EXIST);
    }

    /**
     * Return actual attribution keyed by user ID.
     *
     * @param stdClass $s Scenario
     * @return array<int, stdClass> Subject rows
     */
    protected function subjects(stdClass $s): array {
        global $DB;
        $subjects = [];
        foreach ($DB->get_records('report_ai_analysis_users', ['reportid' => $s->report->id], 'userid') as $subject) {
            $subjects[(int) $subject->userid] = $subject;
        }
        return $subjects;
    }

    /**
     * Find only this report's actual queued tasks, regardless of their future due time.
     *
     * @param stdClass $s Scenario
     * @return process_analysis_task[] Queued tasks
     */
    protected function queued(stdClass $s): array {
        return array_values(array_filter(
            task_manager::get_adhoc_tasks(process_analysis_task::class),
            static fn(process_analysis_task $task): bool => (int) $task->get_custom_data()->reportid === (int) $s->report->id
        ));
    }

    /**
     * Snapshot every report/subject/queue field for no-overwrite assertions, including deleted reports.
     *
     * @param stdClass $s Scenario
     * @return array Persisted state
     */
    protected function snapshot(stdClass $s): array {
        global $DB;
        return [
            'report' => $DB->get_record('report_ai_analysis_reports', ['id' => $s->report->id]),
            'subjects' => $this->subjects($s),
            'tasks' => $DB->get_records('task_adhoc', ['classname' => '\\' . process_analysis_task::class], 'id'),
        ];
    }

    /**
     * Assert the public AI options/context/actor contract and absence of a transaction at transmission.
     *
     * @param stdClass $s Scenario
     * @param array $request Captured request
     */
    protected function assert_request_contract(stdClass $s, array $request): void {
        $this->assertSame('singleprompt', $request['purpose']);
        $this->assertSame('report_ai_analysis', $request['component']);
        $this->assertSame((int) $s->context->id, $request['contextid']);
        $this->assertSame((int) $s->teacher->id, $request['userid']);
        $this->assertSame(['itemid' => (int) $s->report->id], $request['options']);
        $this->assertFalse($request['transaction']);
        $this->assertLessThanOrEqual(1000000, core_text::strlen($request['prompt']));
    }

    /**
     * Check terminal failure without any success/copy residue or surprise retries.
     *
     * @param stdClass $s Scenario
     * @param string $code Expected safe error key
     */
    protected function assert_failed(stdClass $s, string $code): void {
        $report = $this->report($s);
        $this->assertSame('failed', $report->status, (string) $report->error_details);
        $this->assertSame($code, $report->error_code, (string) $report->error_details);
        $this->assertSame(error_info::get_description($code), $report->error_message);
        $this->assertGreaterThan(0, (int) $report->timecompleted);
        $this->assertSame([], $this->queued($s));
        $this->assert_copies_cleared($s);
    }

    /**
     * Check the shared null/zero contract for failed or retried output fields.
     *
     * @param stdClass $s Scenario
     * @param bool $keepresults Whether finished individual results may remain for a retry
     */
    protected function assert_copies_cleared(stdClass $s, bool $keepresults = false): void {
        $report = $this->report($s);
        foreach (['ai_result', 'raw_data'] as $field) {
            $this->assertNull($report->{$field}, $field);
        }
        if (!$keepresults) {
            // Usage of kept results stays with them for the retry.
            $this->assertNull($report->ai_model_name);
            $this->assertNull($report->token_usage);
            $this->assertSame(0, (int) $report->execution_time);
        }
        foreach ($this->subjects($s) as $subject) {
            $this->assertNull($subject->source_data);
            if (!$keepresults) {
                $this->assertNull($subject->ai_result);
            }
        }
    }

    /**
     * Assert an actual atomic retry row with preserved actor/generation and the correct backoff.
     *
     * @param stdClass $s Scenario
     * @param int $count New attempt counter
     * @param int $before Time before execution
     * @param int $after Time after execution
     */
    protected function assert_retry(stdClass $s, int $count, int $before, int $after): void {
        $report = $this->report($s);
        $this->assertSame('pending', $report->status, (string) $report->error_details);
        $this->assertSame($count, (int) $report->retry_count);
        $this->assertNull($report->timecompleted);
        $tasks = $this->queued($s);
        $this->assertCount(1, $tasks);
        $task = $tasks[0];
        $this->assertSame((int) $s->teacher->id, (int) $task->get_userid());
        $this->assertSame((int) $report->runversion, (int) $task->get_custom_data()->runversion);
        $this->assertSame((int) $report->id, (int) $task->get_custom_data()->reportid);
        $this->assertSame($count, (int) $task->get_custom_data()->retry_count);
        $delay = 60 * (2 ** ($count - 1));
        $this->assertGreaterThanOrEqual($before + $delay, (int) $task->get_next_run_time());
        $this->assertLessThanOrEqual($after + $delay, (int) $task->get_next_run_time());
        $this->assertLessThanOrEqual(3, $count);
        // Finished individual results of the same generation are kept for the retry.
        $this->assert_copies_cleared($s, true);
    }

    /**
     * Assert exact response log anonymisation while keeping statistical/context linkage intact.
     *
     * @param stdClass $s Scenario
     * @param bool $anonymized Expected privacy state
     */
    protected function assert_logs(stdClass $s, bool $anonymized): void {
        global $DB;
        $this->assertNotEmpty($s->provider->logids, 'The fixture must create real logs to test cleanup');
        foreach ($s->provider->logids as $id) {
            $log = $DB->get_record('local_ai_manager_request_log', ['id' => $id], '*', MUST_EXIST);
            $this->assertSame('report_ai_analysis', $log->component);
            $this->assertSame((int) $s->context->id, (int) $log->contextid);
            $this->assertSame((int) $s->report->id, (int) $log->itemid);
            $this->assertSame(12, (int) $log->value);
            if ($anonymized) {
                $this->assertNull($log->userid);
                foreach (['prompttext', 'promptcompletion', 'requestoptions'] as $field) {
                    $this->assertSame(data_wiper::ANONYMIZE_STRING, $log->{$field});
                }
            } else {
                $this->assertSame((int) $s->teacher->id, (int) $log->userid);
                $this->assertNotSame(data_wiper::ANONYMIZE_STRING, $log->prompttext);
            }
        }
    }

    /**
     * Verify both lock resources have been released on success, failure and invalidation paths.
     *
     * @param stdClass $s Scenario
     */
    protected function assert_locks_released(stdClass $s): void {
        foreach (
            ['report:' . $s->report->id, 'run:' . $s->report->id . ':' . $s->report->runversion,
                'requests:' . $s->report->id] as $resource
        ) {
            $lock = lock_config::get_lock_factory('report_ai_analysis')->get_lock($resource, 0);
            $this->assertNotFalse($lock, $resource);
            $lock->release();
        }
    }
}
