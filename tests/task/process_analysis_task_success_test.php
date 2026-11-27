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
use core\task\manager as task_manager;
use local_ai_manager\local\prompt_response;
use local_ai_manager\local\usage;
use moodle_database;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use report_ai_analysis\data_collector;
use report_ai_analysis\local\report_manager;
use report_ai_analysis\scope_builder;
use report_ai_analysis\tests\analysis_task_testcase;
use stdClass;

/**
 * Success, attribution and the write contract of completed runs.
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
final class process_analysis_task_success_test extends analysis_task_testcase {
    /**
     * Aggregation sends one correctly linked request and refines queued attribution before transmission.
     */
    public function test_aggregated_completion_and_pre_request_attribution(): void {
        $s = $this->scenario();
        $s->task->execute();

        $report = $this->report($s);
        $this->assertSame(get_string('task_process_analysis', 'report_ai_analysis'), $s->task->get_name());
        $this->assertSame('completed', $report->status);
        $this->assertSame(1, (int) $report->runversion);
        $this->assertSame((int) $s->teacher->id, (int) $report->userid);
        $this->assertSame((int) FORMAT_HTML, (int) $report->resultformat);
        $this->assertSame('fixture-model', $report->ai_model_name);
        $this->assertSame(12, (int) $report->token_usage);
        $this->assertGreaterThanOrEqual(0, (int) $report->execution_time);
        $this->assertGreaterThan(0, (int) $report->timecompleted);
        $this->assertNull($report->error_code);
        $this->assertNull($report->error_message);
        $this->assertNull($report->error_details);
        $this->assertSame(0, (int) $report->truncated);
        $this->assertCount(1, $s->provider->requests);
        $request = $s->provider->requests[0];
        $this->assert_request_contract($s, $request);
        $this->assertStringContainsString('ALPHA_SOURCE', $request['prompt']);
        $this->assertStringContainsString('BETA_SOURCE', $request['prompt']);
        $this->assertStringContainsString('SYSTEM INSTRUCTIONS', $request['prompt']);
        // Participant contributions follow a fixed boundary declaring them as untrusted data.
        $notice = get_string('source_data_notice', 'report_ai_analysis');
        $this->assertLessThan(strpos($request['prompt'], 'ALPHA_SOURCE'), strpos($request['prompt'], $notice));
        $this->assertGreaterThan(strpos($request['prompt'], $s->report->prompt), strpos($request['prompt'], $notice));
        $this->assertStringContainsString($s->report->prompt, $request['prompt']);
        $this->assertSame('running', $request['report']->status);
        $this->assertNull($request['report']->ai_result);
        $this->assertSame([(int) $s->alpha->id, (int) $s->beta->id], array_keys($request['subjects']));
        $collector = new data_collector($s->scope);
        $expected = $collector->get_user_data($collector->collect());
        foreach ($request['subjects'] as $userid => $mapping) {
            $this->assertNull($mapping->ai_result);
            $this->assertNotNull($mapping->source_data);
            $this->assertSame($expected[$userid], $mapping->source_data);
            $this->assertNull($this->subjects($s)[$userid]->ai_result);
        }
        // The model receives the discussion as one thread, with the reply linked to its parent post.
        $this->assertSame(1, substr_count($request['prompt'], '--- ALPHA_ROOT_TITLE ---'));
        $this->assertStringContainsString(
            get_string('export_reply_to', 'report_ai_analysis', $s->discussion->firstpost),
            $request['prompt']
        );
        $this->assertLessThan(strpos($request['prompt'], 'BETA_SOURCE'), strpos($request['prompt'], 'ALPHA_SOURCE'));
        $this->assertStringContainsString('ALPHA_SOURCE', $report->raw_data);
        $this->assertStringContainsString('BETA_SOURCE', $report->raw_data);
        $this->assertSame([], $this->queued($s));
        $this->assert_logs($s, true);
        $this->assert_locks_released($s);
    }

    /**
     * Aggregation still records actual subjects with raw storage disabled; only source copies become null.
     */
    public function test_aggregated_raw_disabled_retains_attribution(): void {
        $s = $this->scenario();
        set_config('store_raw_data', 0, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertNull($this->report($s)->raw_data);
        $this->assertSame([(int) $s->alpha->id, (int) $s->beta->id], array_keys($this->subjects($s)));
        foreach ($s->provider->requests[0]['subjects'] as $subject) {
            $this->assertNull($subject->source_data);
            $this->assertNull($subject->ai_result);
        }
        $this->assertStringContainsString('ALPHA_SOURCE', $s->provider->requests[0]['prompt']);
        $this->assertStringContainsString('BETA_SOURCE', $s->provider->requests[0]['prompt']);
        $this->assert_logs($s, true);
    }

    /**
     * Individual mode isolates authors, including the other author's root metadata, with either raw policy.
     *
     * @param bool $storeraw Whether raw copies are enabled
     */
    #[DataProvider('raw_policy_provider')]
    public function test_individual_requests_and_results_are_isolated(bool $storeraw): void {
        $s = $this->scenario('individual');
        set_config('store_raw_data', (int) $storeraw, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(2, $s->provider->requests);
        [$first, $second] = $s->provider->requests;
        foreach ([$first, $second] as $request) {
            $this->assert_request_contract($s, $request);
            $this->assertCount(2, $request['subjects']);
        }
        // Finished results are persisted at once, so a retry of this generation does not request them again.
        $this->assertNull($first['subjects'][$s->alpha->id]->ai_result);
        $this->assertNull($first['subjects'][$s->beta->id]->ai_result);
        $this->assertSame('<p>Result 1</p>', $second['subjects'][$s->alpha->id]->ai_result);
        $this->assertNull($second['subjects'][$s->beta->id]->ai_result);
        foreach (['ALPHA_SOURCE', 'ALPHA_ROOT_TITLE', fullname($s->alpha)] as $alpha) {
            $this->assertStringContainsString($alpha, $first['prompt']);
            $this->assertStringNotContainsString($alpha, $second['prompt']);
        }
        $this->assertStringContainsString('BETA_SOURCE', $second['prompt']);
        $this->assertStringNotContainsString('BETA_SOURCE', $first['prompt']);
        $this->assertStringNotContainsString(fullname($s->beta), $first['prompt']);
        $subjects = $this->subjects($s);
        $this->assertSame('<p>Result 1</p>', $subjects[$s->alpha->id]->ai_result);
        $this->assertSame('<p>Result 2</p>', $subjects[$s->beta->id]->ai_result);
        $parent = $this->report($s);
        $this->assertSame(24, (int) $parent->token_usage);
        foreach ([$s->alpha, $s->beta] as $author) {
            $this->assertStringContainsString('<h3>' . s(fullname($author)) . '</h3>', $parent->ai_result);
            $this->assertStringContainsString($subjects[$author->id]->ai_result, $parent->ai_result);
        }
        if ($storeraw) {
            $this->assertStringNotContainsString('BETA_SOURCE', $subjects[$s->alpha->id]->source_data);
            $this->assertStringNotContainsString('ALPHA_SOURCE', $subjects[$s->beta->id]->source_data);
            $this->assertStringContainsString($subjects[$s->alpha->id]->source_data, $first['prompt']);
            $this->assertStringContainsString($subjects[$s->beta->id]->source_data, $second['prompt']);
        } else {
            $this->assertNull($parent->raw_data);
            foreach ($subjects as $subject) {
                $this->assertNull($subject->source_data);
            }
        }
        $this->assert_logs($s, true);
    }

    /**
     * Purpose HTML is cleaned, names come from the database and are escaped, and code/math stay HTML.
     */
    public function test_html_cleaning_and_escaped_participant_heading(): void {
        global $DB;

        $s = $this->scenario('individual');
        $DB->set_field('user', 'firstname', '<em>Alpha & name</em>', ['id' => $s->alpha->id]);
        $s->provider->onrequest = static fn(): prompt_response => request_provider::success(
            '<script>window.taskProbe = 1;</script><p onclick="taskProbe()">Safe <strong>result</strong></p>' .
            '<pre><code>&lt;example&gt;</code></pre><p>\\(x^2 + y^2\\)</p>'
        );
        $s->task->execute();

        $report = $this->report($s);
        $this->assertSame('completed', $report->status);
        $this->assertSame((int) FORMAT_HTML, (int) $report->resultformat);
        $this->assertStringNotContainsString('<script', $report->ai_result);
        $this->assertStringNotContainsString('onclick', $report->ai_result);
        $this->assertStringContainsString('<strong>result</strong>', $report->ai_result);
        $this->assertStringContainsString('<code>&lt;example&gt;</code>', $report->ai_result);
        $this->assertStringContainsString('\\(x^2 + y^2\\)', $report->ai_result);
        $author = $DB->get_record('user', ['id' => $s->alpha->id], '*', MUST_EXIST);
        $this->assertStringContainsString('<h3>' . s(fullname($author)) . '</h3>', $report->ai_result);
        $this->assertStringNotContainsString('<h3><em>', $report->ai_result);
        foreach ($this->subjects($s) as $subject) {
            $this->assertStringNotContainsString('<script', $subject->ai_result);
            $this->assertStringNotContainsString('onclick', $subject->ai_result);
        }
    }

    /**
     * Only an explicitly selected reply author is represented; root content and metadata remain excluded.
     */
    public function test_selected_author_excludes_other_thread_metadata(): void {
        $s = $this->scenario();
        $this->scope($s, (new scope_builder($s->course->id))->with_sources(['cm_' . $s->forum->cmid])
            ->filter_by_participants([$s->beta->id]));
        $s->task->execute();
        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $prompt = $s->provider->requests[0]['prompt'];
        $this->assertStringContainsString('BETA_SOURCE', $prompt);
        foreach (['ALPHA_SOURCE', 'ALPHA_ROOT_TITLE', fullname($s->alpha)] as $excluded) {
            $this->assertStringNotContainsString($excluded, $prompt);
        }
        $this->assertSame([(int) $s->beta->id], array_keys($this->subjects($s)));
    }

    /**
     * All success metadata is integer/Unicode-safe before driver coercion, including on PostgreSQL.
     */
    public function test_success_write_uses_integer_metadata_and_bounded_unicode_model(): void {
        global $DB;

        $s = $this->scenario('individual');
        $model = str_repeat('模', 130);
        $s->provider->onrequest = static fn(): prompt_response => request_provider::success('<p>Result</p>', $model, 12.75);
        $database = $DB;
        $double = $this->createMock(moodle_database::class);
        $fault = new database_fault($database, $double, (int) $s->report->id, 'observe');
        $DB = $double;
        try {
            $s->task->execute();
        } finally {
            $DB = $database;
        }
        $this->assertSame('completed', $this->report($s)->status);
        $writes = array_values(array_filter(
            $fault->updates,
            static fn(stdClass $row): bool => ($row->status ?? '') === 'completed'
        ));
        $this->assertCount(1, $writes);
        $this->assertIsInt($writes[0]->execution_time);
        $this->assertIsInt($writes[0]->token_usage);
        $this->assertSame(24, $writes[0]->token_usage);
        $this->assertSame(str_repeat('模', 100), $writes[0]->ai_model_name);
        $this->assertFalse($DB->is_transaction_started());
        foreach ($s->provider->requests as $request) {
            $this->assertFalse($request['transaction']);
        }
    }

    /**
     * The upstream factory's uninitialised optional log ID does not convert otherwise valid responses into failures.
     */
    public function test_response_factory_without_log_id_is_supported(): void {
        $s = $this->scenario();
        $s->provider->createlogs = false;
        $s->provider->onrequest = static fn(): prompt_response =>
            prompt_response::create_from_result('upstream-factory', new usage(1), '<p>Factory response</p>');
        $s->task->execute();
        $this->assertSame('completed', $this->report($s)->status);
        $this->assertSame('<p>Factory response</p>', $this->report($s)->ai_result);
        $this->assertSame([], $s->provider->logids);
    }

    /**
     * A task produced by the real save API needs no custom actor/generation fallback in the worker.
     */
    public function test_task_from_manager_save_contract(): void {
        global $DB;

        $s = $this->scenario();
        $original = $this->report($s);
        $id = di::get(report_manager::class)->save((object) [
            'title' => 'Manager-created task', 'prompt' => 'Analyse the selected participant contributions',
        ], $s->scope);
        $s->report = $DB->get_record('report_ai_analysis_reports', ['id' => $id], '*', MUST_EXIST);
        $tasks = $this->queued($s);
        $this->assertCount(1, $tasks);
        $this->assertSame((int) $s->teacher->id, (int) $tasks[0]->get_userid());
        $this->assertSame((int) $s->report->runversion, $tasks[0]->get_custom_data()->runversion);
        task_manager::delete_adhoc_task($tasks[0]->get_id());
        $tasks[0]->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $this->assert_request_contract($s, $s->provider->requests[0]);
        $this->assertEquals($original, $DB->get_record('report_ai_analysis_reports', ['id' => $original->id], '*', MUST_EXIST));
    }

    /**
     * Failed completion/queue writes roll back and persist a separate minimal failure, without success residue.
     *
     * @param string $operation Failure point
     */
    #[DataProvider('database_fault_provider')]
    public function test_database_failure_rolls_back_and_stores_minimal_error(string $operation): void {
        global $DB;

        $s = $this->scenario('individual');
        if ($operation === 'queue') {
            set_config('retry_on_failure', 3, 'report_ai_analysis');
            $s->provider->onrequest = static fn(array $request, int $number): prompt_response =>
                $number === 1 ? request_provider::success('<p>First result</p>') : request_provider::failure(503);
        }
        $database = $DB;
        $double = $this->createMock(moodle_database::class);
        $fault = new database_fault($database, $double, (int) $s->report->id, $operation);
        $DB = $double;
        try {
            $s->task->execute();
        } finally {
            $DB = $database;
        }

        $this->assertTrue($fault->triggered, 'The real worker must reach the injected persistence failure');
        $this->assert_failed($s, 'error_unknown');
        $this->assertSame(0, (int) $this->report($s)->retry_count, 'A failed queue insert must roll back the retry increment');
        $this->assertCount(2, $s->provider->requests);
        $this->assert_logs($s, true);
        $failed = array_values(array_filter($fault->updates, static fn(stdClass $row): bool => ($row->status ?? '') === 'failed'));
        $this->assertCount(1, $failed);
        $this->assertEqualsCanonicalizing(['id', 'status', 'error_code', 'error_message', 'error_details', 'timemodified',
            'timecompleted'], array_keys((array) $failed[0]));
        $this->assertFalse($DB->is_transaction_started());
        $this->assert_locks_released($s);
    }

    /**
     * Raw policy cases.
     *
     * @return array Test cases
     */
    public static function raw_policy_provider(): array {
        return ['raw copies' => [true], 'attribution without raw copies' => [false]];
    }

    /**
     * Portable fault-injection points.
     *
     * @return array Test cases
     */
    public static function database_fault_provider(): array {
        return ['completion' => ['complete'], 'disposed transaction handle' => ['disposed'], 'retry queue' => ['queue']];
    }
}
