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

use report_ai_analysis\data_collector;
use stdClass;

/**
 * One request with complete discussion threads of all included authors.
 *
 * The model sees whole threads; subject copies only record each author's own contributions.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class aggregated_mode extends analysis_mode {
    #[\Override]
    public function prepare(
        data_collector $collector,
        array $collected,
        prompt_builder $prompts,
        int $budget,
        bool &$truncated
    ): array {
        $truncated = $collector->is_truncated();
        [$request, $included] = $prompts->fit_aggregated($collector, $collected, $budget, $truncated);
        $sources = $collector->get_user_data($included);
        $truncated = $truncated || $collector->is_truncated();
        return [$sources, $request];
    }

    #[\Override]
    public function get_requests(array $sources, ?string $request, array $kept): array {
        return [0 => $request];
    }

    #[\Override]
    public function get_request_payload(data_collector $collector, array $collected, int $key): array {
        return $collected;
    }

    #[\Override]
    public function reuses_participants(): bool {
        return false;
    }

    #[\Override]
    public function assemble(stdClass $report, array $results, array $sources, array $models, int $tokens): array {
        return [$results[0], run_lifecycle::merge_models(null, $models), $tokens];
    }
}
