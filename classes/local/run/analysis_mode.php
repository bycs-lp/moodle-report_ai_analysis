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
use report_ai_analysis\local\ai_result;
use report_ai_analysis\scope_builder;
use stdClass;

/**
 * How the collected data of a report is split into requests and how their results are combined.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class analysis_mode {
    /**
     * Get the mode selected in a scope.
     *
     * @param scope_builder $scope Report scope
     * @return self Analysis mode
     */
    public static function for_scope(scope_builder $scope): self {
        if ($scope->get_analysis_mode() === scope_builder::ANALYSIS_MODE_INDIVIDUAL) {
            return new individual_mode();
        }
        return new aggregated_mode();
    }

    /**
     * Fit the collected data into the prompt budget.
     *
     * @param data_collector $collector Collector of the run
     * @param array $collected Authorised payload keyed by source type
     * @param prompt_builder $prompts Prompt budget rules
     * @param int $budget Characters left for source data
     * @param bool $truncated Set when data or text was shortened
     * @return array Author source strings keyed by user ID, and the combined request text or null
     */
    abstract public function prepare(
        data_collector $collector,
        array $collected,
        prompt_builder $prompts,
        int $budget,
        bool &$truncated
    ): array;

    /**
     * Get the source texts still to send.
     *
     * @param array $sources Author source strings keyed by user ID
     * @param string|null $request Combined request text, if the mode sends one
     * @param array $kept Results of an earlier attempt of this generation, keyed by user ID
     * @return string[] Source texts keyed like their results
     */
    abstract public function get_requests(array $sources, ?string $request, array $kept): array;

    /**
     * Get the part of the collected data a request contains, for the snapshot check before sending it.
     *
     * @param data_collector $collector Collector of the run
     * @param array $collected Authorised payload keyed by source type
     * @param int $key Request key
     * @return array Payload of the request
     */
    abstract public function get_request_payload(data_collector $collector, array $collected, int $key): array;

    /**
     * Whether consecutive requests of a run reuse the participant lists of the previous check.
     *
     * @return bool True if participants are only reloaded for the final check
     */
    abstract public function reuses_participants(): bool;

    /**
     * Persist a finished result before the next request, if the mode keeps partial results.
     *
     * @param run_lifecycle $lifecycle Lifecycle of the run
     * @param int $key Request key
     * @param string $html Cleaned result HTML
     * @param ai_result $result Request outcome
     */
    public function store_result(run_lifecycle $lifecycle, int $key, string $html, ai_result $result): void {
    }

    /**
     * Combine the results into the report result. Runs inside the completing transaction.
     *
     * @param stdClass $report Current locked report
     * @param array $results Result HTML keyed like the requests, including kept results
     * @param array $sources Author source strings keyed by user ID
     * @param string[] $models Models of the responses of this attempt
     * @param int $tokens Tokens used in this attempt
     * @return array Result HTML, model names and token usage of the report
     */
    abstract public function assemble(stdClass $report, array $results, array $sources, array $models, int $tokens): array;
}
