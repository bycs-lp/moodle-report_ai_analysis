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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use report_ai_analysis\error_info;
use report_ai_analysis\exception\retryable_exception;
use report_ai_analysis\local\ai_request_provider;
use report_ai_analysis\tests\analysis_task_testcase;
use stdClass;

/**
 * Failure classification and the bounded retry lifecycle.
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
final class process_analysis_task_failure_test extends analysis_task_testcase {
    /**
     * Only explicit HTTP-like transient codes retry; consent and other failures remain visible and terminal.
     *
     * @param int $code HTTP-like code
     * @param string $expected Expected local error key
     * @param bool $retry Whether one retry should be queued
     * @param string $kind Exact message variant
     */
    #[DataProvider('response_failure_provider')]
    public function test_response_failure_classification(int $code, string $expected, bool $retry, string $kind): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 2, 'report_ai_analysis');
        $message = match ($kind) {
            'terms' => get_string('error_http403notconfirmed', 'local_ai_manager'),
            'purpose' => get_string('error_purposenotconfigured', 'local_ai_manager',
                get_string('pluginname', 'aipurpose_singleprompt')),
            default => 'timeout connection rate limit temporarily unavailable: not a typed retry reason',
        };
        $s->provider->onrequest = static fn(): prompt_response => request_provider::failure($code, $message);
        $before = time();
        $s->task->execute();
        $after = time();

        $this->assertCount(1, $s->provider->requests);
        $report = $this->report($s);
        $this->assertSame($expected, $report->error_code);
        $this->assertSame(error_info::get_description($expected), $report->error_message);
        $this->assertStringContainsString('Private connector diagnostics', $report->error_details);
        $this->assertStringNotContainsString('Private connector diagnostics', $report->error_message);
        if ($retry) {
            $this->assert_retry($s, 1, $before, $after);
        } else {
            $this->assert_failed($s, $expected);
        }
    }

    /**
     * Whitespace and markup-only success bodies are failures, not completed reports or retries.
     *
     * @param string $content Empty purpose response
     */
    #[DataProvider('empty_response_provider')]
    public function test_empty_response_is_not_success(string $content): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onrequest = static fn(): prompt_response => request_provider::success($content);
        $s->task->execute();

        $this->assert_failed($s, 'error_empty_response');
        $this->assertCount(1, $s->provider->requests);
        $this->assert_logs($s, true);
    }

    /**
     * Arbitrary exception text never enables retries; exact typed configuration failures retain their code.
     *
     * @param string $kind Exception variant
     * @param string $expected Expected localised code
     */
    #[DataProvider('exception_provider')]
    public function test_exception_classification_does_not_parse_messages(string $kind, string $expected): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onrequest = static function () use ($kind): prompt_response {
            throw match ($kind) {
                'purpose' => new \moodle_exception('error_noaitoolassignedforpurpose', 'local_ai_manager', '', 'singleprompt'),
                'terms' => new \moodle_exception('error_terms_not_accepted', 'report_ai_analysis'),
                'source' => new \moodle_exception('error_source_failed', 'report_ai_analysis', '', null, 'timeout connection'),
                'coding' => new \coding_exception('timeout connection rate limit too long'),
                'untyped transient code' => new \moodle_exception('error_api_timeout', 'report_ai_analysis'),
                default => new \RuntimeException('timeout connection rate limit temporarily unavailable too long'),
            };
        };
        $s->task->execute();

        $this->assert_failed($s, $expected);
        $this->assertCount(1, $s->provider->requests);
    }

    /**
     * Explicit typed connector exceptions can retry without a response body or any text heuristics.
     *
     * @param string $code Typed transient failure
     */
    #[DataProvider('typed_retry_provider')]
    public function test_typed_connector_exception_can_retry(string $code): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 1, 'report_ai_analysis');
        $s->provider->onrequest = static function () use ($code): prompt_response {
            throw new retryable_exception($code);
        };
        $before = time();
        $s->task->execute();
        $this->assert_retry($s, 1, $before, time());
        $this->assertSame($code, $this->report($s)->error_code);
    }

    /**
     * Retry counts respect both configuration and the hard maximum, with exponential delays.
     *
     * @param int $configured Configured retry count
     * @param int $attempt Current attempt counter
     * @param bool $retry Expected retry decision
     */
    #[DataProvider('retry_limit_provider')]
    public function test_retry_limits(int $configured, int $attempt, bool $retry): void {
        global $DB;

        $s = $this->scenario();
        set_config('retry_on_failure', $configured, 'report_ai_analysis');
        $DB->set_field('report_ai_analysis_reports', 'retry_count', $attempt, ['id' => $s->report->id]);
        $s->report->retry_count = $attempt;
        $s->task = $this->task($s->report, (int) $s->teacher->id);
        $s->provider->onrequest = static fn(): prompt_response => request_provider::failure(408);
        $before = time();
        $s->task->execute();
        $after = time();

        $this->assertCount(1, $s->provider->requests);
        if ($retry) {
            $this->assert_retry($s, $attempt + 1, $before, $after);
        } else {
            $this->assert_failed($s, 'error_api_timeout');
            $this->assertSame($attempt, (int) $this->report($s)->retry_count);
        }
        $this->assert_locks_released($s);
    }

    /**
     * A complete failure sequence makes at most four requests; duplicate old attempts cannot bypass backoff.
     */
    public function test_full_retry_sequence_and_duplicate_old_attempt(): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 100, 'report_ai_analysis');
        $s->provider->onrequest = static fn(): prompt_response => request_provider::failure(503);
        $current = $s->task;
        for ($attempt = 0; $attempt <= 3; $attempt++) {
            $before = time();
            $current->execute();
            $this->assertCount($attempt + 1, $s->provider->requests);
            if ($attempt < 3) {
                $this->assert_retry($s, $attempt + 1, $before, time());
                $snapshot = (array) $this->report($s);
                $s->task->execute();
                $this->assertSame($snapshot, (array) $this->report($s));
                $this->assertCount($attempt + 1, $s->provider->requests);
                $current = $this->queued($s)[0];
                task_manager::delete_adhoc_task($current->get_id());
            }
        }
        $this->assert_failed($s, 'error_api_connection_error');
        $this->assertSame(3, (int) $this->report($s)->retry_count);
        foreach ($s->provider->requests as $request) {
            $this->assert_request_contract($s, $request);
        }
    }

    /**
     * A transient failure keeps finished individual results, so the retry only requests the missing author.
     */
    public function test_partial_individual_failure_keeps_finished_results(): void {
        $s = $this->scenario('individual');
        set_config('retry_on_failure', 1, 'report_ai_analysis');
        $s->provider->onrequest = static fn(array $request, int $number): prompt_response =>
            $number === 1 ? request_provider::success('<p>PARTIAL RESULT</p>') : request_provider::failure(503);
        $before = time();
        $s->task->execute();

        $this->assert_retry($s, 1, $before, time());
        $this->assertCount(2, $s->provider->requests);
        $this->assertSame([2], $s->provider->quotachecks);
        $kept = array_filter($this->subjects($s), static fn(stdClass $subject): bool => $subject->ai_result !== null);
        $this->assertCount(1, $kept);
        $this->assertStringContainsString('PARTIAL RESULT', reset($kept)->ai_result);
        $this->assertSame(12, (int) $this->report($s)->token_usage);
        $this->assertSame('fixture-model', $this->report($s)->ai_model_name);
        $this->assert_logs($s, true);
        $next = $this->queued($s)[0];
        task_manager::delete_adhoc_task($next->get_id());
        $fresh = new request_provider();
        di::set(ai_request_provider::class, $fresh);
        $next->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $fresh->requests);
        $this->assertSame([1], $fresh->quotachecks);
        $this->assertSame(1, (int) $this->report($s)->runversion);
        $this->assertSame(1, (int) $this->report($s)->retry_count);
        $this->assertStringContainsString('PARTIAL RESULT', $this->report($s)->ai_result);
        $this->assertStringContainsString('Result 1', $this->report($s)->ai_result);
        // Usage covers the kept result of the first attempt and the new one.
        $this->assertSame(24, (int) $this->report($s)->token_usage);
        $this->assertSame('fixture-model', $this->report($s)->ai_model_name);
        $this->assertNull($this->report($s)->error_code);
        foreach ($this->subjects($s) as $subject) {
            $this->assertNotNull($subject->ai_result);
        }
    }

    /**
     * Individual runs check the quota for all requests and the participant limit before sending anything.
     */
    public function test_individual_quota_and_participant_limit_before_transmission(): void {
        $s = $this->scenario('individual');
        $s->provider->onquota = static function (int $contextid, int $requests): void {
            throw new \moodle_exception('error_limitreached', 'local_ai_manager');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_rate_limit');
        $this->assertSame([2], $s->provider->quotachecks);
        $this->assertSame([], $s->provider->requests);

        $s = $this->scenario('individual');
        set_config('max_individual_subjects', 1, 'report_ai_analysis');
        $s->task->execute();

        $this->assert_failed($s, 'error_too_many_subjects');
        $this->assertSame([], $s->provider->requests);
        unset_config('max_individual_subjects', 'report_ai_analysis');
    }

    /**
     * A transient exception after actor withdrawal is terminal and wipes prior successful response logs.
     */
    public function test_transient_exception_after_withdrawal_does_not_retry(): void {
        $s = $this->scenario('individual');
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onrequest = function (array $request, int $number) use ($s): prompt_response {
            if ($number === 2) {
                $this->suspend_enrolment($s, (int) $s->teacher->id);
                throw new retryable_exception('error_api_timeout');
            }
            return request_provider::success('<p>First result</p>');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_access_revoked');
        $this->assertCount(2, $s->provider->requests);
        $this->assertCount(1, $s->provider->logids);
        $this->assert_logs($s, true);
    }

    /**
     * A persisted manager quota produces rate-limit feedback without transient connector retries.
     */
    public function test_known_manager_quota_is_not_retried(): void {
        $s = $this->scenario();
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onavailable = static function (): void {
            throw new \moodle_exception('error_limitreached', 'local_ai_manager');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_rate_limit');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * HTTP-like response classification cases.
     *
     * @return array Test cases
     */
    public static function response_failure_provider(): array {
        return [
            'terms' => [403, 'error_terms_not_accepted', false, 'terms'],
            'missing purpose' => [403, 'error_purposenotconfigured', false, 'purpose'],
            'different forbidden' => [403, 'error_ai_request', false, 'other'],
            'request timeout' => [408, 'error_api_timeout', true, 'other'],
            'gateway timeout' => [504, 'error_api_timeout', true, 'other'],
            'quota or rate limit' => [429, 'error_rate_limit', true, 'other'],
            'bad gateway' => [502, 'error_api_connection_error', true, 'other'],
            'unavailable' => [503, 'error_api_connection_error', true, 'other'],
            'bad request with timeout text' => [400, 'error_ai_request', false, 'other'],
            'unclassified server error' => [500, 'error_ai_request', false, 'other'],
            'not the success code' => [201, 'error_ai_request', false, 'other'],
        ];
    }

    /**
     * Empty bodies, including Unicode/HTML whitespace and content removed by cleaning.
     *
     * @return array Test cases
     */
    public static function empty_response_provider(): array {
        return [
            'empty' => [''],
            'whitespace' => [" \n\t "],
            'markup' => ['<p><br></p><!-- No result -->'],
            'entities' => ['<p>&nbsp;&#160;&#x200b;</p>'],
            'removed script' => ['<script>window.taskProbe = 1;</script>'],
        ];
    }

    /**
     * Typed and untyped exception cases, defined without instantiating Moodle objects in the data provider.
     *
     * @return array Test cases
     */
    public static function exception_provider(): array {
        return [
            'untyped message' => ['runtime', 'error_unknown'],
            'coding exception' => ['coding', 'error_unknown'],
            'purpose unavailable' => ['purpose', 'error_purposenotconfigured'],
            'consent' => ['terms', 'error_terms_not_accepted'],
            'source timeout is not a connector timeout' => ['source', 'error_source_failed'],
            'only the typed exception is transient' => ['untyped transient code', 'error_api_timeout'],
        ];
    }

    /**
     * The explicit retry allowlist.
     *
     * @return array Test cases
     */
    public static function typed_retry_provider(): array {
        return [
            'timeout' => ['error_api_timeout'],
            'connection' => ['error_api_connection_error'],
            'rate' => ['error_rate_limit'],
        ];
    }

    /**
     * Retry configuration boundaries and all three backoff steps.
     *
     * @return array Test cases
     */
    public static function retry_limit_provider(): array {
        return [
            'negative disables' => [-5, 0, false],
            'zero disables' => [0, 0, false],
            'first retry' => [1, 0, true],
            'configured one exhausted' => [1, 1, false],
            'second retry' => [2, 1, true],
            'third retry' => [3, 2, true],
            'oversized configuration clamps' => [999, 2, true],
            'hard limit exhausted' => [999, 3, false],
        ];
    }
}
