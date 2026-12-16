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
 * Emails the site administrators about grade submissions OCE refused with a 400 or did not find with a 404.
 *
 * These are problems someone has to fix, such as a grade letter OCE does not accept, a section's grading scheme, a
 * date in the wrong format, or a section OCE does not know. Each entry names the course, section, program, source,
 * HTTP status, OCE's code and reason and OCE's request id, and links to the submission in the protected history.
 * The learner's name, learner id and grade are left out of the email, since email leaves Moodle's access checks;
 * an administrator follows the link to see them. An email that cannot be delivered to an administrator is queued
 * again for that administrator alone.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifier {

    /** @var int The most submissions listed in one email. */
    public const PER_EMAIL = 100;

    /**
     * Emails every site administrator about some refused submissions, queueing a retry for each one it cannot reach.
     *
     * @param int[] $ids The ids of the submissions in the postings table.
     * @return \stdClass The outcome, with sent (administrators who got every email) and queued (administrators whose
     *     email was queued to be tried again).
     */
    public static function email_refusals(array $ids): \stdClass {

        // Count the administrators reached now and those left for a retry.
        $outcome = (object) ['sent' => 0, 'queued' => 0];

        foreach (get_admins() as $admin) {

            // Send the administrator every chunk, and remember the chunks that did not go out.
            $missed = [];
            foreach (array_chunk($ids, self::PER_EMAIL) as $chunk) {
                if (!self::deliver($admin, $chunk)) {
                    $missed = array_merge($missed, $chunk);
                }
            }

            // Count an administrator who got everything.
            if (!$missed) {
                $outcome->sent++;
                continue;
            }

            // Queue the missed submissions for this administrator alone, so no grade is ever sent again to resend mail.
            $task = new task\retry_refusals();
            $task->set_custom_data(['adminid' => (int) $admin->id, 'postingids' => array_map('intval', $missed)]);
            \core\task\manager::queue_adhoc_task($task);
            $outcome->queued++;
        }

        // Return how many administrators were reached or queued.
        return $outcome;
    }

    /**
     * Emails one administrator about some refused submissions, read again from the history.
     *
     * Submissions deleted since, such as with their course, are left out, and nothing is sent when none are left.
     *
     * @param \stdClass $admin The administrator.
     * @param int[] $ids The ids of the submissions, at most PER_EMAIL of them.
     * @return bool True when the email was sent or there was nothing left to send.
     */
    public static function deliver(\stdClass $admin, array $ids): bool {
        global $DB;

        // Send nothing for no submissions.
        if (!$ids) {
            return true;
        }

        // Read the submissions that still exist, with each course's name and each section's code, and nothing about
        // the learner.
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'pid');
        [$codesql, $codeparams] = $DB->get_in_or_equal([400, 404], SQL_PARAMS_NAMED, 'http');
        $sql = "SELECT p.id, p.courseid, p.sectionid, p.program, p.source, p.httpcode, p.errorcode, p.message,
                       p.requestid, p.timecreated, c.fullname AS coursename, s.course_code, s.section_number
                  FROM {local_pg_oce_postings} p
                  JOIN {course} c ON c.id = p.courseid
             LEFT JOIN {enrol_oce_sections} s ON s.sectionid = p.sectionid
                 WHERE p.id $insql
                   AND p.httpcode $codesql
              ORDER BY c.fullname, p.sectionid, p.id";
        $rows = $DB->get_records_sql($sql, $params + $codeparams);

        // Report success when nothing is left to send.
        if (!$rows) {
            return true;
        }

        // Start both bodies with what the email is about.
        $intro = get_string('refusals_intro', 'local_pg_oce');
        $text = $intro . "\n\n";
        $items = '';

        foreach ($rows as $row) {

            // Link to the submission in the course's history, which checks the reader's access.
            $url = (new \moodle_url('/local/pg_oce/history.php', ['courseid' => $row->courseid, 'postingid' => $row->id]))
                ->out(false);

            // Describe the submission without the learner's name, learner id or grade.
            $context = \context_course::instance($row->courseid);
            $label = trim(($row->course_code ?? '') . '-' . ($row->section_number ?? ''), '-');
            $sourcekey = 'source_' . ((string) $row->source === '' ? 'unknown' : $row->source);
            $a = (object) [
                'course' => format_string($row->coursename, true, ['context' => $context]),
                'courseid' => $row->courseid,
                'section' => ($label === '' ? '' : "$label ") . '#' . $row->sectionid,
                'program' => strtoupper($row->program),
                'source' => get_string_manager()->string_exists($sourcekey, 'local_pg_oce')
                    ? get_string($sourcekey, 'local_pg_oce') : $row->source,
                'time' => userdate($row->timecreated),
                'status' => $row->httpcode,
                'code' => (string) $row->errorcode,
                'detail' => (string) $row->message,
                'requestid' => (string) $row->requestid,
            ];

            // Describe the submission the same way in both bodies, with the text body's link on its own line.
            $line = get_string('refusals_item', 'local_pg_oce', $a);
            $text .= '* ' . $a->course . "\n  " . $line . "\n  " . $url . "\n\n";
            $items .= \html_writer::tag('li', \html_writer::link($url, s($a->course)) . \html_writer::empty_tag('br')
                . s($line));
        }

        // Finish the HTML body with the list.
        $html = \html_writer::tag('p', s($intro)) . \html_writer::tag('ul', $items);

        // Name the site and the number of submissions in the subject.
        $subject = get_string('refusals_subject', 'local_pg_oce', (object) [
            'site' => format_string(get_site()->shortname),
            'count' => count($rows),
        ]);

        // Send the email from the no-reply address, and report whether it went out.
        return (bool) email_to_user($admin, \core_user::get_noreply_user(), $subject, $text, $html);
    }
}
