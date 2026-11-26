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

/**
 * Search the course participants for the participant filter instead of rendering all of them.
 *
 * @module     report_ai_analysis/participant_selector
 * @copyright  2026, ISB Bayern
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {render as renderTemplate} from 'core/templates';
import {getString} from 'core/str';

/** @var {Number} Maximum number of suggestions shown at once. */
const MAX_USERS = 50;

/**
 * Load the course participants matching the query and render the selector labels for them.
 *
 * @param {String} selector The selector of the auto complete element.
 * @param {String} query The query string.
 * @param {Function} callback A callback function receiving an array of results.
 * @param {Function} failure A function to call in case of failure, receiving the error message.
 */
export const transport = async(selector, query, callback, failure) => {
    const request = {
        methodname: 'core_enrol_search_users',
        args: {
            courseid: Number(document.querySelector(selector).dataset.courseid),
            search: query,
            searchanywhere: true,
            page: 0,
            perpage: MAX_USERS + 1,
        },
    };

    try {
        const users = await Ajax.call([request])[0];
        if (users.length > MAX_USERS) {
            callback(await getString('toomanyuserstoshow', 'core', '>' + MAX_USERS));
            return;
        }
        const labels = await Promise.all(users.map((user) => renderTemplate('core_user/form_user_selector_suggestion', user)));
        callback(users.map((user, index) => ({...user, label: labels[index]})));
    } catch (error) {
        failure(error);
    }
};

/**
 * Process the results for auto complete elements.
 *
 * @param {String} selector The selector of the auto complete element.
 * @param {Array|String} results An array of results returned by {@see transport()}, or a message.
 * @return {Array|String} New array of the selector options, or the message.
 */
export const processResults = (selector, results) => {
    if (!Array.isArray(results)) {
        return results;
    }
    return results.map((result) => ({value: result.id, label: result.label}));
};
