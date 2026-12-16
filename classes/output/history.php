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

/**
 * Builds the pages of a course's OCE grade submission history and each submission's response log.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class history {

    /**
     * Checks whether a user may read a course's submission history.
     *
     * Reading it needs local/pg_oce:viewhistory and moodle/grade:viewall, since it shows every learner's grade.
     *
     * @param \context $context The course context.
     * @return bool True when the current user may read it.
     */
    public static function can_view(\context $context): bool {

        // Require both capabilities.
        return has_capability('local/pg_oce:viewhistory', $context) && has_capability('moodle/grade:viewall', $context);
    }

    /**
     * Builds the link to a course's submission history, for users who may read it.
     *
     * @param \context $context The course context.
     * @param int $courseid The course id.
     * @return string The link, or an empty string.
     */
    public static function link(\context $context, int $courseid): string {

        // Show nothing to users who may not read the history.
        if (!self::can_view($context)) {
            return '';
        }

        // Link to the history.
        $url = new \moodle_url('/local/pg_oce/history.php', ['courseid' => $courseid]);
        return \html_writer::tag('p', \html_writer::link($url, get_string('history_view', 'local_pg_oce')), ['class' => 'mt-3']);
    }

    /**
     * Builds one page of a course's grade submissions, newest first.
     *
     * Each submission is its own row, so a learner who was sent more than once shows each try, and each row links to
     * that submission's response log.
     *
     * @param int $courseid The course id.
     * @param int $page The page number, from 0.
     * @param int $perpage The number of submissions on a page.
     * @return string The paging bar and table, or a line saying there are none.
     */
    public static function table(int $courseid, int $page, int $perpage): string {
        global $DB, $OUTPUT;

        // Count the course's submissions, and say so when there are none.
        $total = $DB->count_records('local_pg_oce_postings', ['courseid' => $courseid]);
        if (!$total) {
            return \html_writer::tag('p', get_string('history_none', 'local_pg_oce'));
        }

        // Read one page of submissions with each learner's name fields and each section's code and number.
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $sql = "SELECT p.*, s.course_code, s.section_number, $namefields
                  FROM {local_pg_oce_postings} p
                  JOIN {user} u ON u.id = p.userid
             LEFT JOIN {enrol_oce_sections} s ON s.sectionid = p.sectionid
                 WHERE p.courseid = :courseid
              ORDER BY p.timemodified DESC, p.id DESC";
        $rows = $DB->get_records_sql($sql, ['courseid' => $courseid], $page * $perpage, $perpage);

        // Name the columns.
        $table = new \html_table();
        $table->head = [
            get_string('history_time', 'local_pg_oce'),
            get_string('history_learner', 'local_pg_oce'),
            get_string('history_section', 'local_pg_oce'),
            get_string('history_grade', 'local_pg_oce'),
            get_string('history_completion', 'local_pg_oce'),
            get_string('history_source', 'local_pg_oce'),
            get_string('history_status', 'local_pg_oce'),
            get_string('history_message', 'local_pg_oce'),
            get_string('history_attempts', 'local_pg_oce'),
            get_string('history_requestid', 'local_pg_oce'),
        ];

        // Add one row per submission, escaping every value that came from Moodle or the API.
        foreach ($rows as $row) {

            // Link the time to the submission's response log.
            $logurl = new \moodle_url('/local/pg_oce/history.php', ['courseid' => $courseid, 'postingid' => $row->id]);

            $table->data[] = [
                \html_writer::link($logurl, userdate($row->timemodified)),
                s(fullname($row)),
                s(self::section_label($row)),
                s($row->grade),
                s($row->completion_date),
                self::source_name($row->source),
                self::status_name($row->status),
                s((string) $row->message),
                (int) $row->attempts,
                s((string) $row->requestid),
            ];
        }

        // Return the paging bar and the table.
        $baseurl = new \moodle_url('/local/pg_oce/history.php', ['courseid' => $courseid]);
        return $OUTPUT->paging_bar($total, $page, $perpage, $baseurl) . \html_writer::table($table)
            . $OUTPUT->paging_bar($total, $page, $perpage, $baseurl);
    }

    /**
     * Builds the details of one submission and the response log of every request sent for it.
     *
     * @param \stdClass $posting The submission, with the learner's name fields.
     * @return string The details and the log.
     */
    public static function response_log(\stdClass $posting): string {
        global $DB;

        // Describe the submission, escaping every value that came from Moodle or the API.
        $details = new \html_table();
        $details->attributes['class'] = 'generaltable w-auto';
        $details->data = [
            [get_string('history_learner', 'local_pg_oce'), s(fullname($posting))],
            [get_string('history_learnerid', 'local_pg_oce'), s((string) $posting->learnerid)],
            [get_string('history_section', 'local_pg_oce'), s(self::section_label($posting))],
            [get_string('history_program', 'local_pg_oce'), s(strtoupper($posting->program))],
            [get_string('history_grade', 'local_pg_oce'), s($posting->grade)],
            [get_string('history_completion', 'local_pg_oce'), s($posting->completion_date)],
            [get_string('history_ocestored', 'local_pg_oce'),
                s(trim(($posting->oce_grade ?? '') . ' ' . ($posting->oce_completion_date ?? '')))],
            [get_string('history_source', 'local_pg_oce'), self::source_name($posting->source)],
            [get_string('history_status', 'local_pg_oce'), self::status_name($posting->status)],
            [get_string('history_message', 'local_pg_oce'), s((string) $posting->message)],
            [get_string('history_time', 'local_pg_oce'), userdate($posting->timecreated)],
        ];

        // Read every request sent for the submission, in order.
        $attempts = $DB->get_records('local_pg_oce_attempts', ['postingid' => $posting->id], 'attempt ASC, id ASC');

        // Say so when nothing was sent, such as for a grade refused before sending or a submission from before 0.4.0.
        $out = \html_writer::table($details) . \html_writer::tag('h3', get_string('responselog', 'local_pg_oce'));
        if (!$attempts) {
            return $out . \html_writer::tag('p', get_string('responselog_none', 'local_pg_oce'));
        }

        // Show one row per request, with the documented fields of OCE's answer.
        $log = new \html_table();
        $log->head = [
            get_string('responselog_attempt', 'local_pg_oce'),
            get_string('history_time', 'local_pg_oce'),
            get_string('responselog_http', 'local_pg_oce'),
            get_string('responselog_code', 'local_pg_oce'),
            get_string('history_message', 'local_pg_oce'),
            get_string('history_requestid', 'local_pg_oce'),
            get_string('responselog_bodyrequestid', 'local_pg_oce'),
            get_string('responselog_returned', 'local_pg_oce'),
        ];
        foreach ($attempts as $a) {

            // Show the fields of a 200 answer together.
            $returned = '';
            if ($a->oce_sectionid !== null || $a->oce_grade !== null) {
                $returned = 'section_id ' . (int) $a->oce_sectionid . ', student_number ' . ($a->oce_student_number ?? '')
                    . ', grade ' . ($a->oce_grade ?? '') . ', completion_date ' . ($a->oce_completion_date ?? '');
            }

            $log->data[] = [
                (int) $a->attempt,
                userdate($a->timesent),
                (int) $a->httpcode,
                s((string) $a->errorcode),
                s((string) $a->detail),
                s((string) $a->requestid),
                s((string) $a->bodyrequestid),
                s($returned),
            ];
        }

        // Return the details and the log.
        return $out . \html_writer::table($log);
    }

    /**
     * Names a submission's section by its course code and number, or by its id when it is no longer synced.
     *
     * @param \stdClass $row The submission, with sectionid, course_code and section_number.
     * @return string The plain text label.
     */
    public static function section_label(\stdClass $row): string {

        // Join the course code and section number, falling back to the id.
        $label = trim(($row->course_code ?? '') . '-' . ($row->section_number ?? ''), '-');
        return $label === '' ? '#' . $row->sectionid : $label;
    }

    /**
     * Names a submission's source in words, naming rows stored before sources were kept.
     *
     * @param string|null $source The stored source.
     * @return string The escaped name.
     */
    public static function source_name(?string $source): string {

        // Use the string for the source, or the escaped stored value when this version does not know it.
        $key = 'source_' . ((string) $source === '' ? 'unknown' : $source);
        return get_string_manager()->string_exists($key, 'local_pg_oce') ? get_string($key, 'local_pg_oce') : s($source);
    }

    /**
     * Names a submission's status in words.
     *
     * @param string $status The stored status.
     * @return string The escaped name.
     */
    public static function status_name(string $status): string {

        // Use the string for the status, or the escaped stored value when this version does not know it.
        $key = 'status_' . $status;
        return get_string_manager()->string_exists($key, 'local_pg_oce') ? get_string($key, 'local_pg_oce') : s($status);
    }
}
