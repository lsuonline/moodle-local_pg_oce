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
 * Shows a course's OCE grade submission history, and the response log of one submission.
 *
 * Reading it needs local/pg_oce:viewhistory and moodle/grade:viewall in the course, since it shows every learner's
 * grade and learner id.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Load Moodle.
require(__DIR__ . '/../../config.php');

// Read the course, the submission to show, if any, and the page of the list.
$courseid = required_param('courseid', PARAM_INT);
$postingid = optional_param('postingid', 0, PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);

// Load the course and its context, or stop when the course does not exist.
$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$context = context_course::instance($course->id);

// Require a login to the course and both capabilities that reading the history needs.
require_login($course);
require_capability('local/pg_oce:viewhistory', $context);
require_capability('moodle/grade:viewall', $context);

// Build the page's address and title.
$url = new moodle_url('/local/pg_oce/history.php', ['courseid' => $course->id]);
$title = get_string('history', 'local_pg_oce');

// Set up the page in the course, with the course's name as the heading.
$PAGE->set_url($postingid ? new moodle_url($url, ['postingid' => $postingid]) : $url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($title . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add($title, $url);

// Read the submission only from this course, before anything is printed, so a submission id from another course
// stops the page with an error and is never shown here.
$posting = null;
if ($postingid) {
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $posting = $DB->get_record_sql("SELECT p.*, s.course_code, s.section_number, $namefields
                                      FROM {local_pg_oce_postings} p
                                      JOIN {user} u ON u.id = p.userid
                                 LEFT JOIN {enrol_oce_sections} s ON s.sectionid = p.sectionid
                                     WHERE p.id = :id AND p.courseid = :courseid",
        ['id' => $postingid, 'courseid' => $course->id], MUST_EXIST);
}

// Start the page.
echo $OUTPUT->header();
echo $OUTPUT->heading($title);

if ($posting) {

    // Show the submission and its response log, with a way back to the list.
    echo \local_pg_oce\output\history::response_log($posting);
    echo $OUTPUT->continue_button($url);
} else {

    // Show one page of the course's submissions.
    echo \local_pg_oce\output\history::table($course->id, max(0, $page), 100);
}

// End the page.
echo $OUTPUT->footer();
