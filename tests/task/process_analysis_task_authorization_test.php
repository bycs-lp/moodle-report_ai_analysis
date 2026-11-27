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
use core\di;
use local_ai_manager\local\prompt_response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use report_ai_analysis\local\ai_log_provider;
use report_ai_analysis\local\provider\provider_factory;
use report_ai_analysis\local\report_manager;
use report_ai_analysis\scope_builder;
use report_ai_analysis\tests\analysis_task_testcase;

/**
 * Preflight, actor and source authorisation before and during requests.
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
final class process_analysis_task_authorization_test extends analysis_task_testcase {
    /**
     * Backend preflight occurs before any provider content is collected, not just before the HTTP boundary.
     *
     * @param string $code Preflight failure code
     */
    #[DataProvider('preflight_failure_provider')]
    public function test_unavailable_backend_stops_before_collection(string $code): void {
        $s = $this->scenario();
        $factory = $this->getMockBuilder(provider_factory::class)->onlyMethods(['get_all_providers'])->getMock();
        $factory->expects($this->never())->method('get_all_providers');
        di::set(provider_factory::class, $factory);
        $s->provider->onavailable = static function () use ($code): void {
            throw new \moodle_exception($code, 'report_ai_analysis');
        };
        $s->task->execute();

        $this->assert_failed($s, $code);
        $this->assertSame([(int) $s->context->id], $s->provider->availabilitychecks);
        $this->assertSame([], $s->provider->requests);
        $this->assertSame([], $s->provider->logids);
    }

    /**
     * Preflight may itself observe cancellation; the worker checks again before reading any source content.
     */
    public function test_cancellation_during_preflight_stops_collection(): void {
        $s = $this->scenario();
        $factory = $this->getMockBuilder(provider_factory::class)->onlyMethods(['get_all_providers'])->getMock();
        $factory->expects($this->never())->method('get_all_providers');
        di::set(provider_factory::class, $factory);
        $s->provider->onavailable = static function () use ($s): void {
            di::get(report_manager::class)->cancel((int) $s->report->id);
        };
        $s->task->execute();

        $this->assertSame('cancelled', $this->report($s)->status);
        $this->assertSame(2, (int) $this->report($s)->runversion);
        $this->assertSame([], $s->provider->requests);
        $this->assert_locks_released($s);
    }

    /**
     * AI preflight is repeated for each author; consent withdrawal stops the next transmission.
     */
    public function test_consent_withdrawal_before_next_individual_request(): void {
        $s = $this->scenario('individual');
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $s->provider->onavailable = static function (int $contextid, int $number): void {
            if ($number === 3) {
                throw new \moodle_exception('error_terms_not_accepted', 'report_ai_analysis');
            }
        };
        $s->task->execute();

        $this->assert_failed($s, 'error_terms_not_accepted');
        $this->assertCount(1, $s->provider->requests);
        $this->assertCount(3, $s->provider->availabilitychecks);
        $this->assert_logs($s, true);
    }

    /**
     * Real actor/account/course/action checks apply both before execution and after an in-flight request.
     *
     * @param string $change Persisted authorisation change
     * @param bool $during Whether to revoke inside the request boundary
     */
    #[DataProvider('actor_revocation_provider')]
    public function test_actor_revocation(string $change, bool $during): void {
        global $DB;

        $s = $this->scenario('individual');
        if ($change === 'rerun') {
            // Select the action before execution; changing it in flight would invalidate the generation itself.
            $DB->set_field('report_ai_analysis_reports', 'action', 'rerun', ['id' => $s->report->id]);
        }
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        if ($during) {
            $s->provider->onrequest = function () use ($s, $change): prompt_response {
                $this->revoke_actor($s, $change);
                return request_provider::success('<p>Late result</p>');
            };
        } else {
            $this->revoke_actor($s, $change);
        }
        $s->task->execute();

        $this->assert_failed($s, 'error_access_revoked');
        $this->assertCount($during ? 1 : 0, $s->provider->requests);
        if (!$during) {
            $this->assertSame([], $s->provider->availabilitychecks);
        } else {
            $this->assert_logs($s, true);
        }
    }

    /**
     * A stale cached role definition is refreshed, so a CLI worker fails closed after a database-side permission change.
     */
    public function test_stale_role_definition_cache_fails_closed(): void {
        global $DB;

        $s = $this->scenario();
        $this->assertTrue(has_capability('report/ai_analysis:create', $s->context));
        get_role_definitions([$s->teacherrole]);
        $DB->insert_record('role_capabilities', (object) [
            'contextid' => $s->context->id,
            'roleid' => $s->teacherrole,
            'capability' => 'report/ai_analysis:create',
            'permission' => CAP_PROHIBIT,
            'timemodified' => time(),
            'modifierid' => $s->teacher->id,
        ]);
        $s->task->execute();

        $this->assert_failed($s, 'error_access_revoked');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * Sharing/viewall cannot grant mutation, while manageall still requires the action capability.
     *
     * @param bool $manageall Whether management of other owners is granted
     * @param bool $action Whether the action capability remains granted
     */
    #[DataProvider('ownership_provider')]
    public function test_actual_requester_ownership_policy(bool $manageall, bool $action): void {
        global $DB;

        $s = $this->scenario();
        $owner = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $s->course->id, 'editingteacher');
        $DB->set_field('report_ai_analysis_reports', 'userid', $owner->id, ['id' => $s->report->id]);
        set_config('share_reports_in_course', 1, 'report_ai_analysis');
        assign_capability('report/ai_analysis:viewall', CAP_ALLOW, $s->teacherrole, $s->context->id, true);
        assign_capability(
            'report/ai_analysis:manageall',
            $manageall ? CAP_ALLOW : CAP_PROHIBIT,
            $s->teacherrole,
            $s->context->id,
            true
        );
        if (!$action) {
            assign_capability('report/ai_analysis:create', CAP_PROHIBIT, $s->teacherrole, $s->context->id, true);
        }
        $s->task->execute();

        $this->assertSame((int) $owner->id, (int) $this->report($s)->userid);
        if ($manageall && $action) {
            $this->assertSame('completed', $this->report($s)->status);
            $this->assertCount(1, $s->provider->requests);
            $this->assertSame((int) $s->teacher->id, $s->provider->requests[0]['userid']);
        } else {
            $this->assert_failed($s, 'error_access_revoked');
            $this->assertSame([], $s->provider->requests);
        }
    }

    /**
     * The persisted action, not a universal create check, controls execution.
     *
     * @param string $action Required action
     * @param string $unrelated Capability which may be absent
     */
    #[DataProvider('action_provider')]
    public function test_only_the_current_action_is_required(string $action, string $unrelated): void {
        global $DB;

        $s = $this->scenario();
        $DB->set_field('report_ai_analysis_reports', 'action', $action, ['id' => $s->report->id]);
        assign_capability('report/ai_analysis:' . $unrelated, CAP_PROHIBIT, $s->teacherrole, $s->context->id, true);
        $s->task->execute();
        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
    }

    /**
     * Missing or mismatched queue actors never inherit the current administrator's authority.
     *
     * @param string $kind Invalid actor variant
     */
    #[DataProvider('invalid_actor_provider')]
    public function test_missing_or_mismatched_actor(string $kind): void {
        global $USER;

        $s = $this->scenario();
        switch ($kind) {
            case 'null':
                $s->task->set_userid(null);
                break;
            case 'zero':
                $s->task->set_userid(0);
                break;
            case 'negative':
                $s->task->set_userid(-1);
                break;
            case 'other queue actor':
                $s->task->set_userid($s->alpha->id);
                break;
            case 'administrator runner':
                $this->setAdminUser();
                break;
            case 'guest':
                $this->setGuestUser();
                $s->task->set_userid($USER->id);
                break;
        }
        $actor = (int) $USER->id;
        $s->task->execute();

        $this->assertSame($actor, (int) $USER->id, 'The worker must not impersonate the owner or an administrator');
        $this->assert_failed($s, 'error_access_revoked');
        $this->assertSame([], $s->provider->requests);
        $this->assertSame([], $s->provider->availabilitychecks);
    }

    /**
     * Persisted scope/context metadata is not permission to read a different course.
     *
     * @param string $kind Forged or malformed scope variant
     */
    #[DataProvider('forged_scope_provider')]
    public function test_forged_scope_is_rejected(string $kind): void {
        global $DB;

        $s = $this->scenario();
        $expected = 'error_source_forbidden';
        switch ($kind) {
            case 'other course':
                $other = $this->getDataGenerator()->create_course();
                $this->getDataGenerator()->enrol_user($s->teacher->id, $other->id, 'editingteacher');
                $json = (new scope_builder($other->id))->build();
                break;
            case 'system context':
                $DB->set_field(
                    'report_ai_analysis_reports',
                    'contextid',
                    \context_system::instance()->id,
                    ['id' => $s->report->id]
                );
                $json = $s->scope->build();
                $expected = 'error_access_revoked';
                break;
            case 'unknown action':
                $DB->set_field('report_ai_analysis_reports', 'action', 'delete', ['id' => $s->report->id]);
                $json = $s->scope->build();
                $expected = 'error_access_revoked';
                break;
            case 'invalid json':
                $json = '{broken';
                break;
            case 'array filters':
                $json = json_encode(['courseid' => (int) $s->course->id, 'filters' => []]);
                break;
            default:
                $json = '{"courseid":0,"filters":{}}';
        }
        $DB->set_field('report_ai_analysis_reports', 'scope_details', $json, ['id' => $s->report->id]);
        $s->task->execute();

        $this->assert_failed($s, $expected);
        $this->assertSame([], $s->provider->requests);
        $this->assertSame([], $s->provider->availabilitychecks);
    }

    /**
     * An explicit empty participant intersection is not broadened to all authors.
     */
    public function test_empty_participant_selection_is_no_data(): void {
        $s = $this->scenario();
        $this->scope($s, (new scope_builder($s->course->id))->with_sources(['cm_' . $s->forum->cmid])
            ->filter_by_participants([]));
        $s->task->execute();
        $this->assert_failed($s, 'error_no_data');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * An empty role intersection is no data, not an excuse to analyse every enrolled author.
     */
    public function test_role_filter_with_no_selected_authors_is_no_data(): void {
        $s = $this->scenario();
        $this->scope($s, (new scope_builder($s->course->id))->filter_by_roles([$s->teacherrole])
            ->filter_by_participants([$s->alpha->id, $s->beta->id])->with_sources(['cm_' . $s->forum->cmid]));
        $s->task->execute();
        $this->assert_failed($s, 'error_no_data');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * Actual private-reply permissions exclude hidden content and attribution before any AI request.
     */
    public function test_private_reply_is_never_sent_without_source_permission(): void {
        global $DB;

        $s = $this->scenario('individual');
        $DB->set_field('forum_posts', 'privatereplyto', $s->alpha->id, ['id' => $s->reply->id]);
        assign_capability(
            'mod/forum:readprivatereplies',
            CAP_PROHIBIT,
            $s->teacherrole,
            context_module::instance($s->forum->cmid)->id,
            true
        );
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $this->assertStringContainsString('ALPHA_SOURCE', $s->provider->requests[0]['prompt']);
        $this->assertStringNotContainsString('BETA_SOURCE', $s->provider->requests[0]['prompt']);
        $this->assertSame([(int) $s->alpha->id], array_keys($this->subjects($s)));
    }

    /**
     * Revoked explicit forum access fails before the request, using real module permissions.
     */
    public function test_forum_access_revoked_before_execution(): void {
        $s = $this->scenario();
        assign_capability(
            'mod/forum:viewdiscussion',
            CAP_PROHIBIT,
            $s->teacherrole,
            context_module::instance($s->forum->cmid)->id,
            true
        );
        $s->task->execute();
        $this->assert_failed($s, 'error_source_forbidden');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * Foreign chat access is a real source capability, not implied by the report action or tenant capability.
     */
    public function test_foreign_chat_permission_denial_before_execution(): void {
        $s = $this->scenario();
        $this->chat($s, $s->alpha, 'FORBIDDEN_CHAT');
        $this->scope($s, (new scope_builder($s->course->id))->with_sources(['block_' . $s->chatcontext->id])
            ->filter_by_participants([$s->alpha->id]));
        assign_capability('local/ai_manager:viewprompts', CAP_PROHIBIT, $s->teacherrole, $s->chatcontext->id, true);
        assign_capability('local/ai_manager:viewtenantprompts', CAP_ALLOW, $s->teacherrole, \context_system::instance()->id, true);
        $s->task->execute();

        $this->assert_failed($s, 'error_source_forbidden');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * Allowed chat date filtering does not disclose dates when the foreign-date capability is absent.
     */
    public function test_chat_date_privacy_and_real_log_filtering(): void {
        $s = $this->scenario();
        $this->chat($s, $s->alpha, 'OLD_CHAT', ['timecreated' => 1000]);
        $this->chat($s, $s->alpha, 'INCLUDED_CHAT', ['timecreated' => 2000]);
        $this->chat($s, $s->alpha, 'DELETED_CHAT', ['timecreated' => 2000, 'deleted' => 1]);
        $this->chat($s, $s->alpha, 'NON_CHAT_PURPOSE', ['timecreated' => 2000, 'purpose' => 'singleprompt']);
        $this->scope($s, (new scope_builder($s->course->id))->with_sources(['block_' . $s->chatcontext->id])
            ->filter_by_participants([$s->alpha->id])->with_timerange(2000, 0));
        assign_capability('local/ai_manager:viewpromptsdates', CAP_PROHIBIT, $s->teacherrole, $s->chatcontext->id, true);
        $s->task->execute();

        $this->assertSame('completed', $this->report($s)->status);
        $this->assertCount(1, $s->provider->requests);
        $prompt = $s->provider->requests[0]['prompt'];
        $this->assertStringContainsString('INCLUDED_CHAT', $prompt);
        foreach (['OLD_CHAT', 'DELETED_CHAT', 'NON_CHAT_PURPOSE', 'SECRET_HISTORY', '1970-01-01'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $prompt);
        }
        $this->assertStringNotContainsString(get_string('export_created', 'report_ai_analysis') . ':', $prompt);
    }

    /**
     * A selected source failure is never an apparently complete report based on another source.
     */
    public function test_source_failure_is_not_a_partial_success_or_retry(): void {
        $s = $this->scenario();
        $this->chat($s, $s->alpha, 'CHAT_SOURCE');
        $this->scope($s, (new scope_builder($s->course->id))
            ->with_sources(['cm_' . $s->forum->cmid, 'block_' . $s->chatcontext->id]));
        set_config('retry_on_failure', 3, 'report_ai_analysis');
        $reader = $this->getMockBuilder(ai_log_provider::class)->onlyMethods(['get_log_entries'])->getMock();
        $reader->method('get_log_entries')->willThrowException(new \RuntimeException('timeout from a selected source'));
        di::set(ai_log_provider::class, $reader);
        // Discover both real providers; place the succeeding forum first to exercise partial collection explicitly.
        $factory = $this->getMockBuilder(provider_factory::class)->onlyMethods(['discover_providers'])->getMock();
        $factory->method('discover_providers')->willReturn([
            \report_ai_analysis\local\provider\mod_forum_provider::class,
            \report_ai_analysis\local\provider\block_ai_chat_provider::class,
        ]);
        di::set(provider_factory::class, $factory);
        $s->task->execute();

        $this->assert_failed($s, 'error_source_failed');
        $this->assertSame([], $s->provider->requests);
        $this->assertStringContainsString('selected source', $this->report($s)->error_details);
    }

    /**
     * Invalid persisted record settings fail explicitly instead of removing the bound or multiplying a default.
     *
     * @param string $value Invalid setting
     */
    #[DataProvider('invalid_limit_provider')]
    public function test_invalid_record_limit_is_not_unlimited(string $value): void {
        $s = $this->scenario();
        set_config('max_records_per_analysis', $value, 'report_ai_analysis');
        $s->task->execute();
        $this->assert_failed($s, 'error_source_failed');
        $this->assertSame([], $s->provider->requests);
    }

    /**
     * Real separate groups restrict author selection and are rechecked when membership is withdrawn.
     *
     * @param bool $withdraw Whether to remove the included author during the request
     */
    #[DataProvider('group_membership_provider')]
    public function test_group_membership_is_a_source_boundary(bool $withdraw): void {
        global $DB;

        $s = $this->scenario('individual');
        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $s->course->id]);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $s->forum->cmid]);
        rebuild_course_cache($s->course->id, true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $s->course->id]);
        $other = $this->getDataGenerator()->create_group(['courseid' => $s->course->id]);
        $DB->set_field('forum_discussions', 'groupid', $group->id, ['id' => $s->discussion->id]);
        groups_add_member($group, $s->teacher);
        groups_add_member($group, $s->alpha);
        groups_add_member($other, $s->beta);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $s->teacherrole, $s->context->id, true);
        $cm = get_fast_modinfo($s->course->id)->get_cm($s->forum->cmid);
        $this->assertSame(SEPARATEGROUPS, (int) $cm->effectivegroupmode);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', context_module::instance($cm->id)));
        if ($withdraw) {
            $s->provider->onrequest = static function () use ($s, $group): prompt_response {
                groups_remove_member($group, $s->alpha);
                return request_provider::success('<p>Old group result</p>');
            };
        }
        $s->task->execute();

        $this->assertCount(1, $s->provider->requests);
        $this->assertStringContainsString('ALPHA_SOURCE', $s->provider->requests[0]['prompt']);
        $this->assertStringNotContainsString('BETA_SOURCE', $s->provider->requests[0]['prompt']);
        if ($withdraw) {
            $this->assert_failed($s, 'error_source_forbidden');
            $this->assert_logs($s, true);
        } else {
            $this->assertSame('completed', $this->report($s)->status);
            $this->assertSame([(int) $s->alpha->id], array_keys($this->subjects($s)));
        }
    }

    /**
     * AI configuration/consent preflight variants; permissions themselves are never mocked.
     *
     * @return array Test cases
     */
    public static function preflight_failure_provider(): array {
        return [
            'availability' => ['error_ai_request'],
            'purpose' => ['error_purposenotconfigured'],
            'consent' => ['error_terms_not_accepted'],
        ];
    }

    /**
     * Persisted account, enrolment, role and course changes on each side of transmission.
     *
     * @return array Test cases
     */
    public static function actor_revocation_provider(): array {
        $cases = [];
        foreach (['suspended', 'deleted', 'unconfirmed', 'enrolment', 'unenrolled', 'course', 'create', 'rerun'] as $change) {
            foreach ([false, true] as $during) {
                $cases[$change . ($during ? ' during request' : ' before execution')] = [$change, $during];
            }
        }
        return $cases;
    }

    /**
     * Object/action policy cases.
     *
     * @return array Test cases
     */
    public static function ownership_provider(): array {
        return ['sharing only' => [false, true], 'manager actor' => [true, true], 'manager without action' => [true, false]];
    }

    /**
     * Independent action capabilities.
     *
     * @return array Test cases
     */
    public static function action_provider(): array {
        return ['create without rerun' => ['create', 'rerun'], 'rerun without create' => ['rerun', 'create']];
    }

    /**
     * Invalid queue/runner identity combinations.
     *
     * @return array Test cases
     */
    public static function invalid_actor_provider(): array {
        $cases = ['null', 'zero', 'negative', 'other queue actor', 'administrator runner', 'guest'];
        return array_combine($cases, array_map(static fn(string $case): array => [$case], $cases));
    }

    /**
     * Invalid persisted scope cases.
     *
     * @return array Test cases
     */
    public static function forged_scope_provider(): array {
        $cases = ['other course', 'system context', 'unknown action', 'invalid json', 'array filters', 'zero course'];
        return array_combine($cases, array_map(static fn(string $case): array => [$case], $cases));
    }

    /**
     * Invalid record counts, with no locale-dependent numeric interpretation.
     *
     * @return array Test cases
     */
    public static function invalid_limit_provider(): array {
        return ['zero' => ['0'], 'negative' => ['-1'], 'fractional' => ['1.5'], 'invalid' => ['unlimited']];
    }

    /**
     * Stable versus withdrawn actual group membership.
     *
     * @return array Test cases
     */
    public static function group_membership_provider(): array {
        return ['initial restriction' => [false], 'membership withdrawn' => [true]];
    }
}
