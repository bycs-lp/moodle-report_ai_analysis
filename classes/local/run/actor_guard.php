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

use core\context;
use report_ai_analysis\local\report_access;
use report_ai_analysis\local\report_action;
use stdClass;

/**
 * Rechecks the account, course, action and ownership of the user who queued a generation.
 *
 * CLI access caches can outlive another process's permission changes. Enrolments and assignments
 * are reloaded on every check. The expensive comparison of the role definitions with the uncached
 * core role API runs once per execution; stale definitions of the actor's roles are refreshed.
 * This does not purge site-wide caches, change capabilities or impersonate another user.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class actor_guard {
    /** @var bool Whether this execution has already verified the process-cached role definitions. */
    private bool $roledefinitionsverified = false;

    /**
     * Create the guard for one task execution.
     *
     * @param int|null $userid User who queued the task, as stored with the task
     */
    public function __construct(
        /** @var int|null User who queued the task, as stored with the task. */
        private readonly ?int $userid
    ) {
    }

    /**
     * Get the user who queued the task.
     *
     * @return int|null User ID as stored with the task
     */
    public function get_userid(): ?int {
        return $this->userid;
    }

    /**
     * Require that the executing user still may perform the report's action.
     *
     * @param stdClass $report Current report
     * @return context Authorised course context
     * @throws \moodle_exception If access was revoked
     */
    public function assert_access(stdClass $report): context {
        global $CFG, $DB, $USER;

        $userid = filter_var($this->userid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($userid === false || $userid !== (int) ($USER->id ?? 0) || report_action::tryFrom((string) $report->action) === null) {
            throw new \moodle_exception('error_access_revoked', 'report_ai_analysis');
        }
        if (!$this->roledefinitionsverified) {
            $roleids = $DB->get_fieldset_select('role_assignments', 'DISTINCT roleid', 'userid = :userid', ['userid' => $userid]);
            $roleids = array_values(array_unique(array_filter(array_merge(
                $roleids,
                [$CFG->defaultuserroleid ?? 0, $CFG->defaultfrontpageroleid ?? 0]
            ))));
            if (get_role_definitions($roleids) != get_role_definitions_uncached($roleids)) {
                // A long-running cron process can hold outdated definitions; refresh only the actor's roles.
                accesslib_clear_role_cache($roleids);
            }
            $this->roledefinitionsverified = true;
        }
        reload_all_capabilities();
        $context = context::instance_by_id($report->contextid, IGNORE_MISSING);
        if (!$context || $context->contextlevel !== CONTEXT_COURSE) {
            throw new \moodle_exception('error_access_revoked', 'report_ai_analysis');
        }
        report_access::require_course_access($context, $userid);
        if (!report_access::can_manage($report, report_action::from($report->action)->get_capability(), $userid)) {
            throw new \moodle_exception('error_access_revoked', 'report_ai_analysis');
        }
        get_fast_modinfo((int) $context->instanceid, 0, true);
        return $context;
    }
}
