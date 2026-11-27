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

namespace report_ai_analysis\local;

use core\context;
use report_ai_analysis\scope_builder;

/**
 * Participants in scope per source context, reused between the snapshot checks of one run.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_resolver {
    /** @var array<int, int[]> Participant user IDs keyed by source context ID. */
    private array $participants = [];

    /**
     * Create a resolver for one scope.
     *
     * @param scope_builder $scope Scope whose participant filters apply
     */
    public function __construct(
        /** @var scope_builder Scope whose participant filters apply. */
        private readonly scope_builder $scope
    ) {
    }

    /**
     * Get the participants in scope for a source context.
     *
     * @param context $context Source context
     * @return int[] Participant user IDs
     */
    public function get(context $context): array {
        return $this->participants[$context->id] ??= $this->scope->get_participants_in_scope($context);
    }

    /**
     * Forget all cached participants, so the next check reads current enrolments and group memberships.
     */
    public function reset(): void {
        $this->participants = [];
    }
}
