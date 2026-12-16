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
 * Holds only the callbacks Moodle finds by name. Everything else lives in the local_pg_oce namespace.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Adds a "Post grades to OCE" link to the course's Participants menu.
 *
 * The link shows only in ODL and PD courses that are mapped to an OCE section.
 *
 * @param navigation_node $navigation The course administration node.
 * @param stdClass $course The course.
 * @param context $context The course context.
 */
function local_pg_oce_extend_navigation_course($navigation, $course, $context) {
    global $DB;

    // Show nothing to users who may not post the course's grades.
    if (!has_capability('local/pg_oce:postgrades', $context)) {
        return;
    }

    // Show nothing in courses that are in neither program.
    if (\local_pg_oce\programs::course_program($course) === null) {
        return;
    }

    // Show nothing in courses that are not mapped to an OCE section, since they have no one to post.
    if (!$DB->record_exists('enrol_oce_sections', ['courseid' => $course->id])) {
        return;
    }

    // Build the link to the course's post grades page.
    $node = navigation_node::create(
        get_string('postgrades', 'local_pg_oce'),
        new moodle_url('/local/pg_oce/postgrades.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_pg_oce_postgrades',
        new pix_icon('i/upload', '')
    );

    // Put the link in the Participants menu, or in the course administration menu when there is none.
    $usersnode = $navigation->get('users');
    if ($usersnode) {
        $usersnode->add_node($node);
    } else {
        $navigation->add_node($node);
    }
}
