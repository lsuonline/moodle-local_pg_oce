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
 * Shows the "Post grades to OCE" page for one course.
 *
 * A GET request shows the course's program, its tagged final, how many grades each button would send, and a link
 * to the course's submission history for users who may read it. Only a POST request with a valid sesskey posts the
 * recent grades, or every grade for users who have local/pg_oce:postall, and streams the run log to the page. Each
 * button carries a key for what its preview was based on, and a press whose preview is stale posts nothing and shows
 * a fresh preview instead.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Load Moodle.
require(__DIR__ . '/../../config.php');

use local_pg_oce\poster;
use local_pg_oce\programs;

// Read the course, and which button was pressed, if any.
$courseid = required_param('courseid', PARAM_INT);
$mode = optional_param('mode', '', PARAM_ALPHA);
$previewkey = optional_param('previewkey', '', PARAM_ALPHANUM);

// Load the course and its context, or stop when the course does not exist.
$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$context = context_course::instance($course->id);

// Require a login to the course and the right to post its recent grades.
require_login($course);
require_capability('local/pg_oce:postgrades', $context);

// Check whether the user may also post every grade, which only site administrators can by default.
$canpostall = has_capability('local/pg_oce:postall', $context);

// Build the page's address and title.
$url = new moodle_url('/local/pg_oce/postgrades.php', ['courseid' => $course->id]);
$title = get_string('postgrades', 'local_pg_oce');

// Set up the page in the course, with the course's name as the heading.
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($title . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add($title, $url);

// Decide whether this request runs a posting, which needs a known button sent by POST, a valid sesskey and the right
// to press it, so a link or an image can never start a run.
$run = in_array($mode, ['recent', 'all'], true) && data_submitted() && confirm_sesskey()
    && ($mode === 'recent' || $canpostall);

// Find the course's program, which the preview key depends on.
$program = programs::course_program($course);

// Refuse a press whose preview is stale, because a setting or the course's tagged final changed since it was shown.
$stale = false;
if ($run && ($program === null || !hash_equals(poster::preview_key($course->id, $program), $previewkey))) {
    $run = false;
    $stale = true;
}

// Let the user's other pages load while the run waits on the API, since the run needs nothing from the session.
if ($run) {
    \core\session\manager::write_close();
}

// Start the page.
echo $OUTPUT->header();
echo $OUTPUT->heading($title);

// Stop when the course is in neither program.
if ($program === null) {
    echo $OUTPUT->notification(get_string('notprogramcourse', 'local_pg_oce'), 'warning');
    echo $OUTPUT->continue_button(new moodle_url('/course/view.php', ['id' => $course->id]));
    echo $OUTPUT->footer();
    exit;
}

// Explain the course's program, its look-back window and, for PD, its pass threshold.
$tagid = programs::final_tagid();
$a = (object) [
    'program' => get_string('program_' . $program, 'local_pg_oce'),
    'days' => programs::days_prior($program),
    'threshold' => format_float(programs::pass_threshold(), -1),
];
echo html_writer::tag('p', get_string('postgrades_intro_' . $program, 'local_pg_oce', $a));

// Warn when the web service settings would stop every run, naming the setting only to those who can change it, so
// the service's address is not shown to everyone who can post.
$problem = \local_pg_oce\api::settings_problem();
if ($problem !== null) {
    $message = has_capability('moodle/site:config', context_system::instance())
        ? get_string('settingsproblem', 'local_pg_oce', $problem) : get_string('settingsproblem_generic', 'local_pg_oce');
    echo $OUTPUT->notification($message, 'error');
}

// Warn when this course cannot be completed and its program requires completion, since none of its grades can be
// posted until it can.
$completion = \local_pg_oce\output\course_notice::completion_message($course->id);
if ($completion !== null) {
    echo $OUTPUT->notification($completion, 'warning');
}

// Show which activities carry the final tag, or warn when no tag is chosen.
$tagged = [];
if ($tagid <= 0) {
    echo $OUTPUT->notification(get_string('nofinaltag', 'local_pg_oce'), 'error');
} else {
    // Find the course modules in this course that carry the tag.
    $modinfo = get_fast_modinfo($course);
    $sql = "SELECT ti.itemid
              FROM {tag_instance} ti
        INNER JOIN {course_modules} cm ON cm.id = ti.itemid
             WHERE ti.tagid = :tagid
               AND ti.component = :component
               AND ti.itemtype = :itemtype
               AND cm.course = :courseid";
    $params = [
        'tagid' => $tagid,
        'component' => programs::TAG_COMPONENT,
        'itemtype' => programs::TAG_ITEMTYPE,
        'courseid' => $course->id,
    ];
    $cmids = $DB->get_fieldset_sql($sql, $params);

    // Name each tagged activity that is not being deleted, with a link when it has a page.
    foreach ($cmids as $cmid) {
        $cm = $modinfo->cms[$cmid] ?? null;
        if ($cm && !$cm->deletioninprogress) {
            $tagged[] = $cm->url
                ? html_writer::link($cm->url, format_string($cm->name, true, ['context' => $cm->context]))
                : format_string($cm->name, true, ['context' => $cm->context]);
        }
    }

    // Show the one final, or warn when there is none or more than one.
    $tagname = s($DB->get_field('tag', 'rawname', ['id' => $tagid]));
    if (count($tagged) === 1) {
        echo html_writer::tag('p', get_string('finalfound', 'local_pg_oce', $tagname) . ' ' . $tagged[0]);
    } else if (!$tagged) {
        echo $OUTPUT->notification(get_string('finalnone', 'local_pg_oce', $tagname), 'warning');
    } else {
        echo $OUTPUT->notification(get_string('finalmultiple', 'local_pg_oce', $tagname)
            . html_writer::alist($tagged), 'warning');
    }
}

// Show the preview and the buttons until a run has been confirmed.
if (!$run) {
    // Say why nothing was posted when the press came from a stale preview.
    if ($stale) {
        echo $OUTPUT->notification(get_string('previewstale', 'local_pg_oce'), 'warning');
    }

    // Work out the key for this preview, which each button sends back.
    $key = poster::preview_key($course->id, $program);

    // Count what each button would send, without sending, storing or emailing anything.
    $previews = ['recent' => poster::preview($course->id, false)];
    if ($canpostall) {
        $previews['all'] = poster::preview($course->id, true);
    }

    // Say how many grades each button would send, and why any would be held back.
    foreach ($previews as $which => $counts) {
        echo html_writer::tag('p', get_string('preview_' . $which, 'local_pg_oce', $counts[poster::SEND]));
    }
    foreach ([poster::BLOCKED, poster::INVALID, poster::NOSECTION] as $action) {
        // Take the larger count of the two buttons, since "Post all grades" looks at more learners.
        $largest = 0;
        foreach ($previews as $counts) {
            $largest = max($largest, $counts[$action]);
        }

        // Explain the held back learners or grades, when there are any.
        if ($largest) {
            echo $OUTPUT->notification(get_string('preview_' . $action, 'local_pg_oce', $largest), 'info');
        }
    }

    // Offer the buttons only when the settings work and the course has exactly one tagged final.
    if ($problem === null && count($tagged) === 1) {
        echo html_writer::start_div('d-flex gap-2 mb-3');

        // Offer "Post recent grades" to everyone who can see the page.
        echo $OUTPUT->single_button(
            new moodle_url($url, ['mode' => 'recent', 'sesskey' => sesskey(), 'previewkey' => $key]),
            get_string('postrecent', 'local_pg_oce'),
            'post',
            ['type' => single_button::BUTTON_PRIMARY]
        );

        // Offer "Post all grades" only to users who may post every grade.
        if ($canpostall) {
            echo $OUTPUT->single_button(
                new moodle_url($url, ['mode' => 'all', 'sesskey' => sesskey(), 'previewkey' => $key]),
                get_string('postall', 'local_pg_oce'),
                'post'
            );
        }
        echo html_writer::end_div();
    }

    // Link to the course's submission history for those who may read it, and end the page.
    echo \local_pg_oce\output\history::link($context, $course->id);
    echo $OUTPUT->footer();
    exit;
}

// Give the run as much time and memory as it needs.
core_php_time_limit::raise();
raise_memory_limit(MEMORY_EXTRA);

// Run the posting and stream escaped progress lines to the page.
echo html_writer::start_tag('pre', ['class' => 'local-pg-oce-log border p-2 bg-light',
    'style' => 'max-height: 30em; overflow: auto;']);
$report = poster::run_course($course->id, $mode === 'all', true, '\\local_pg_oce\\output\\run_log::print_line');
echo html_writer::end_tag('pre');

// Log who posted the grades and what happened.
$c = $report->counts;
\local_pg_oce\event\grades_posted::create([
    'context' => $context,
    'other' => [
        'program' => $program,
        'mode' => $mode,
        'posted' => $c['posted'],
        'failed' => $c['failed'] + $c['invalid'] + $c['badrequest'] + $c['notfound'] + $c['notenrolled'] + $c['unsent'],
    ],
])->trigger();

// Show a summary of the run, as a warning when anything went wrong.
$summary = get_string('postdone', 'local_pg_oce', (object) [
    'candidates' => $c['candidates'],
    'posted' => $c['posted'],
    'exists' => $c['exists'],
    'problems' => $c['failed'] + $c['invalid'] + $c['badrequest'] + $c['notfound'] + $c['notenrolled'] + $c['unsent'],
    'elapsed' => $report->elapsed(),
]);
echo $OUTPUT->notification($summary, $report->errors ? 'warning' : 'success');

// Say why sending stopped early, when it did.
if ($report->aborted !== '') {
    echo $OUTPUT->notification(get_string('runstopped', 'local_pg_oce', s($report->aborted)), 'error');
}

// Link to the course's submission history for those who may read it, offer a way back to the page, and end it.
echo \local_pg_oce\output\history::link($context, $course->id);
echo $OUTPUT->continue_button($url);
echo $OUTPUT->footer();
