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
 * Finds courses whose final activity is ambiguous or missing, and emails about them.
 *
 * A course is reported when it has more than one activity carrying the final tag, or when it is mapped to
 * an OCE section but has no activity carrying the tag. A course with more than one is also blocked, so none of
 * its grades are posted until only one activity carries the tag. Posting runs warn about and block these courses
 * in their own log. The daily audit checks every mapped course whatever its category, emails the site
 * administrators one digest of courses with several tagged finals, and emails the OCE enrollment plugin's contacts
 * once for each course with none. A course is reported again only when its tagged activities change, and it is
 * forgotten once it is fixed.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finals {

    /** @var string The table of courses already reported. */
    public const TABLE = 'local_pg_oce_finalalerts';

    /** @var string The kind of problem where a course has more than one tagged final. */
    public const MULTIPLE = 'multiple';

    /** @var string The kind of problem where an OCE course has no tagged final. */
    public const NONE = 'none';

    /**
     * Finds the courses of a program, or one course, with a final tag problem, and warns about each in the run log.
     *
     * This sends no email, which is left to the daily audit task.
     *
     * @param string $program The program.
     * @param report $report The run report, which gets a warning for each course with a problem.
     * @param int|null $courseid The only course to check, or null for every course in the program.
     * @return array<int,\stdClass> The courses with a problem, keyed by id, each with kind and cmids.
     */
    public static function check(string $program, report $report, ?int $courseid = null): array {

        // Check nothing when there is no final tag or the program has no categories.
        $tagid = programs::final_tagid();
        $categories = programs::categories($program);
        if ($tagid <= 0 || !$categories) {
            return [];
        }

        // Find the courses with a problem.
        $courses = self::problems($program, $tagid, $categories, $courseid);

        // Warn about every problem in the run log.
        foreach ($courses as $id => $course) {
            if ($course->kind === self::MULTIPLE) {
                $report->warn("Course $id ({$course->shortname}) has " . count($course->cmids)
                    . " activities tagged as the final: course module ids " . implode(',', $course->cmids) . ".");
            } else {
                $report->warn("Course $id ({$course->shortname}) is mapped to an OCE section but has no activity "
                    . "tagged as the final.");
            }
        }

        // Return every course with a problem.
        return $courses;
    }

    /**
     * Checks every course mapped to an OCE section, and every course in either program, and emails the problems not
     * yet reported.
     *
     * Mapped courses are checked whatever their category, so a course in a category neither program selects is still
     * caught. Courses with more than one tagged final go to the site administrators in one digest. Each course with
     * no tagged final gets its own email, with only the course's link, to the OCE enrollment plugin's contacts, or to
     * the site administrators when no contact can be found.
     *
     * @param report $report The run report.
     * @return array<int,\stdClass> Every course with a problem, keyed by id, each with kind and cmids.
     */
    public static function audit(report $report): array {
        global $DB;

        // Stop when there is no final tag, since no course can be checked against it. This is only a warning, so the
        // task does not keep retrying until the setting is fixed.
        $tagid = programs::final_tagid();
        if ($tagid <= 0) {
            $report->warn(get_string('nofinaltag', 'local_pg_oce'));
            return [];
        }

        // Check every mapped course, then add the problems of each program's courses that are not mapped.
        $courses = self::mapped_problems($tagid);
        foreach ([programs::ODL, programs::PD] as $program) {
            $categories = programs::categories($program);
            if ($categories) {
                $courses += self::problems($program, $tagid, $categories);
            }
        }
        $report->log(count($courses) . " course(s) with a final tag problem.");

        // Read what was emailed about courses before.
        $alerts = $DB->get_records(self::TABLE, null, '', 'courseid, id, tagid, kind, cmids');

        // Collect the problems that have not been reported in this state, by kind.
        $new = [self::MULTIPLE => [], self::NONE => []];
        foreach ($courses as $id => $course) {

            // Skip a course that was already emailed about with the same kind of problem, activities and tag.
            $alert = $alerts[$id] ?? null;
            $same = $alert && $alert->kind === $course->kind && (string) $alert->cmids === implode(',', $course->cmids)
                && (int) $alert->tagid === $tagid;
            if (!$same) {
                $new[$course->kind][$id] = $course;
            }
        }

        // Email the administrators one digest of the courses with several tagged finals.
        $reported = [];
        if ($new[self::MULTIPLE]) {
            if (self::email($new[self::MULTIPLE], $tagid, get_admins())) {
                $reported += $new[self::MULTIPLE];
                $report->log("Emailed the administrators about " . count($new[self::MULTIPLE])
                    . " course(s) with several tagged finals.");
            } else {
                $report->error('Could not email any administrator about ' . count($new[self::MULTIPLE])
                    . ' course(s) with several tagged finals. They will be tried again on the next audit.');
            }
        }

        // Email the contacts one email for each course with no tagged final.
        $contacts = $new[self::NONE] ? self::contacts($report) : [];
        foreach ($new[self::NONE] as $id => $course) {
            if (self::email([$id => $course], $tagid, $contacts)) {
                $reported[$id] = $course;
            } else {
                $report->error("Could not email anyone about course $id, which has no tagged final. It will be tried "
                    . "again on the next audit.");
            }
        }
        if ($new[self::NONE]) {
            $report->log("Emailed about " . count(array_intersect_key($reported, $new[self::NONE]))
                . " course(s) with no tagged final.");
        }

        // Remember each emailed course and its state, so it is not emailed again until the state changes.
        foreach ($reported as $id => $course) {

            // Describe the state that was emailed.
            $record = (object) [
                'courseid' => $id,
                'tagid' => $tagid,
                'kind' => $course->kind,
                'cmids' => implode(',', $course->cmids),
                'timesent' => time(),
            ];

            // Replace the course's earlier record when it has one, or add one.
            if (isset($alerts[$id])) {
                $record->id = $alerts[$id]->id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $DB->insert_record(self::TABLE, $record);
            }
        }

        // Forget the courses that were reported before but are fixed or no longer checked, so a new problem is
        // reported again.
        foreach ($alerts as $id => $alert) {
            if (!isset($courses[$id])) {
                $DB->delete_records(self::TABLE, ['id' => $alert->id]);
            }
        }

        // Return every course with a problem, new or not.
        return $courses;
    }

    /**
     * Finds every course mapped to an OCE section that has no tagged final or more than one, whatever its category.
     *
     * Hidden and ungraded activities count. Activities being deleted do not.
     *
     * @param int $tagid The final tag id.
     * @return array<int,\stdClass> The courses with a problem, keyed by id, each with id, fullname, shortname, kind
     *     and cmids.
     */
    public static function mapped_problems(int $tagid): array {
        global $DB;

        // Read every existing course mapped to an OCE section, leaving out the front page.
        $courses = $DB->get_records_sql("SELECT DISTINCT c.id, c.fullname, c.shortname
                                           FROM {course} c
                                           JOIN {enrol_oce_sections} s ON s.courseid = c.id
                                          WHERE c.id <> :siteid", ['siteid' => SITEID]);

        // Read the tagged course modules of the courses, in chunks, so no single query gets too many parameters.
        $tagged = [];
        foreach (array_chunk(array_keys($courses), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cid');
            $params += ['tagid' => $tagid, 'component' => programs::TAG_COMPONENT, 'itemtype' => programs::TAG_ITEMTYPE];
            $rs = $DB->get_recordset_sql("SELECT cm.id AS cmid, cm.course AS courseid
                                            FROM {tag_instance} ti
                                            JOIN {course_modules} cm ON cm.id = ti.itemid AND cm.deletioninprogress = 0
                                           WHERE ti.tagid = :tagid
                                             AND ti.component = :component
                                             AND ti.itemtype = :itemtype
                                             AND cm.course $insql
                                        ORDER BY cm.course, cm.id", $params);
            foreach ($rs as $row) {
                $tagged[(int) $row->courseid][] = (int) $row->cmid;
            }
            $rs->close();
        }

        // Keep the courses with no tagged final or more than one.
        $problems = [];
        foreach ($courses as $course) {
            $id = (int) $course->id;
            $cmids = $tagged[$id] ?? [];
            if (count($cmids) !== 1) {
                $course->id = $id;
                $course->kind = $cmids ? self::MULTIPLE : self::NONE;
                $course->cmids = $cmids;
                $problems[$id] = $course;
            }
        }

        // Return the courses with a problem.
        return $problems;
    }

    /**
     * Returns the active users named in the OCE enrollment plugin's contacts setting, or the site administrators.
     *
     * @param report $report The run report, which notes a contact that cannot be found.
     * @return \stdClass[] The recipients, keyed by user id.
     */
    public static function contacts(report $report): array {
        global $CFG, $DB;

        // Read each user name in the setting, which may be separated by commas, semicolons or spaces.
        $recipients = [];
        $setting = trim((string) get_config('enrol_oce', 'contacts'));
        foreach (preg_split('/[\s,;]+/', $setting, -1, PREG_SPLIT_NO_EMPTY) as $username) {

            // Keep an active local user with that user name, and note one that cannot be found.
            $user = $DB->get_record('user', ['username' => \core_text::strtolower($username),
                'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0, 'suspended' => 0]);
            if ($user) {
                $recipients[$user->id] = $user;
            } else {
                $report->warn("The OCE enrollment contact \"$username\" is not an active user.");
            }
        }

        // Fall back to the site administrators when no contact could be found.
        return $recipients ?: get_admins();
    }

    /**
     * Returns the live course modules of a course that carry the final tag, in id order.
     *
     * Runs use this just before each batch and each retry, to check the course still has the same one final.
     *
     * @param int $courseid The course id.
     * @param int $tagid The final tag id.
     * @return int[] The course module ids.
     */
    public static function tagged(int $courseid, int $tagid): array {
        global $DB;

        // List the course's tagged course modules that are not being deleted.
        $sql = "SELECT cm.id
                  FROM {tag_instance} ti
                  JOIN {course_modules} cm ON cm.id = ti.itemid AND cm.deletioninprogress = 0
                 WHERE ti.tagid = :tagid
                   AND ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND cm.course = :courseid
              ORDER BY cm.id";
        $params = ['tagid' => $tagid, 'component' => programs::TAG_COMPONENT, 'itemtype' => programs::TAG_ITEMTYPE,
            'courseid' => $courseid];

        // Return them as plain numbers.
        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Returns the courses whose grades must not be posted, which are those with more than one tagged final.
     *
     * @param array<int,\stdClass> $problems The courses with a problem, from check() or problems().
     * @return int[] The ids of the courses to block.
     */
    public static function blocked(array $problems): array {

        // Keep the courses whose problem is several tagged finals, since no one can tell which one is the final.
        $blocked = [];
        foreach ($problems as $id => $course) {
            if ($course->kind === self::MULTIPLE) {
                $blocked[] = (int) $id;
            }
        }

        // Return their ids.
        return $blocked;
    }

    /**
     * Finds the courses of a program that have more than one tagged final, or that have an OCE section and none.
     *
     * @param string $program The program.
     * @param int $tagid The final tag id.
     * @param int[] $categories The program's category ids.
     * @param int|null $courseid The only course to look at, or null.
     * @return array<int,\stdClass> The courses keyed by id, each with fullname, shortname, kind and the sorted cmids.
     */
    public static function problems(string $program, int $tagid, array $categories, ?int $courseid = null): array {
        global $DB;

        // Read the program's courses, and stop when it has none.
        $courses = self::program_courses($program, $categories, $courseid);
        if (!$courses) {
            return [];
        }

        // Build the category list and the tag values the query compares against.
        [$insql, $params] = $DB->get_in_or_equal($categories, SQL_PARAMS_NAMED, 'cat');
        $params += ['tagid' => $tagid, 'component' => programs::TAG_COMPONENT, 'itemtype' => programs::TAG_ITEMTYPE];

        // Limit the query to one course when one was asked for.
        $only = '';
        if ($courseid !== null) {
            $only = 'AND c.id = :onlycourse';
            $params['onlycourse'] = $courseid;
        }

        // List every live course module that carries the tag in the program's courses, in a fixed order.
        $sql = "SELECT cm.id AS cmid, c.id AS courseid
                  FROM {tag_instance} ti
                  JOIN {course_modules} cm ON cm.id = ti.itemid AND cm.deletioninprogress = 0
                  JOIN {course} c ON c.id = cm.course
                 WHERE ti.tagid = :tagid
                   AND ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND c.category $insql
                   $only
              ORDER BY c.id, cm.id";

        // Group the tagged course modules by course.
        $tagged = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $tagged[(int) $row->courseid][] = (int) $row->cmid;
        }

        // Find which of the program's courses are mapped to an OCE section.
        $mapped = array_flip(array_map('intval', $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {enrol_oce_sections} WHERE courseid > 0')));

        // Sort out the courses with too many tagged finals and the OCE courses with none.
        $problems = [];
        foreach ($courses as $id => $course) {
            $cmids = $tagged[$id] ?? [];
            if (count($cmids) > 1) {

                // Flag a course with several tagged finals, whether or not it is mapped to OCE.
                $problems[$id] = $course;
                $course->kind = self::MULTIPLE;
                $course->cmids = $cmids;
            } else if (!$cmids && isset($mapped[$id])) {

                // Flag an OCE course with no tagged final, since none of its grades can be posted.
                $problems[$id] = $course;
                $course->kind = self::NONE;
                $course->cmids = [];
            }
        }

        // Return the courses with a problem.
        return $problems;
    }

    /**
     * Emails one digest of courses with a final tag problem.
     *
     * Each course gets its full name and link. A course with several tagged finals also gets a link to
     * each of them.
     *
     * @param array<int,\stdClass> $courses The courses, each with id, fullname, kind and cmids.
     * @param int $tagid The final tag id.
     * @param \stdClass[] $recipients The users to email.
     * @return int The number of users emailed.
     */
    public static function email(array $courses, int $tagid, array $recipients): int {
        global $DB;

        // Read the tag's display name for the email.
        $tagname = (string) $DB->get_field('tag', 'rawname', ['id' => $tagid]);

        // Group the courses by kind of problem, with their names and links.
        $groups = [self::MULTIPLE => [], self::NONE => []];
        foreach ($courses as $course) {
            $groups[$course->kind][] = self::describe($course);
        }

        // Build the plain text and HTML bodies side by side.
        $text = '';
        $html = '';
        foreach ($groups as $kind => $described) {

            // Leave out a kind of problem that has no courses.
            if (!$described) {
                continue;
            }

            // Start the group with its heading.
            $heading = get_string("finals_{$kind}_heading", 'local_pg_oce', (object) ['tag' => $tagname,
                'count' => count($described)]);
            $text .= $heading . "\n\n";
            $html .= \html_writer::tag('h3', s($heading));

            // List each course with its link.
            $list = '';
            foreach ($described as $course) {
                $text .= '* ' . $course->name . "\n  " . $course->url . "\n";

                // List each tagged activity under its course, with its type and link.
                $items = '';
                foreach ($course->items as $item) {
                    $label = $item->name . ($item->type !== '' ? " ({$item->type})" : '');
                    $text .= '  - ' . $label . "\n    " . $item->url . "\n";
                    $items .= \html_writer::tag('li', \html_writer::link($item->url, s($label)));
                }

                // End the course in the text body, and add it to the HTML list with its activities nested under it.
                $text .= "\n";
                $list .= \html_writer::tag('li', \html_writer::link($course->url, s($course->name))
                    . ($items !== '' ? \html_writer::tag('ul', $items) : ''));
            }
            $html .= \html_writer::tag('ul', $list);
        }

        // End both bodies with what to do about it.
        $outro = get_string('finals_outro', 'local_pg_oce', (object) ['tag' => $tagname]);
        $text .= $outro . "\n";
        $html .= \html_writer::tag('p', s($outro));

        // Name the site and the number of courses in the subject.
        $subject = get_string('finals_subject', 'local_pg_oce', (object) [
            'site' => format_string(get_site()->shortname),
            'count' => count($courses),
        ]);

        // Send the email to each recipient from the no-reply address, counting the ones that went out.
        $from = \core_user::get_noreply_user();
        $sent = 0;
        foreach ($recipients as $recipient) {
            if (email_to_user($recipient, $from, $subject, $text, $html)) {
                $sent++;
            }
        }

        // Return how many recipients were emailed.
        return $sent;
    }

    /**
     * Returns a course's name and link, and the name, type and link of each of its tagged activities.
     *
     * @param \stdClass $course The course, with id, fullname and cmids.
     * @return \stdClass The description, with name, url and items.
     */
    private static function describe(\stdClass $course): \stdClass {

        // Find the course's context for formatting its name, and its link.
        $context = \context_course::instance($course->id);
        $courseurl = new \moodle_url('/course/view.php', ['id' => $course->id]);
        $items = [];

        // Describe each tagged activity, when the course has any.
        if ($course->cmids) {

            // Read the course's activities as every user would see them, so hidden ones are included.
            $modinfo = get_fast_modinfo($course->id, -1);
            foreach ($course->cmids as $cmid) {

                // Link to the activity, or to its place on the course page when it has no page of its own.
                $cm = $modinfo->cms[$cmid] ?? null;
                $url = ($cm && $cm->url) ? $cm->url : new \moodle_url($courseurl, [], "module-$cmid");

                // Name the activity and its type, or fall back to its id when it cannot be read.
                $items[] = (object) [
                    'name' => $cm ? format_string($cm->name, true, ['context' => $cm->context]) : "Course module $cmid",
                    'type' => $cm ? get_string('modulename', $cm->modname) : '',
                    'url' => $url->out(false),
                ];
            }
        }

        // Return the course's name and link with its activities.
        return (object) [
            'name' => format_string($course->fullname, true, ['context' => $context]),
            'url' => $courseurl->out(false),
            'items' => $items,
        ];
    }

    /**
     * Returns the courses of a program, leaving out the ones its name rules exclude.
     *
     * @param string $program The program.
     * @param int[] $categories The program's category ids.
     * @param int|null $courseid The only course, or null.
     * @return array<int,\stdClass> The courses keyed by id, each with id, fullname and shortname.
     */
    private static function program_courses(string $program, array $categories, ?int $courseid): array {
        global $DB;

        // Build the category list, and limit it to one course when one was asked for.
        [$insql, $params] = $DB->get_in_or_equal($categories, SQL_PARAMS_NAMED, 'cat');
        $only = '';
        if ($courseid !== null) {
            $only = 'AND id = :onlycourse';
            $params['onlycourse'] = $courseid;
        }

        // Read the courses in the program's categories.
        $courses = $DB->get_records_sql("SELECT id, fullname, shortname FROM {course} WHERE category $insql $only",
            $params);

        // Keep the courses the program's name rules do not exclude, keyed by their id as a number.
        $result = [];
        foreach ($courses as $course) {
            if (!programs::excluded($program, $course)) {
                $course->id = (int) $course->id;
                $result[$course->id] = $course;
            }
        }

        // Return the courses.
        return $result;
    }
}
