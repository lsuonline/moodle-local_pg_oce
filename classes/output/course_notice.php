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

namespace local_pg_oce\output;

use local_pg_oce\finals;
use local_pg_oce\programs;

/**
 * Warns the staff who post grades, on a course's main page, when the course has no tagged final or more than one, or
 * when no learner can complete it and its program requires course completion.
 *
 * The warning shows only in courses mapped to an OCE section, and only to users who can post the course's grades.
 * A course with more than one tagged final lists each of them, since its grades are held back until only one is left.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_notice {
    /**
     * Adds the warning to the page's notifications before its headers are sent.
     *
     * @param \core\hook\output\before_http_headers $hook The hook.
     */
    public static function before_http_headers(\core\hook\output\before_http_headers $hook): void {
        global $PAGE;

        // Do nothing during installation or upgrade, or for a visitor who is not logged in.
        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }

        // Do nothing outside a course's main page.
        $context = $PAGE->context;
        if (
            !$context || $context->contextlevel !== CONTEXT_COURSE || (int) $context->instanceid === SITEID
                || !str_starts_with((string) $PAGE->pagetype, 'course-view')
        ) {
            return;
        }

        // Add the warning, when the course needs one.
        $message = self::message((int) $context->instanceid, $context);
        if ($message !== null) {
            \core\notification::add($message, \core\notification::WARNING);
        }
    }

    /**
     * Returns the warning for a course, or null when it needs none or the user may not see it.
     *
     * @param int $courseid The course id.
     * @param \context $context The course context.
     * @return string|null The warning's HTML, with every name escaped, or null.
     */
    public static function message(int $courseid, \context $context): ?string {
        global $DB;

        // Show nothing to users who cannot post the course's grades, or in a course not mapped to an OCE section.
        if (
            !has_capability('local/pg_oce:postgrades', $context)
                || !$DB->record_exists('enrol_oce_sections', ['courseid' => $courseid])
        ) {
            return null;
        }

        // Warn about both problems together when the course has both.
        $messages = array_filter([self::completion_message($courseid), self::final_message($courseid)]);
        return $messages ? implode(\html_writer::empty_tag('br'), $messages) : null;
    }

    /**
     * Returns the warning for a course that no learner can complete when its program requires completion, or null.
     *
     * @param int $courseid The course id.
     * @return string|null The warning's HTML, or null.
     */
    public static function completion_message(int $courseid): ?string {

        // Find whether no learner can complete the course while its program requires completion.
        $problem = \local_pg_oce\completion_audit::problems($courseid)[$courseid] ?? null;
        if ($problem === null) {
            return null;
        }

        // Explain the reason, with a link to the course's completion settings.
        $url = new \moodle_url('/course/completion.php', ['id' => $courseid]);
        return get_string('completion_' . $problem->reason, 'local_pg_oce') . ' '
            . \html_writer::link($url, get_string('completion_settings', 'local_pg_oce'));
    }

    /**
     * Returns the warning for a course with no tagged final or more than one, or null.
     *
     * @param int $courseid The course id.
     * @return string|null The warning's HTML, with every name escaped, or null.
     */
    public static function final_message(int $courseid): ?string {
        global $DB;

        // Show nothing when no final tag is chosen.
        $tagid = programs::final_tagid();
        if ($tagid <= 0) {
            return null;
        }

        // Show nothing when the course has exactly one tagged final.
        $cmids = finals::tagged($courseid, $tagid);
        if (count($cmids) === 1) {
            return null;
        }

        // Name the tag, escaped.
        $tagname = s((string) $DB->get_field('tag', 'rawname', ['id' => $tagid]));

        // Warn that the course has no tagged final.
        if (!$cmids) {
            return get_string('finalnone', 'local_pg_oce', $tagname);
        }

        // List each tagged final with a link, by its formatted name, as the user would see it.
        $modinfo = get_fast_modinfo($courseid);
        $items = [];
        foreach ($cmids as $cmid) {
            $cm = $modinfo->cms[$cmid] ?? null;
            if ($cm) {
                $name = format_string($cm->name, true, ['context' => $cm->context]);
                $items[] = $cm->url ? \html_writer::link($cm->url, $name) : $name;
            }
        }

        // Warn that the course has several tagged finals, which hold back its grades.
        return get_string('finalmultiple', 'local_pg_oce', $tagname) . \html_writer::alist($items);
    }
}
