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

defined('MOODLE_INTERNAL') || die();

// Load the gradebook functions, which turn a course total into a letter.
require_once($GLOBALS['CFG']->libdir . '/gradelib.php');

// Load the completion constants, which name the activity completion states.
require_once($GLOBALS['CFG']->libdir . '/completionlib.php');

/**
 * Finds the learners whose grades are due to be posted, and works out each grade and completion date.
 *
 * The rules are the D1 plugin's, with two changes. A final activity is any activity that carries the
 * configured tag instead of one with a known name, and a learner must be enrolled through enrol_oce
 * instead of through enrol_d1. A Moodle or OCE enrollment that is past its end date still counts, so a learner who
 * finishes at the last minute and expires before the next run is still posted. A suspended user, a suspended Moodle
 * enrollment, a disabled OCE enrollment method, and a roster row that is dropped, suspended, unenrolled or missing
 * never count, since each of those means the learner left the section rather than ran out of time.
 *
 * ODL learners must have completed the course, with a completion that is not waiting to be recalculated, before
 * anything is posted. They qualify through a tagged assignment or a tagged quiz:
 * - Assignment: the latest submission is submitted, the course is complete, the course total is 0 or more,
 *   and the submission, the course total or the course completion changed in the window. The date is the
 *   submission time.
 * - Quiz: the quiz has a grade of 0 or more, the course is complete, the course total is 0 or more, and
 *   the latest finished attempt, the quiz grade or the course completion changed in the window. The date is the
 *   latest finished attempt, or the quiz grade time when there is none.
 * The grade is the gradebook letter for the course total. Counting the completion time in the window means a
 * learner whose course is completed long after they submitted is posted as soon as it is complete.
 *
 * PD learners qualify through any tagged graded activity that is at or above the pass threshold while the
 * course total is too, when the activity's completion, its grade or the course total changed in the window.
 * When "PD requires course completion" is on, they must also have completed the course, as ODL learners must,
 * and the completion time counts in the window too. The grade is always Pass, and the date is the activity's
 * completion time, or its grade time when it has no completion.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class selector {
    /** @var string The grade posted for a PD learner who passed. */
    public const PASS = 'Pass';

    /** @var int The most course ids sent in one roster query. */
    private const CHUNK = 500;

    /** @var string[] The roster statuses that mean the learner left the section, which never let a grade be posted. */
    public const REFUSED_STATUSES = ['suspended', 'unenrolled', 'unenroll', 'dropped', 'missing', ''];

    /** @var string The roster status OCE may give a learner whose enrollment ran out, which still lets a grade be posted. */
    public const EXPIRED_STATUS = 'expired';

    /** @var array<int,\grade_item> The course total grade items read so far, keyed by course id. */
    private static array $items = [];

    /**
     * Finds the learners who qualify, with their grade and completion time.
     *
     * @param string $program The program, which is programs::ODL or programs::PD.
     * @param int|null $since The earliest change time that counts, or null to look at all time.
     * @param int|null $courseid The only course to look at, or null for every course in the program.
     * @param int|null $tagid The final tag id, or null to use the setting.
     * @return array<string,\stdClass> The candidates keyed by "courseid:userid", each with courseid, userid, cmid
     *     (the tagged final), grade and finaltime.
     */
    public static function candidates(string $program, ?int $since, ?int $courseid = null, ?int $tagid = null): array {

        // Gather everything the queries need into one object, so it can be passed along in one piece.
        $query = (object) [
            'program' => $program,
            'since' => $since,
            'courseid' => $courseid,
            'tagid' => $tagid ?? programs::final_tagid(),
            'categories' => programs::categories($program),
        ];

        // Find no one when the program has no categories or there is no final tag.
        if (!$query->categories || $query->tagid <= 0) {
            return [];
        }

        // Run the program's own queries.
        $found = $program === programs::ODL ? self::odl($query) : self::pd($query);

        // Drop courses whose names exclude them from the program.
        $candidates = [];
        foreach ($found as $key => $candidate) {
            if (!programs::excluded($program, $candidate)) {
                $candidates[$key] = $candidate;
            }
        }

        // Return the learners who qualify.
        return $candidates;
    }

    /**
     * Finds every OCE section each candidate is enrolled in, or was until their enrollment expired.
     *
     * @param \stdClass[] $candidates The candidates keyed by "courseid:userid".
     * @return array<string,\stdClass[]> The sections keyed the same way, each with sectionid, learnerid,
     *     grading_scheme and label.
     */
    public static function sections(array $candidates): array {

        // Collect the candidates' courses, since the roster rows are looked up by course.
        $courseids = self::courseids($candidates);
        $sections = [];

        // Look the courses up in chunks, so no single query gets too many parameters.
        foreach (array_chunk($courseids, self::CHUNK) as $chunk) {
            foreach (self::roster($chunk) as $key => $list) {
                // Keep the sections of learners who qualified.
                if (isset($candidates[$key])) {
                    $sections[$key] = $list;
                }
            }
        }

        // Return the sections of each candidate.
        return $sections;
    }

    /**
     * Reads the roster rows that let grades be posted, grouped by learner.
     *
     * This is run when a run is planned, and again just before each batch and each retry, so a learner who is
     * dropped while a run is under way is not posted. A roster row counts when its status is mapped to Enroll or is
     * "expired", whatever its end date, and when the learner's Moodle account and OCE enrollment are both active and
     * the OCE enrollment method is enabled. A row whose status is suspended, unenrolled, dropped or missing never
     * counts, even when its end date has passed.
     *
     * @param int[] $courseids The course ids.
     * @param int[] $userids The only users to read, or an empty array for every user in the courses.
     * @return array<string,\stdClass[]> The sections keyed by "courseid:userid", each with sectionid, learnerid,
     *     grading_scheme and label.
     */
    public static function roster(array $courseids, array $userids = []): array {
        global $DB;

        // Read nothing when there are no courses.
        if (!$courseids) {
            return [];
        }

        // Build the course list, and the values a roster row is compared against.
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cid');
        [$refusedsql, $refusedparams] = $DB->get_in_or_equal(self::REFUSED_STATUSES, SQL_PARAMS_NAMED, 'refused', false);
        $params += $refusedparams + [
            'enroll' => \enrol_oce\statuses::ENROLL,
            'expired' => self::EXPIRED_STATUS,
            'oce' => 'oce',
            'enabled' => ENROL_INSTANCE_ENABLED,
            'active' => ENROL_USER_ACTIVE,
        ];

        // Limit the rows to some users when only they are being checked again.
        $only = '';
        if ($userids) {
            [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
            $only = "AND oe.userid $usersql";
            $params += $userparams;
        }

        // Join each roster row to its learner for the learner id the API knows them by, to its section for the grading
        // scheme, and to the learner's active Moodle account and active OCE enrollment, ignoring both end dates.
        $sql = "SELECT oe.id, oe.courseid, oe.userid, oe.sectionid, l.learnerid,
                       s.grading_scheme, s.course_code, s.section_number
                  FROM {enrol_oce_enrollments} oe
            INNER JOIN {user} u ON u.id = oe.userid AND u.deleted = 0 AND u.suspended = 0
            INNER JOIN {enrol} e ON e.courseid = oe.courseid AND e.enrol = :oce AND e.status = :enabled
            INNER JOIN {user_enrolments} ue ON ue.enrolid = e.id AND ue.userid = oe.userid AND ue.status = :active
            LEFT JOIN  {enrol_oce_statuses} st ON st.status = oe.status
            LEFT JOIN  {enrol_oce_learners} l ON l.learnerid = oe.learnerid
            LEFT JOIN  {enrol_oce_sections} s ON s.sectionid = oe.sectionid
                 WHERE oe.courseid $insql
                   $only
                   AND oe.userid > 0
                   AND oe.sectionid > 0
                   AND LOWER(oe.status) $refusedsql
                   AND (st.action = :enroll OR LOWER(oe.status) = :expired)
              ORDER BY oe.sectionid, oe.id";

        // Read the roster rows one at a time, so a large course does not fill memory.
        $sections = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            // Name the section by its course code and section number, or by its id when both are missing.
            $label = trim(($row->course_code ?? '') . '-' . ($row->section_number ?? ''), '-');

            // Keep one entry per section, even when the learner has two roster rows in it.
            $key = $row->courseid . ':' . $row->userid;
            $sections[$key][(int) $row->sectionid] ??= (object) [
                'sectionid' => (int) $row->sectionid,
                'learnerid' => trim((string) $row->learnerid),
                'grading_scheme' => trim((string) $row->grading_scheme),
                'label' => $label === '' ? '#' . $row->sectionid : $label,
            ];
        }

        // Release the recordset.
        $rs->close();

        // Number each learner's sections from zero.
        foreach ($sections as $key => $list) {
            $sections[$key] = array_values($list);
        }

        // Return the sections of each learner.
        return $sections;
    }

    /**
     * Returns which of some users have a finished course completion that is not waiting to be recalculated.
     *
     * Runs use this just before each batch and each retry, so a grade is never sent for a learner whose completion
     * was removed or is being recalculated after the run was planned.
     *
     * @param int $courseid The course id.
     * @param int[] $userids The user ids.
     * @return array<int,bool> The user ids that have completed the course, as keys.
     */
    public static function completed(int $courseid, array $userids): array {
        global $DB;

        // Find nobody when no users were asked about.
        if (!$userids) {
            return [];
        }

        // Read the users whose completion is finished and settled.
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
        $params['courseid'] = $courseid;
        $done = $DB->get_fieldset_select(
            'course_completions',
            'userid',
            "course = :courseid AND userid $insql AND timecompleted IS NOT NULL AND reaggregate = 0",
            $params
        );

        // Return them as a set.
        return array_fill_keys(array_map('intval', $done), true);
    }

    /**
     * Returns the distinct course ids of some candidates.
     *
     * @param \stdClass[] $candidates The candidates.
     * @return int[] The course ids.
     */
    public static function courseids(array $candidates): array {

        // Key each course id by itself, so each course is listed once.
        $courseids = [];
        foreach ($candidates as $candidate) {
            $courseids[(int) $candidate->courseid] = (int) $candidate->courseid;
        }

        // Return the ids as a plain list.
        return array_values($courseids);
    }

    /**
     * Returns the letter for a course total, exactly as the gradebook shows it.
     *
     * The letter comes from Moodle's own grade formatter, grade_format_gradevalue(), given a copy of the course total
     * item with the learner's own range and the item's display decimals. That is the function LSU's Better Letters
     * changes hook into, so the letter posted is always the letter the learner and the teacher see, with the same
     * course, category or site letters and the same rounding.
     *
     * @param int $courseid The course id.
     * @param float $finalgrade The course total.
     * @param float|null $min The learner's lowest possible course total.
     * @param float|null $max The learner's highest possible course total.
     * @return string The letter, or an empty string when no letter fits.
     */
    public static function letter(int $courseid, float $finalgrade, ?float $min, ?float $max): string {

        // Read the course total item once per course, since every learner in the course shares it.
        if (!isset(self::$items[$courseid])) {
            self::$items[$courseid] = \grade_item::fetch_course_item($courseid);
        }

        // Work on a copy, so one learner's range never changes the next learner's letter.
        $item = clone self::$items[$courseid];

        // Use the learner's own range when they have one, as the gradebook does for hidden or excluded grades.
        if ($min !== null && $max !== null && $max > $min) {
            $item->grademin = $min;
            $item->grademax = $max;
        }

        // Give no letter when the item has no range at all.
        if ((float) $item->grademax <= (float) $item->grademin) {
            return '';
        }

        // Format the total as a letter with the item's own decimals, through the formatter the gradebook uses.
        $letter = grade_format_gradevalue($finalgrade, $item, true, GRADE_DISPLAY_TYPE_LETTER, $item->get_decimals());

        // Turn the formatter's "-" for no matching letter into no letter.
        $letter = trim(strip_tags((string) $letter));
        return $letter === '-' ? '' : $letter;
    }

    /**
     * Forgets the course total items read so far, which the unit tests use between changes to the gradebook.
     */
    public static function reset(): void {

        // Drop every cached item.
        self::$items = [];
    }

    /**
     * Returns a grade as a percentage of its range.
     *
     * @param float $grade The grade.
     * @param float|null $min The lowest possible grade.
     * @param float|null $max The highest possible grade.
     * @return float|null The percentage, or null when the range is missing or empty.
     */
    public static function percent(float $grade, ?float $min, ?float $max): ?float {

        // Treat a missing lowest grade as 0.
        $min = $min ?? 0.0;

        // Give no percentage when the range is missing or empty, rather than dividing by zero.
        if ($max === null || $max <= $min) {
            return null;
        }

        // Work out the percentage, rounded enough to hide floating point noise at the threshold.
        return round(($grade - $min) / ($max - $min) * 100, 5);
    }

    /**
     * Finds ODL learners through tagged assignments and tagged quizzes.
     *
     * @param \stdClass $query The query, with categories, since, courseid and tagid.
     * @return array<string,\stdClass> The candidates.
     */
    private static function odl(\stdClass $query): array {
        global $DB;

        // Start with no candidates, and let both paths add to them.
        $candidates = [];

        // Gather the assignment path, where the date is the submission time.
        [$sql, $params] = self::odl_assign_sql($query);
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            self::add_odl($candidates, $row, (int) $row->finaltime);
        }
        $rs->close();

        // Gather the quiz path, where the date is the latest finished attempt or else the quiz grade time.
        [$sql, $params] = self::odl_quiz_sql($query);
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            $time = $row->timefinish !== null ? (int) $row->timefinish : (int) $row->gradetime;
            self::add_odl($candidates, $row, $time);
        }
        $rs->close();

        // Return the learners who qualified through either path.
        return $candidates;
    }

    /**
     * Adds an ODL row to the candidates, keeping the latest completion time when a learner has several finals.
     *
     * @param array $candidates The candidates, which this adds to.
     * @param \stdClass $row The row, with the course and learner and the course total.
     * @param int $time The completion time this row gives.
     */
    private static function add_odl(array &$candidates, \stdClass $row, int $time): void {

        // Keep only the latest completion time when the learner is already a candidate through another final.
        $key = $row->courseid . ':' . $row->userid;
        if (isset($candidates[$key])) {
            $candidates[$key]->finaltime = max($candidates[$key]->finaltime, $time);
            return;
        }

        // Add the learner with the letter for their course total.
        $candidates[$key] = self::candidate($row, self::letter(
            (int) $row->courseid,
            (float) $row->finalgrade,
            self::nullable_float($row->rawgrademin),
            self::nullable_float($row->rawgrademax)
        ), $time);
    }

    /**
     * Finds PD learners who passed a tagged activity while passing the course.
     *
     * @param \stdClass $query The query, with categories, since, courseid and tagid.
     * @return array<string,\stdClass> The candidates.
     */
    private static function pd(\stdClass $query): array {
        global $DB;

        // Read the pass threshold once for the whole run.
        $threshold = programs::pass_threshold();
        $candidates = [];

        // Read every tagged graded activity of every learner, with the course total beside it.
        [$sql, $params] = self::pd_sql($query);
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            // Keep only rows where both the final activity and the course total reach the threshold.
            $final = self::percent((float) $row->ffinal, self::nullable_float($row->fmin), self::nullable_float($row->fmax));
            $total = self::percent(
                (float) $row->finalgrade,
                self::nullable_float($row->rawgrademin),
                self::nullable_float($row->rawgrademax)
            );
            if ($final === null || $total === null || $final < $threshold || $total < $threshold) {
                continue;
            }

            // Date the pass by the activity's completion, or by its grade when it has no completion.
            $time = ((int) $row->ctime > 0) ? (int) $row->ctime : (int) $row->ftime;

            // Keep the latest date when the learner passed more than one tagged activity.
            $key = $row->courseid . ':' . $row->userid;
            if (isset($candidates[$key])) {
                $candidates[$key]->finaltime = max($candidates[$key]->finaltime, $time);
            } else {
                $candidates[$key] = self::candidate($row, self::PASS, $time);
            }
        }

        // Release the recordset.
        $rs->close();

        // Return the learners who passed.
        return $candidates;
    }

    /**
     * Builds a candidate from a row.
     *
     * @param \stdClass $row The row.
     * @param string $grade The grade.
     * @param int $time The completion time.
     * @return \stdClass The candidate.
     */
    private static function candidate(\stdClass $row, string $grade, int $time): \stdClass {

        // Keep the course names too, because the PD exclusions and the run log use them.
        return (object) [
            'courseid' => (int) $row->courseid,
            'userid' => (int) $row->userid,
            'fullname' => (string) $row->fullname,
            'shortname' => (string) $row->shortname,
            'cmid' => (int) $row->cmid,
            'grade' => $grade,
            'finaltime' => $time,
        ];
    }

    /**
     * Returns the joins every query shares: the course, the OCE enrollment, the tagged module and the course total.
     *
     * @param \stdClass $query The query, with categories, courseid and tagid.
     * @return array The FROM clause, the WHERE conditions and the parameters.
     */
    private static function base(\stdClass $query): array {
        global $DB;

        // Build the category list, and the values the shared joins compare against.
        [$insql, $params] = $DB->get_in_or_equal($query->categories, SQL_PARAMS_NAMED, 'cat');
        $params += [
            'enrol' => 'oce',
            'tagcomponent' => programs::TAG_COMPONENT,
            'tagitemtype' => programs::TAG_ITEMTYPE,
            'tagid' => $query->tagid,
            'courseitem' => 'course',
            'enabled' => ENROL_INSTANCE_ENABLED,
            'active' => ENROL_USER_ACTIVE,
        ];

        // Join each course to its users with an active OCE enrollment and an active account, whatever the enrollment's
        // end date, and to its tagged modules and each user's course total.
        $from = "FROM {course} c
           INNER JOIN {enrol} e ON e.courseid = c.id AND e.enrol = :enrol AND e.status = :enabled
           INNER JOIN {user_enrolments} ue ON ue.enrolid = e.id AND ue.status = :active
           INNER JOIN {user} u ON u.id = ue.userid AND u.deleted = 0 AND u.suspended = 0
           INNER JOIN {course_modules} cm ON cm.course = c.id AND cm.deletioninprogress = 0
           INNER JOIN {modules} m ON m.id = cm.module
           INNER JOIN {tag_instance} ti ON ti.itemid = cm.id AND ti.component = :tagcomponent
                                           AND ti.itemtype = :tagitemtype AND ti.tagid = :tagid
           INNER JOIN {grade_items} gi ON gi.courseid = c.id AND gi.itemtype = :courseitem
           INNER JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.userid = u.id";

        // Limit the courses to the program's categories, and to one course when one was asked for.
        $where = "c.category $insql";
        if ($query->courseid !== null) {
            $where .= " AND c.id = :onlycourse";
            $params['onlycourse'] = $query->courseid;
        }

        // Return the pieces for the program's query to build on.
        return [$from, $where, $params];
    }

    /**
     * Adds a look-back window to a query, as "any of these times is after the start of the window".
     *
     * @param int|null $since The start of the window, or null when there is no window.
     * @param array $columns The time columns.
     * @param array $params The parameters, which this adds to.
     * @return string The condition, or an empty string when there is no window.
     */
    private static function window(?int $since, array $columns, array &$params): string {

        // Add no condition when looking at all time.
        if ($since === null) {
            return '';
        }

        // Compare each time column with the start of the window, each with its own parameter.
        $parts = [];
        foreach (array_values($columns) as $i => $column) {
            $params["since$i"] = $since;
            $parts[] = "$column > :since$i";
        }

        // Let any one of the times put the row in the window.
        return 'AND (' . implode(' OR ', $parts) . ')';
    }

    /**
     * Builds the ODL assignment query, which needs a finished course completion that is not waiting to be recalculated.
     *
     * @param \stdClass $query The query.
     * @return array The SQL and its parameters.
     */
    private static function odl_assign_sql(\stdClass $query): array {

        // Start from the shared joins, and add the values this query compares against.
        [$from, $where, $params] = self::base($query);
        $params += ['assign' => 'assign', 'submitted' => 'submitted'];

        // Count a change to the submission or to the course total as being in the window.
        // Count the course completion time too, so a learner whose course is completed after the window has passed
        // their submission is still posted once it is complete.
        $window = self::window($query->since, ['sub.timemodified', 'gg.timemodified', 'cc.timecompleted'], $params);

        // Find learners whose latest submission to a tagged assignment is submitted, in a completed course,
        // with a course total of 0 or more.
        $sql = "SELECT c.id AS courseid, c.fullname, c.shortname, u.id AS userid, cm.id AS cmid, sub.timemodified AS finaltime,
                       gg.finalgrade, gg.rawgrademin, gg.rawgrademax
                  $from
            INNER JOIN {assign_submission} sub ON sub.assignment = cm.instance AND sub.userid = u.id
                                                  AND sub.status = :submitted AND sub.latest = 1
            INNER JOIN {course_completions} cc ON cc.course = c.id AND cc.userid = u.id
                 WHERE $where
                   AND m.name = :assign
                   AND gg.finalgrade IS NOT NULL
                   AND gg.finalgrade >= 0
                   AND cc.timecompleted IS NOT NULL
                   AND cc.reaggregate = 0
                   $window";

        // Return the query.
        return [$sql, $params];
    }

    /**
     * Builds the ODL quiz query, which needs a finished course completion that is not waiting to be recalculated.
     *
     * @param \stdClass $query The query.
     * @return array The SQL and its parameters.
     */
    private static function odl_quiz_sql(\stdClass $query): array {

        // Start from the shared joins, and add the values this query compares against.
        [$from, $where, $params] = self::base($query);
        $params += ['quiz' => 'quiz', 'moditem' => 'mod', 'finished' => 'finished'];

        // Count a new finished attempt or a change to the quiz grade as being in the window.
        // Count the course completion time too, so a learner whose course is completed after the window has passed
        // their attempt is still posted once it is complete.
        $window = self::window($query->since, ['qa.timefinish', 'qg.timemodified', 'cc.timecompleted'], $params);

        // Find learners with a grade on a tagged quiz, in a completed course, with a course total of 0 or more,
        // along with the time of their latest finished attempt.
        $sql = "SELECT c.id AS courseid, c.fullname, c.shortname, u.id AS userid, cm.id AS cmid, qa.timefinish,
                       qg.timemodified AS gradetime, gg.finalgrade, gg.rawgrademin, gg.rawgrademax
                  $from
            INNER JOIN {grade_items} qgi ON qgi.courseid = c.id AND qgi.itemtype = :moditem
                                            AND qgi.itemmodule = m.name AND qgi.iteminstance = cm.instance
            INNER JOIN {grade_grades} qg ON qg.itemid = qgi.id AND qg.userid = u.id
            INNER JOIN {course_completions} cc ON cc.course = c.id AND cc.userid = u.id
            LEFT JOIN  (SELECT quiz, userid, MAX(timefinish) AS timefinish
                          FROM {quiz_attempts}
                         WHERE state = :finished
                      GROUP BY quiz, userid) qa ON qa.quiz = cm.instance AND qa.userid = u.id
                 WHERE $where
                   AND m.name = :quiz
                   AND qg.finalgrade IS NOT NULL
                   AND qg.finalgrade >= 0
                   AND gg.finalgrade IS NOT NULL
                   AND gg.finalgrade >= 0
                   AND cc.timecompleted IS NOT NULL
                   AND cc.reaggregate = 0
                   $window";

        // Return the query.
        return [$sql, $params];
    }

    /**
     * Builds the PD query, which returns every tagged graded activity with the course total beside it.
     *
     * When PD requires course completion, the query also needs a finished course completion that is not waiting to be
     * recalculated.
     *
     * @param \stdClass $query The query.
     * @return array The SQL and its parameters.
     */
    private static function pd_sql(\stdClass $query): array {
        global $DB;

        // Start from the shared joins, and add the value this query compares against.
        [$from, $where, $params] = self::base($query);
        $params['moditem'] = 'mod';

        // Count an activity as complete whether or not completion also asks for a passing grade.
        [$statesql, $stateparams] = $DB->get_in_or_equal(
            [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS],
            SQL_PARAMS_NAMED,
            'state'
        );
        $params += $stateparams;

        // Count a change to the activity's completion, its grade or the course total as being in the window.
        // Require a finished course completion that is not waiting to be recalculated, when PD requires completion,
        // and then count its time in the window too.
        $completion = '';
        $columns = ['cmc.timemodified', 'fg.timemodified', 'gg.timemodified'];
        if (programs::requires_completion(programs::PD)) {
            $completion = "INNER JOIN {course_completions} cc ON cc.course = c.id AND cc.userid = u.id
                                                                 AND cc.timecompleted IS NOT NULL AND cc.reaggregate = 0";
            $columns[] = 'cc.timecompleted';
        }
        $window = self::window($query->since, $columns, $params);

        // Find every learner's grade on each tagged activity, with its completion and the course total, and leave
        // the threshold to PHP so it can use each grade's own range.
        $sql = "SELECT c.id AS courseid, c.fullname, c.shortname, u.id AS userid, cm.id AS cmid,
                       fg.finalgrade AS ffinal, fg.rawgrademin AS fmin, fg.rawgrademax AS fmax, fg.timemodified AS ftime,
                       cmc.timemodified AS ctime, gg.finalgrade, gg.rawgrademin, gg.rawgrademax
                  $from
            INNER JOIN {grade_items} fgi ON fgi.courseid = c.id AND fgi.itemtype = :moditem
                                            AND fgi.itemmodule = m.name AND fgi.iteminstance = cm.instance
            INNER JOIN {grade_grades} fg ON fg.itemid = fgi.id AND fg.userid = u.id
            LEFT JOIN  {course_modules_completion} cmc ON cmc.coursemoduleid = cm.id AND cmc.userid = u.id
                                                          AND cmc.completionstate $statesql
            $completion
                 WHERE $where
                   AND fg.finalgrade IS NOT NULL
                   AND gg.finalgrade IS NOT NULL
                   $window";

        // Return the query.
        return [$sql, $params];
    }

    /**
     * Turns a database value into a float, keeping null.
     *
     * @param mixed $value The value.
     * @return float|null The float, or null.
     */
    private static function nullable_float(mixed $value): ?float {

        // Keep null as null, so a missing range can be told apart from a range of 0.
        return $value === null ? null : (float) $value;
    }
}
