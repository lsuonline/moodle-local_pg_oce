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


namespace local_pg_oce;

/**
 * Finds courses whose learners can never be posted because course completion cannot happen, before anyone waits
 * on a grade that will never go out.
 *
 * Every ODL path needs the learner's course completion, and so does PD when "PD requires course completion" is on.
 * A course of such a program mapped to an OCE section is reported when course completion is turned off for the site
 * or the course, or when the course has no completion criteria, since then no learner can ever complete it.
 * Posting runs warn about these courses in their log, the course page and the post grades page warn the staff who
 * post grades, and the daily audit emails the site administrators one digest of the courses not reported yet. A
 * course is reported again only when its reason changes, and is forgotten once fixed.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_audit {

    /** @var string The table of courses already emailed about. */
    public const TABLE = 'local_pg_oce_complalerts';

    /** @var string Course completion is turned off for the whole site. */
    public const SITE_DISABLED = 'sitedisabled';

    /** @var string Course completion is turned off in the course. */
    public const DISABLED = 'disabled';

    /** @var string Course completion is on, but the course has no completion criteria. */
    public const NO_CRITERIA = 'nocriteria';

    /**
     * Finds the courses mapped to an OCE section, in a program that requires completion, that no learner can complete.
     *
     * @param int|null $courseid The only course to check, or null for every mapped course.
     * @param string|null $program The only program to check, or null for every program that requires completion.
     * @return array<int,\stdClass> The courses, keyed by id, each with id, fullname, shortname, program and reason.
     */
    public static function problems(?int $courseid = null, ?string $program = null): array {
        global $CFG, $DB;

        // Read the mapped courses, or the one course, with whether completion is on and how many criteria they have.
        $params = ['siteid' => SITEID];
        $only = '';
        if ($courseid !== null) {
            $only = 'AND c.id = :onlycourse';
            $params['onlycourse'] = $courseid;
        }
        $courses = $DB->get_records_sql("SELECT c.id, c.category, c.fullname, c.shortname, c.enablecompletion,
                                                (SELECT COUNT(1)
                                                   FROM {course_completion_criteria} cc
                                                  WHERE cc.course = c.id) AS criteria
                                           FROM {course} c
                                          WHERE c.id <> :siteid
                                            AND EXISTS (SELECT 1 FROM {enrol_oce_sections} s WHERE s.courseid = c.id)
                                                $only", $params);

        // Keep the courses of programs that require completion that no learner can complete, with the reason.
        $problems = [];
        foreach ($courses as $course) {

            // Skip a course in no program, in another program than the one asked for, or in a program that does not
            // require completion.
            $courseprogram = programs::course_program($course);
            if ($courseprogram === null || ($program !== null && $courseprogram !== $program)
                    || !programs::requires_completion($courseprogram)) {
                continue;
            }
            $course->program = $courseprogram;

            // Name the first reason that stops completion: the site setting, the course setting, or no criteria.
            if (empty($CFG->enablecompletion)) {
                $reason = self::SITE_DISABLED;
            } else if (!(int) $course->enablecompletion) {
                $reason = self::DISABLED;
            } else if (!(int) $course->criteria) {
                $reason = self::NO_CRITERIA;
            } else {
                continue;
            }

            // Keep the course with its reason.
            $course->id = (int) $course->id;
            $course->reason = $reason;
            $problems[$course->id] = $course;
        }

        // Return the courses no learner can complete.
        return $problems;
    }

    /**
     * Warns in a run's log about a program's courses, or the one course, that no learner can complete.
     *
     * @param report $report The run report.
     * @param string $program The program being posted.
     * @param int|null $courseid The only course to check, or null for every mapped course in the program.
     */
    public static function check(report $report, string $program, ?int $courseid = null): void {

        // Warn about each course, with its reason.
        foreach (self::problems($courseid, $program) as $id => $course) {
            $report->warn("Course $id ({$course->shortname}): "
                . get_string('completion_' . $course->reason, 'local_pg_oce'));
        }
    }

    /**
     * Emails the site administrators one digest of the courses not reported yet, and forgets the fixed ones.
     *
     * @param report $report The run report.
     * @return array<int,\stdClass> Every course no learner can complete, keyed by id.
     */
    public static function audit(report $report): array {
        global $DB;

        // Find the courses, and what was emailed about them before.
        $courses = self::problems();
        $report->log(count($courses) . " course(s) needing completion that no learner can complete.");
        $alerts = $DB->get_records(self::TABLE, null, '', 'courseid, id, reason');

        // Collect the courses not reported with this reason yet.
        $new = [];
        foreach ($courses as $id => $course) {
            if (($alerts[$id]->reason ?? null) !== $course->reason) {
                $new[$id] = $course;
            }
        }

        // Email the new courses, and remember each one with its reason when the email reached someone.
        if ($new) {
            if (self::email($new)) {
                foreach ($new as $id => $course) {
                    $record = (object) ['courseid' => $id, 'reason' => $course->reason, 'timesent' => time()];
                    if (isset($alerts[$id])) {
                        $record->id = $alerts[$id]->id;
                        $DB->update_record(self::TABLE, $record);
                    } else {
                        $DB->insert_record(self::TABLE, $record);
                    }
                }
                $report->log("Emailed the administrators about " . count($new) . " course(s) no learner can complete.");
            } else {
                $report->error('Could not email any administrator about ' . count($new) . ' course(s) no learner can '
                    . 'complete. They will be tried again on the next audit.');
            }
        }

        // Forget the courses that were fixed, so a new problem is reported again.
        foreach ($alerts as $id => $alert) {
            if (!isset($courses[$id])) {
                $DB->delete_records(self::TABLE, ['id' => $alert->id]);
            }
        }

        // Return every course with a problem, new or not.
        return $courses;
    }

    /**
     * Emails every site administrator one digest of courses no learner can complete, each with its reason and links.
     *
     * @param array<int,\stdClass> $courses The courses, each with id, fullname and reason.
     * @return int The number of administrators emailed.
     */
    private static function email(array $courses): int {

        // List each course with its reason and links to the course and its completion settings.
        $text = get_string('completion_intro', 'local_pg_oce') . "\n\n";
        $items = '';
        foreach ($courses as $id => $course) {
            $name = format_string($course->fullname, true, ['context' => \context_course::instance($id)]);
            $reason = get_string('completion_' . $course->reason, 'local_pg_oce');
            $courseurl = (new \moodle_url('/course/view.php', ['id' => $id]))->out(false);
            $settingsurl = (new \moodle_url('/course/completion.php', ['id' => $id]))->out(false);
            $text .= "* $name\n  $reason\n  $courseurl\n  $settingsurl\n\n";
            $items .= \html_writer::tag('li', \html_writer::link($courseurl, s($name)) . \html_writer::empty_tag('br')
                . s($reason) . ' ' . \html_writer::link($settingsurl, get_string('completion_settings', 'local_pg_oce')));
        }
        $html = \html_writer::tag('p', s(get_string('completion_intro', 'local_pg_oce'))) . \html_writer::tag('ul', $items);

        // Name the site and the number of courses in the subject.
        $subject = get_string('completion_subject', 'local_pg_oce', (object) [
            'site' => format_string(get_site()->shortname),
            'count' => count($courses),
        ]);

        // Send the email to every site administrator from the no-reply address, counting the ones that went out.
        $from = \core_user::get_noreply_user();
        $sent = 0;
        foreach (get_admins() as $admin) {
            if (email_to_user($admin, $from, $subject, $text, $html)) {
                $sent++;
            }
        }

        // Return how many administrators were emailed.
        return $sent;
    }
}
