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

namespace report_ai_analysis;

/**
 * Allowlist of the data sources which may be analysed.
 *
 * A provider is only used when its type, the component it reads, is listed here.
 *
 * @package    report_ai_analysis
 * @copyright  2025, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class source_registry {
    /** @var string[] Components whose data may be analysed. */
    private const ALLOWED_SOURCES = ['block_ai_chat', 'mod_forum'];

    /**
     * Check whether a provider type may be used.
     *
     * @param string $type Provider type, i.e. the component it reads
     * @return bool True if the source is allowlisted
     */
    public static function is_allowed(string $type): bool {
        return in_array($type, self::ALLOWED_SOURCES, true);
    }
}
