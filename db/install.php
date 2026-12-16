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

/**
 * Sets up the OCE post grades plugin after it is installed.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Chooses a tag named "Final" as the final tag when the site already has one for course modules.
 *
 * @return bool Always true.
 */
function xmldb_local_pg_oce_install() {
    global $DB;

    // Find the tag collection that course module tags are stored in.
    $collection = \core_tag_area::get_collection('core', 'course_modules');

    // Look for a tag named "Final" in it, since tag names are stored in lower case.
    $tagid = $DB->get_field('tag', 'id', ['name' => 'final', 'tagcollid' => $collection]);

    // Choose that tag as the final tag when it exists, and leave the setting empty otherwise.
    if ($tagid) {
        set_config('finaltag', $tagid, 'local_pg_oce');
    }

    // Report that the install step worked.
    return true;
}
