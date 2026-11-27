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
use core\di;
use core_text;
use local_ai_manager\manager;
use local_ai_manager\ai_manager_utils;
use local_ai_manager\local\config_manager;
use local_ai_manager\local\connector_factory;
use local_ai_manager\local\prompt_response;
use local_ai_manager\local\userinfo;
use local_ai_manager\local\userusage;
use local_ai_manager\plugininfo\aipurpose;
use report_ai_analysis\exception\analysis_exception;
use report_ai_analysis\exception\retryable_exception;

/**
 * Wrapper class for local_ai_manager\manager to enable dependency injection and mocking in tests.
 *
 * This provider abstracts the AI manager functionality, allowing for easy mocking
 * in unit tests without requiring actual AI service connections.
 *
 * @package    report_ai_analysis
 * @copyright  2026 ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_request_provider implements ai_backend {
    /** @var string AI Manager purpose used for every analysis request. */
    public const PURPOSE = 'singleprompt';

    /**
     * Check backend availability before collecting data; the manager still enforces it at request time.
     *
     * @param int $contextid Actual course context
     */
    #[\Override]
    public function require_available(int $contextid): void {
        global $USER;

        $userinfo = new userinfo($USER->id);
        if (!$userinfo->is_confirmed()) {
            throw new \moodle_exception('error_terms_not_accepted', 'report_ai_analysis');
        }
        if (!in_array(self::PURPOSE, aipurpose::get_enabled_plugins(), true)) {
            throw new \moodle_exception('error_purposenotconfigured', 'report_ai_analysis');
        }
        $config = ai_manager_utils::get_ai_config($USER, $contextid, null, [self::PURPOSE]);
        $general = $config['availability']['available'] ?? 'disabled';
        foreach ($config['purposes'] ?? [] as $purpose) {
            if ($general === 'available' && $purpose['purpose'] === self::PURPOSE && $purpose['available'] === 'available') {
                return;
            }
        }
        if ($general === 'available') {
            $factory = di::get(connector_factory::class);
            $instance = $factory->get_connector_instance_by_purpose(self::PURPOSE, $userinfo->get_role());
            $purpose = $factory->get_purpose_by_purpose_string(self::PURPOSE);
            $maximum = di::get(config_manager::class)->get_max_requests($purpose, $userinfo->get_role());
            if (!$instance || !$instance->is_enabled() || $maximum <= 0) {
                throw new \moodle_exception('error_purposenotconfigured', 'report_ai_analysis');
            }
            if ((new userusage($purpose, $USER->id))->get_currentusage() >= $maximum) {
                // A persisted quota is not a transient connector rate limit. Do not schedule retries for it.
                throw new \moodle_exception('error_limitreached', 'local_ai_manager');
            }
        }
        throw new \moodle_exception('error_ai_request', 'report_ai_analysis');
    }

    /**
     * Ensure the actor's remaining quota covers all requests of a run before the first one is sent.
     *
     * @param int $contextid Actual course context
     * @param int $requests Number of requests the run still has to send
     */
    #[\Override]
    public function require_quota(int $contextid, int $requests): void {
        global $USER;

        if ($requests <= 1) {
            // A single request is already covered by the availability check.
            return;
        }
        $userinfo = new userinfo($USER->id);
        $factory = di::get(connector_factory::class);
        $purpose = $factory->get_purpose_by_purpose_string(self::PURPOSE);
        $maximum = di::get(config_manager::class)->get_max_requests($purpose, $userinfo->get_role());
        if ($maximum >= userusage::UNLIMITED_REQUESTS_PER_USER) {
            return;
        }
        if ($maximum - (new userusage($purpose, $USER->id))->get_currentusage() < $requests) {
            throw new \moodle_exception('error_limitreached', 'local_ai_manager');
        }
    }

    /**
     * Perform an AI request using local_ai_manager.
     *
     * @param string $purpose The purpose/type of AI request (e.g., 'singleprompt').
     * @param string $prompt The prompt text to send to the AI.
     * @param string $component The component identifier (e.g., 'report_ai_analysis').
     * @param int $contextid The context ID for the request.
     * @param array $options Options supported by the selected purpose.
     * @return prompt_response The result object from the AI manager.
     * @throws \moodle_exception If the purpose is not configured or available.
     */
    public function perform_request(
        string $purpose,
        string $prompt,
        string $component,
        int $contextid,
        array $options = []
    ): prompt_response {
        $this->require_available($contextid);
        $manager = new manager($purpose);
        $response = $manager->perform_request($prompt, $component, $contextid, $options);
        if (in_array($response->get_code(), [403, 429], true)) {
            // Re-read typed configuration state to distinguish concurrent consent/quota withdrawal.
            $this->require_available($contextid);
        }
        return $response;
    }

    /**
     * Send one analysis request through the AI manager and convert its response.
     *
     * @param string $prompt Complete, bounded prompt
     * @param context $context Report course context
     * @param int $reportid Report the request belongs to, linked as the log item
     * @return ai_result Outcome, including typed failures of the service
     */
    #[\Override]
    public function request(string $prompt, context $context, int $reportid): ai_result {
        $response = $this->perform_request(
            self::PURPOSE,
            $prompt,
            'report_ai_analysis',
            (int) $context->id,
            ['itemid' => $reportid]
        );
        return $this->to_result($response, $context);
    }

    /**
     * Validate the response contract and clean purpose HTML without applying Markdown a second time.
     *
     * @param prompt_response $response Manager response
     * @param context $context Actual report course context
     * @return ai_result Result with nonempty, cleaned HTML, or with the typed failure
     */
    private function to_result(prompt_response $response, context $context): ai_result {
        $logid = $this->get_response_log_id($response);
        if ($response->get_code() !== 200) {
            $code = $this->get_response_error_code($response);
            $details = $response->get_errormessage() . "\n" . $response->get_debuginfo();
            $error = in_array($code, retryable_exception::ERROR_CODES, true) ?
                new retryable_exception($code, $details) : new analysis_exception($code, $details);
            return new ai_result($logid, null, error: $error);
        }
        $html = format_text($response->get_content(), FORMAT_HTML, [
            'context' => $context, 'clean' => true, 'trusted' => false, 'filter' => false, 'para' => false,
        ]);
        if (preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', html_to_text($html, 0, false)) !== 1) {
            return new ai_result($logid, null, error: new analysis_exception('error_empty_response'));
        }
        return new ai_result(
            $logid,
            $html,
            core_text::substr($response->get_modelinfo(), 0, 100),
            max(0, (int) $response->get_usage()->value)
        );
    }

    /**
     * Read optional linkage; the upstream error/result factories can leave this typed property unset.
     *
     * @param prompt_response $response Manager response
     * @return int Exact log ID, or zero when the manager created no log
     */
    private function get_response_log_id(prompt_response $response): int {
        try {
            return (int) ($response->get_logrecordid() ?? 0);
        } catch (\Error $exception) {
            if (!(new \ReflectionProperty(prompt_response::class, 'logrecordid'))->isInitialized($response)) {
                return 0;
            }
            throw $exception;
        }
    }

    /**
     * Classify HTTP-like codes. Only 403 needs the manager's exact documented message to distinguish consent.
     *
     * @param prompt_response $response Unsuccessful manager response
     * @return string Localised error code
     */
    private function get_response_error_code(prompt_response $response): string {
        if ($response->get_code() === 403) {
            if ($response->get_errormessage() === get_string('error_http403notconfirmed', 'local_ai_manager')) {
                return 'error_terms_not_accepted';
            }
            if (
                $response->get_errormessage() === get_string(
                    'error_purposenotconfigured',
                    'local_ai_manager',
                    get_string('pluginname', 'aipurpose_' . self::PURPOSE)
                )
            ) {
                return 'error_purposenotconfigured';
            }
        }
        return match ($response->get_code()) {
            408, 504 => 'error_api_timeout',
            429 => 'error_rate_limit',
            502, 503 => 'error_api_connection_error',
            default => 'error_ai_request',
        };
    }
}
