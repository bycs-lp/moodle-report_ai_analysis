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

use context_module;
use core_text;
use local_ai_manager\local\prompt_response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use report_ai_analysis\data_collector;
use report_ai_analysis\scope_builder;
use report_ai_analysis\tests\analysis_task_testcase;

/**
 * Snapshot revalidation and the prompt and raw data budgets.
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
final class process_analysis_task_snapshot_test extends analysis_task_testcase {
    /**
     * A changed actual forum snapshot invalidates earlier individual responses, even for automatic sources.
     *
     * A change limited to an already analysed author no longer stops the next author's request, which is
     * validated on its own payload; the final check over the whole payload still fails the report.
     *
     * @param string $change Source mutation during the second response
     * @param bool $automatic Whether sources were automatically discovered
     */
    #[DataProvider('forum_withdrawal_provider')]
    public function test_forum_snapshot_withdrawal_discards_all_results(string $change, bool $automatic): void {
        global $DB;

        $s = $this->scenario('individual');
        $this->post($s, $s->silent, 'THIRD_AUTHOR_SOURCE');
        if ($automatic) {
            $this->scope($s, (new scope_builder($s->course->id))->set_analysis_mode('individual'));
        }
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onrequest = function (array $request, int $number) use ($s, $change, $DB): prompt_response {
            if ($number === 2) {
                $modulecontext = context_module::instance($s->forum->cmid);
                switch ($change) {
                    case 'forum permission':
                        assign_capability('mod/forum:viewdiscussion', CAP_PROHIBIT, $s->teacherrole, $modulecontext->id, true);
                        break;
                    case 'hidden module':
                        assign_capability(
                            'moodle/course:viewhiddenactivities',
                            CAP_PROHIBIT,
                            $s->teacherrole,
                            $modulecontext->id,
                            true
                        );
                        set_coursemodule_visible($s->forum->cmid, 0);
                        break;
                    case 'private old post':
                        $DB->set_field('forum_posts', 'privatereplyto', $s->beta->id, ['id' => $s->discussion->firstpost]);
                        assign_capability('mod/forum:readprivatereplies', CAP_PROHIBIT, $s->teacherrole, $modulecontext->id, true);
                        break;
                    case 'deleted old post':
                        $DB->set_field('forum_posts', 'deleted', 1, ['id' => $s->discussion->firstpost]);
                        break;
                    case 'edited old post':
                        $DB->set_field('forum_posts', 'message', 'REDACTED_OLD_POST', ['id' => $s->discussion->firstpost]);
                        break;
                    case 'suspended author':
                        $DB->set_field('user', 'suspended', 1, ['id' => $s->alpha->id]);
                        break;
                    case 'author enrolment':
                        $this->suspend_enrolment($s, (int) $s->alpha->id);
                        break;
                    case 'moved discussion':
                        $other = $this->getDataGenerator()->create_module('forum', ['course' => $s->course->id]);
                        $DB->set_field('forum_discussions', 'forum', $other->id, ['id' => $s->discussion->id]);
                        break;
                }
            }
            return request_provider::success('<p>Response ' . $number . '</p>');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_source_forbidden');
        // Each request revalidates only its own author; the final check still discards every result.
        $affectsnextauthor = in_array($change, ['forum permission', 'hidden module', 'moved discussion'], true);
        $this->assertCount($affectsnextauthor ? 2 : 3, $s->provider->requests);
        $this->assertNull($this->report($s)->ai_result);
        $this->assert_logs($s, true);
        $this->assert_locks_released($s);
    }

    /**
     * Actual chat blocks, prompt/date permissions and request entries are revalidated after transmission.
     *
     * @param string $change Chat mutation
     * @param bool $automatic Whether sources were discovered automatically
     */
    #[DataProvider('chat_withdrawal_provider')]
    public function test_chat_snapshot_withdrawal(string $change, bool $automatic): void {
        global $DB;

        $s = $this->scenario();
        $entry = $this->chat($s, $s->alpha, 'CHAT_SNAPSHOT');
        $scope = (new scope_builder($s->course->id))->filter_by_participants([$s->alpha->id]);
        if (!$automatic) {
            $scope->with_sources(['block_' . $s->chatcontext->id]);
        }
        $this->scope($s, $scope);
        $s->provider->onrequest = static function () use ($s, $entry, $change, $DB): prompt_response {
            if (str_contains($change, ':')) {
                assign_capability($change, CAP_PROHIBIT, $s->teacherrole, $s->chatcontext->id, true);
            } else if ($change === 'delete request') {
                $DB->set_field('local_ai_manager_request_log', 'deleted', 1, ['id' => $entry->id]);
            } else if ($change === 'edit request') {
                $DB->set_field('local_ai_manager_request_log', 'prompttext', 'REDACTED_CHAT', ['id' => $entry->id]);
            } else {
                $DB->insert_record('block_positions', (object) [
                    'blockinstanceid' => $s->chatcontext->instanceid, 'contextid' => $s->context->id,
                    'pagetype' => 'course-view-topics', 'subpage' => '', 'visible' => 0, 'region' => 'side-pre', 'weight' => 0,
                ]);
            }
            return request_provider::success('<p>Late chat analysis</p>');
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_source_forbidden');
        $this->assertCount(1, $s->provider->requests);
        $this->assert_logs($s, true);
    }

    /**
     * Additional allowed posts must neither invalidate the captured IDs nor enter later requests.
     */
    public function test_new_forum_posts_do_not_invalidate_the_snapshot(): void {
        $s = $this->scenario('individual');
        set_config('max_records_per_analysis', 2, 'report_ai_analysis');
        $s->provider->onrequest = function (array $request, int $number) use ($s): prompt_response {
            if ($number === 1) {
                $this->post($s, $s->alpha, 'NEW_ALLOWED_POST');
                $this->post($s, $s->silent, 'NEW_ALLOWED_AUTHOR');
            }
            return request_provider::success('<p>Unchanged snapshot result</p>');
        };
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(2, $s->provider->requests);
        foreach ($s->provider->requests as $request) {
            $this->assertStringNotContainsString('NEW_ALLOWED_', $request['prompt']);
        }
        $this->assertSame([(int) $s->alpha->id, (int) $s->beta->id], array_keys($this->subjects($s)));
        $this->assert_logs($s, true);
    }

    /**
     * New chat entries may displace the collection window, but cannot revoke captured request access.
     */
    public function test_new_chat_entries_do_not_invalidate_the_snapshot(): void {
        $s = $this->scenario();
        $this->chat($s, $s->alpha, 'CAPTURED_CHAT');
        $this->scope($s, (new scope_builder($s->course->id))->with_sources(['block_' . $s->chatcontext->id])
            ->filter_by_participants([$s->alpha->id]));
        set_config('max_records_per_analysis', 1, 'report_ai_analysis');
        $s->provider->onrequest = function () use ($s): prompt_response {
            $this->chat($s, $s->alpha, 'NEW_CHAT_ONE');
            $this->chat($s, $s->alpha, 'NEW_CHAT_TWO');
            return request_provider::success('<p>Captured chat result</p>');
        };
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $this->assertStringContainsString('CAPTURED_CHAT', $s->provider->requests[0]['prompt']);
        $this->assertStringNotContainsString('NEW_CHAT_', $s->provider->requests[0]['prompt']);
        $this->assert_logs($s, true);
    }

    /**
     * A forum post and a chat request/response pair share one global record budget, without a user multiplier.
     */
    public function test_global_record_budget_across_real_sources(): void {
        $s = $this->scenario();
        $this->chat($s, $s->beta, 'CHAT_BUDGET_ENTRY', ['promptcompletion' => 'CHAT_BUDGET_COMPLETION']);
        $this->scope($s, (new scope_builder($s->course->id))
            ->with_sources(['cm_' . $s->forum->cmid, 'block_' . $s->chatcontext->id]));
        set_config('max_records_per_analysis', 2, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertSame(1, (int) $this->report($s)->truncated);
        $this->assertCount(1, $s->provider->requests);
        $prompt = $s->provider->requests[0]['prompt'];
        foreach (['ALPHA_SOURCE', 'CHAT_BUDGET_ENTRY', 'CHAT_BUDGET_COMPLETION'] as $included) {
            $this->assertSame(1, substr_count($prompt, $included));
        }
        $this->assertStringNotContainsString('BETA_SOURCE', $prompt);
        $this->assertSame([(int) $s->alpha->id, (int) $s->beta->id], array_keys($this->subjects($s)));
    }

    /**
     * Unicode final bounds include all instructions; source mappings contain only text actually included.
     *
     * @param string $mode Analysis mode
     */
    #[DataProvider('mode_provider')]
    public function test_complete_unicode_prompt_bound(string $mode): void {
        global $DB;

        $s = $this->scenario($mode);
        $DB->set_field('forum_posts', 'message', str_repeat('甲', 2000), ['id' => $s->discussion->firstpost]);
        $DB->set_field('forum_posts', 'message', str_repeat('乙', 2000), ['id' => $s->reply->id]);
        $this->post($s, $s->silent, str_repeat('丙', 2000));
        $system = str_repeat('界', 1000000 - 1000 - core_text::strlen($s->report->prompt) - 4);
        set_config('system_prompt', $system, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertSame(1, (int) $this->report($s)->truncated);
        $this->assertCount($mode === 'individual' ? 3 : 1, $s->provider->requests);
        foreach ($s->provider->requests as $request) {
            $this->assertSame(1000000, core_text::strlen($request['prompt']));
            $this->assertGreaterThan(1000000, strlen($request['prompt']));
            $this->assertStringStartsWith($system . "\n\n" . $s->report->prompt . "\n\n", $request['prompt']);
            $this->assertStringEndsWith("\n" . get_string('export_truncated', 'report_ai_analysis'), $request['prompt']);
            $this->assertNotFalse(json_encode($request['prompt'], JSON_THROW_ON_ERROR));
        }
        $subjects = $this->subjects($s);
        // A single thread which alone exceeds the budget is cut; all its authors stay attributed.
        $this->assertCount(3, $subjects);
        $texts = array_column($s->provider->requests, 'prompt');
        foreach ($subjects as $subject) {
            $this->assertNotNull($subject->source_data);
            if ($mode === 'individual') {
                $this->assertTrue((bool) array_filter(
                    $texts,
                    static fn(string $prompt): bool => str_contains($prompt, $subject->source_data)
                ));
            }
        }
    }

    /**
     * A prefix which leaves no safe room for source text fails before collection or transmission.
     */
    public function test_oversized_instruction_prefix_fails_without_transmission(): void {
        $s = $this->scenario();
        set_config('system_prompt', str_repeat('界', 1000000), 'report_ai_analysis');
        $s->task->execute();
        $this->assert_failed($s, 'error_prompt_too_long');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * The aggregated request omits whole trailing threads beyond the budget; their exclusive authors are not attributed.
     */
    public function test_aggregated_budget_omits_whole_threads(): void {
        $s = $this->scenario();
        /** @var \mod_forum_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $generator->create_discussion([
            'course' => $s->course->id, 'forum' => $s->forum->id, 'userid' => $s->silent->id,
            'name' => 'SILENT_THREAD', 'message' => str_repeat('丙', 2000), 'messageformat' => FORMAT_PLAIN,
        ]);
        $collector = new data_collector($s->scope);
        $rows = $collector->collect()['mod_forum'];
        $this->assertCount(2, $rows);
        $first = $collector->format_for_ai(['mod_forum' => [$rows[0]]]);
        $notice = get_string('source_data_notice', 'report_ai_analysis');
        $system = str_repeat(
            '界',
            1000000 - core_text::strlen($first) - core_text::strlen($s->report->prompt) - core_text::strlen($notice) - 6
        );
        set_config('system_prompt', $system, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertSame(1, (int) $this->report($s)->truncated);
        $prompt = $s->provider->requests[0]['prompt'];
        $this->assertStringEndsWith($first, $prompt);
        $this->assertStringNotContainsString('--- ' . $rows[1]['discussionname'] . ' ---', $prompt);
        $this->assertEqualsCanonicalizing(
            \report_ai_analysis\local\provider\mod_forum_provider::get_user_ids([$rows[0]]),
            array_keys($this->subjects($s))
        );
    }

    /**
     * The configured raw budget covers the parent and every participant, not a fresh allowance per row.
     *
     * @param string $mode Analysis mode
     */
    #[DataProvider('mode_provider')]
    public function test_small_raw_budget_is_shared_by_all_copies(string $mode): void {
        $s = $this->scenario($mode);
        set_config('truncate_raw_data_length', 120, 'report_ai_analysis');
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $length = core_text::strlen((string) $this->report($s)->raw_data);
        foreach ($this->subjects($s) as $subject) {
            $length += core_text::strlen((string) $subject->source_data);
        }
        $this->assertSame(120, $length);
        $this->assertSame(0, (int) $this->report($s)->truncated, 'Shortening stored copies does not shorten requests');
        $this->assertSame([(int) $s->alpha->id, (int) $s->beta->id], array_keys($this->subjects($s)));
    }

    /**
     * Even invalid/oversized raw settings cannot duplicate more than 500000 characters across all rows.
     *
     * @param int $configured Raw setting requiring the hard cap
     */
    #[DataProvider('raw_hard_limit_provider')]
    public function test_raw_hard_limit_is_global(int $configured): void {
        $s = $this->scenario();
        for ($index = 0; $index < 160; $index++) {
            $this->post($s, $index % 2 ? $s->alpha : $s->beta, str_repeat('界', 2000));
        }
        set_config('truncate_raw_data_length', $configured, 'report_ai_analysis');
        $s->task->execute();

        $report = $this->report($s);
        $this->assertSame('completed', $report->status);
        $length = core_text::strlen((string) $report->raw_data);
        $this->assertLessThanOrEqual(500000, $length);
        $this->assertStringContainsString($report->raw_data, $s->provider->requests[0]['prompt']);
        $collector = new data_collector($s->scope);
        $owncopies = $collector->get_user_data($collector->collect());
        foreach ($this->subjects($s) as $userid => $subject) {
            $this->assertLessThanOrEqual(500000, core_text::strlen((string) $subject->source_data));
            $length += core_text::strlen((string) $subject->source_data);
            if ($subject->source_data !== null) {
                // Subject copies are bounded prefixes of the author's own contributions.
                $this->assertStringStartsWith($subject->source_data, $owncopies[$userid]);
            }
        }
        $this->assertSame(500000, $length);
        $this->assertNotFalse(json_encode($report->raw_data, JSON_THROW_ON_ERROR));
        $this->assertGreaterThan(250000, core_text::strlen($s->provider->requests[0]['prompt']));
    }

    /**
     * Automatic and explicit forum scopes must revalidate the same actual posts/authors.
     *
     * @return array Test cases
     */
    public static function forum_withdrawal_provider(): array {
        $cases = [];
        foreach (
            ['forum permission', 'hidden module', 'private old post', 'deleted old post', 'edited old post',
            'suspended author', 'author enrolment', 'moved discussion'] as $change
        ) {
            foreach ([false, true] as $automatic) {
                $cases[$change . ($automatic ? ' automatic' : ' explicit')] = [$change, $automatic];
            }
        }
        return $cases;
    }

    /**
     * Changes to explicit and automatic chat sources.
     *
     * @return array Test cases
     */
    public static function chat_withdrawal_provider(): array {
        $cases = [];
        foreach (
            ['local/ai_manager:viewprompts', 'local/ai_manager:viewpromptsdates', 'block/ai_chat:view',
            'moodle/block:view', 'delete request', 'edit request', 'hidden position'] as $change
        ) {
            foreach ([false, true] as $automatic) {
                $cases[$change . ($automatic ? ' automatic' : ' explicit')] = [$change, $automatic];
            }
        }
        return $cases;
    }

    /**
     * Both supported modes.
     *
     * @return array Test cases
     */
    public static function mode_provider(): array {
        return ['aggregated' => ['aggregated'], 'individual' => ['individual']];
    }

    /**
     * Raw settings which must use the global hard maximum.
     *
     * @return array Test cases
     */
    public static function raw_hard_limit_provider(): array {
        return ['unset-like zero' => [0], 'oversized' => [9000000]];
    }
}
