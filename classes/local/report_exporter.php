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

use core\clock;
use core\di;
use report_ai_analysis\error_info;
use report_ai_analysis\scope_builder;

/**
 * Safe report presentation shared by the detail page and downloadable exports.
 *
 * @package    report_ai_analysis
 * @copyright  2026 ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_exporter {
    /** @var string[] MIME types of the download formats, keyed by format name. */
    public const FORMATS = [
        'json' => 'application/json',
        'html' => 'text/html',
    ];

    /** @var \stdClass Report being presented. */
    private \stdClass $report;

    /** @var \context Course context used for permissions and formatting. */
    private \context $context;

    /**
     * Create an authorized presenter for a course report.
     *
     * @param \stdClass $report Report record
     * @param \context $context Report context
     */
    public function __construct(\stdClass $report, \context $context) {
        if ($context->contextlevel !== CONTEXT_COURSE || (int) $report->contextid !== (int) $context->id) {
            throw new \moodle_exception('error_contextmismatch', 'report_ai_analysis');
        }
        report_access::require_view($report);
        $this->report = $report;
        $this->context = $context;
    }

    /**
     * Whether a report has reached an exportable state, including safe failure exports.
     *
     * @param \stdClass $report Report record
     * @return bool
     */
    public static function can_export(\stdClass $report): bool {
        return report_status::of($report)->is_exportable();
    }

    /**
     * Format the user's untrusted prompt, never trusting embedded HTML.
     *
     * @return string Safe HTML
     */
    public function format_prompt(): string {
        $format = di::get(config::class)->renders_markdown() ? FORMAT_MARKDOWN : FORMAT_PLAIN;
        return format_text($this->report->prompt, $format, [
            'context' => $this->context,
            'clean' => true,
            'trusted' => false,
        ]);
    }

    /**
     * Format a stored result using its persisted format, with a real plain-text mode.
     *
     * @return string Safe HTML
     */
    public function format_result(): string {
        $text = (string) ($this->report->ai_result ?? '');
        // Moodle's FORMAT_* constants are strings; database drivers may return integer fields as ints.
        $format = (string) ($this->report->resultformat ?? FORMAT_MARKDOWN);
        if (!in_array($format, [FORMAT_HTML, FORMAT_MARKDOWN, FORMAT_PLAIN], true)) {
            $format = FORMAT_MARKDOWN;
        }
        $options = ['context' => $this->context, 'clean' => true, 'trusted' => false];

        if (!di::get(config::class)->renders_markdown()) {
            if ($format === FORMAT_HTML) {
                // Clean before converting so hidden active content cannot become visible text.
                $text = html_to_text(format_text($text, FORMAT_HTML, $options + ['filter' => false]), 0, false);
            }
            $format = FORMAT_PLAIN;
        }

        return format_text($text, $format, $options);
    }

    /**
     * Get export data. Prompt and result are safe HTML, not the original stored markup.
     *
     * @return array Export data without unrelated creator contact information
     */
    public function get_data(): array {
        global $DB;

        $namefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        $creator = $DB->get_record('user', ['id' => $this->report->userid], 'id, ' . $namefields);
        $data = [
            'id' => (int) $this->report->id,
            'title' => $this->report->title,
            'context' => html_to_text($this->context->get_context_name(false), 0, false),
            'scope' => empty($this->report->scope_details) ? [] : json_decode($this->report->scope_details, true),
            'prompt' => $this->format_prompt(),
            'promptformat' => FORMAT_HTML,
            'ai_result' => report_status::of($this->report) === report_status::COMPLETED && !$this->is_result_restricted() ?
                $this->format_result() : null,
            'result_restricted' => report_status::of($this->report) === report_status::COMPLETED && $this->is_result_restricted(),
            'resultformat' => FORMAT_HTML,
            'status' => $this->report->status,
            'error_message' => null,
            'ai_model' => $this->report->ai_model_name ?? null,
            'token_usage' => $this->report->token_usage ?? null,
            'retry_count' => (int) ($this->report->retry_count ?? 0),
            'timecreated' => (int) $this->report->timecreated,
            'timecompleted' => $this->report->timecompleted ?? null,
            'truncated' => !empty($this->report->truncated),
            'created_by' => [
                'id' => (int) $this->report->userid,
                'name' => $creator ? fullname($creator) : get_string('unknown', 'report_ai_analysis'),
            ],
        ];

        if (report_status::of($this->report) === report_status::FAILED) {
            $data['error_message'] = error_info::get_description($this->report->error_code ?? null);
            $details = error_info::get_debug_details(
                $this->report->error_code ?? null,
                $this->report->error_message ?? null,
                $this->report->error_details ?? null
            );
            if ($details !== null) {
                $data['error_details'] = $details;
            }
        }
        if (
            has_capability('report/ai_analysis:viewrawdata', $this->context) && $this->can_view_participant_data() &&
            !empty($this->report->raw_data)
        ) {
            $data['raw_data'] = $this->report->raw_data;
        }

        return $data;
    }

    /**
     * Whether the viewer may see participant-level data, which was collected with the creator's source rights.
     *
     * Shared readers without viewall only get the aggregated result, never raw data or individual results.
     *
     * @return bool Whether the viewer owns the report or holds viewall
     */
    private function can_view_participant_data(): bool {
        global $USER;

        return (int) $this->report->userid === (int) $USER->id ||
            has_capability('report/ai_analysis:viewall', $this->context);
    }

    /**
     * Whether the result consists of individual per-participant results the viewer must not see.
     *
     * @return bool Whether the result is withheld from this viewer
     */
    private function is_result_restricted(): bool {
        if ($this->can_view_participant_data() || empty($this->report->scope_details)) {
            return false;
        }
        $mode = scope_builder::from_json($this->report->scope_details, (int) $this->context->instanceid)->get_analysis_mode();
        return $mode === scope_builder::ANALYSIS_MODE_INDIVIDUAL;
    }

    /**
     * Get structured scope labels and values for escaped Mustache output.
     *
     * @return array List of label/value pairs, never prebuilt HTML
     */
    public function get_scope_items(): array {
        global $DB;

        if (empty($this->report->scope_details)) {
            return [];
        }
        $scope = scope_builder::from_json($this->report->scope_details, (int) $this->context->instanceid);
        $items = [[
            'label' => get_string('analysis_mode', 'report_ai_analysis'),
            'value' => get_string('analysis_mode_' . $scope->get_analysis_mode(), 'report_ai_analysis'),
        ]];
        foreach (['sources' => $scope->get_sources_in_scope(), 'groups' => $scope->get_groups_in_scope()] as $filter => $ids) {
            if ($ids) {
                $items[] = ['label' => get_string($filter, 'report_ai_analysis'), 'value' => count($ids)];
            }
        }
        $participants = $scope->get_selected_participants();
        if ($participants !== null) {
            $value = count($participants);
            $label = 'participants';
            if ($value === 1) {
                $label = 'participant';
                $namefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
                $participant = $DB->get_record('user', ['id' => reset($participants)], 'id, ' . $namefields);
                $value = $participant ? fullname($participant) : get_string('unknown', 'report_ai_analysis');
            }
            $items[] = ['label' => get_string($label, 'report_ai_analysis'), 'value' => $value];
        }
        if ($scope->get_selected_roles()) {
            $items[] = [
                'label' => get_string('roles', 'report_ai_analysis'),
                'value' => implode(', ', scope_builder::get_role_names($scope->get_selected_roles())),
            ];
        }
        $timerange = $scope->get_timerange_in_scope();
        foreach (['start' => 'timestart', 'end' => 'timeend'] as $boundary => $label) {
            if (!empty($timerange->{$boundary})) {
                $items[] = [
                    'label' => get_string($label, 'report_ai_analysis'),
                    'value' => userdate($timerange->{$boundary}, get_string('strftimedatetimeshort', 'langconfig')),
                ];
            }
        }

        return $items;
    }

    /**
     * Get the common template context for HTML export and the detail page.
     *
     * @return \stdClass Template data
     */
    public function get_template_data(): \stdClass {
        $export = $this->get_data();
        $dateformat = get_string('strftimedatetimeshort', 'langconfig');
                $duration = '-';
        if (isset($this->report->execution_time)) {
            $seconds = (int) $this->report->execution_time;
            $duration = $seconds > 0 ? format_time($seconds) : get_string('numseconds', 'moodle', 0);
        }

        return (object) [
            'title' => $export['title'],
            'status' => $export['status'],
            'statustext' => get_string('status_' . $export['status'], 'report_ai_analysis'),
            'statusbadgeclass' => 'badge text-bg-' . report_status::from($export['status'])->get_badge_colour(),
            'contextname' => $export['context'],
            'creator' => $export['created_by']['name'],
            'timecreated' => userdate($export['timecreated'], $dateformat),
            'timecompleted' => $export['timecompleted'] ? userdate($export['timecompleted'], $dateformat) : '-',
            'scopeitems' => $this->get_scope_items(),
            'prompt' => $export['prompt'],
            'haveresult' => $export['ai_result'] !== null && trim($export['ai_result']) !== '',
            'airesult' => $export['ai_result'],
            'resultrestricted' => $export['result_restricted'],
            'aimodel' => $export['ai_model'] ?? '-',
            'duration' => $duration,
            'tokenusage' => $export['token_usage'] ?? '-',
            'retries' => $export['retry_count'],
            'truncated' => $export['truncated'],
            'haserror' => $export['status'] === report_status::FAILED->value,
            'errormessage' => $export['error_message'],
            'haserrordetails' => isset($export['error_details']),
            'errordetails' => $export['error_details'] ?? null,
            'canviewrawdata' => isset($export['raw_data']),
            'rawdata' => $export['raw_data'] ?? null,
            'canexport' => self::can_export($this->report),
        ];
    }

    /**
     * Produce a download in one of the supported formats.
     *
     * @param string $format Key of self::FORMATS
     * @param \renderer_base $output Renderer for document formats
     * @return string File content
     */
    public function export(string $format, \renderer_base $output): string {
        return match ($format) {
            'json' => $this->get_json(),
            'html' => $this->get_html($output),
            default => throw new \moodle_exception('invalidformat', 'report_ai_analysis'),
        };
    }

    /**
     * Produce JSON without changing headers or terminating execution.
     *
     * @return string JSON document
     */
    public function get_json(): string {
        if (!self::can_export($this->report)) {
            throw new \moodle_exception('cannotexportreport', 'report_ai_analysis');
        }
        return json_encode($this->get_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Produce a localised standalone HTML document.
     *
     * @param \renderer_base $output Renderer
     * @return string HTML document
     */
    public function get_html(\renderer_base $output): string {
        global $SITE;

        if (!self::can_export($this->report)) {
            throw new \moodle_exception('cannotexportreport', 'report_ai_analysis');
        }
        $data = $this->get_template_data();
        $data->language = current_language();
        $data->sitename = $SITE->fullname;
        $data->exportedat = userdate(di::get(clock::class)->time(), get_string('strftimedatetimeshort', 'langconfig'));
        return $output->render_from_template('report_ai_analysis/export', $data);
    }
}
