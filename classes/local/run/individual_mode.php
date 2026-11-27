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

use core\di;
use html_writer;
use report_ai_analysis\data_collector;
use report_ai_analysis\exception\analysis_exception;
use report_ai_analysis\exception\source_forbidden_exception;
use report_ai_analysis\local\ai_result;
use report_ai_analysis\local\config;
use stdClass;

/**
 * One request per author; requests never include another participant's contributions.
 *
 * Each finished result is persisted at once, so a retry of the same generation only requests
 * authors without a result.
 *
 * @package    report_ai_analysis
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class individual_mode extends analysis_mode {
    #[\Override]
    public function prepare(
        data_collector $collector,
        array $collected,
        prompt_builder $prompts,
        int $budget,
        bool &$truncated
    ): array {
        $userdata = $collector->get_user_data($collected);
        $truncated = $collector->is_truncated();
        $sources = $prompts->fit_individual($userdata, $budget, $truncated);
        if (count($sources) > di::get(config::class)->get_max_individual_subjects()) {
            throw new analysis_exception('error_too_many_subjects');
        }
        return [$sources, null];
    }

    #[\Override]
    public function get_requests(array $sources, ?string $request, array $kept): array {
        return array_diff_key($sources, $kept);
    }

    #[\Override]
    public function get_request_payload(data_collector $collector, array $collected, int $key): array {
        return $collector->filter_by_user($collected, $key);
    }

    #[\Override]
    public function reuses_participants(): bool {
        return true;
    }

    #[\Override]
    public function store_result(run_lifecycle $lifecycle, int $key, string $html, ai_result $result): void {
        $lifecycle->store_individual_result($key, $html, $result->tokens, $result->model);
    }

    /**
     * Combine the per-author results under escaped author headings, in source order.
     *
     * Usage was accumulated per result, including results kept from earlier attempts.
     *
     * @param stdClass $report Current locked report
     * @param array $results Result HTML keyed by user ID, including kept results
     * @param array $sources Author source strings keyed by user ID
     * @param string[] $models Models of the responses of this attempt
     * @param int $tokens Tokens used in this attempt
     * @return array Result HTML, model names and token usage of the report
     */
    #[\Override]
    public function assemble(stdClass $report, array $results, array $sources, array $models, int $tokens): array {
        global $DB;

        $results = array_replace(array_intersect_key($sources, $results), $results);
        $users = $DB->get_records_list(
            'user',
            'id',
            array_keys($results),
            '',
            'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename'
        );
        $html = '';
        foreach ($results as $userid => $result) {
            if (!isset($users[$userid])) {
                throw new source_forbidden_exception();
            }
            $mapping = $DB->get_record(
                'report_ai_analysis_users',
                ['reportid' => $report->id, 'userid' => $userid],
                'id',
                MUST_EXIST
            );
            $DB->update_record('report_ai_analysis_users', (object) ['id' => $mapping->id, 'ai_result' => $result]);
            $html .= html_writer::tag('h3', s(fullname($users[$userid]))) . $result;
        }
        return [$html, $report->ai_model_name, (int) $report->token_usage];
    }
}
