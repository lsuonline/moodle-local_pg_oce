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
 * Emails the chosen recipients, or the site administrators, about grade submissions OCE refused (400) or did not find (404).
 *
 * These are problems someone has to fix, such as a grade letter OCE does not accept, a section's grading scheme, a
 * date in the wrong format, or a section OCE does not know. Each entry names the course, section, program, source,
 * HTTP status, OCE's code and reason and OCE's request id, and links to the submission in the protected history.
 * The learner's name, learner id and grade are left out of the email, since email leaves Moodle's access checks;
 * a recipient allowed to see the history follows the link to see them. An email that cannot be delivered to a
 * recipient is queued again for that recipient alone.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifier {
    /** @var int The most submissions listed in one email. */
    public const PER_EMAIL = 100;

    /** @var string[] The settings that choose who gets each audit email. */
    public const RECIPIENT_SETTINGS = ['finalsrecipients', 'completionrecipients', 'refusalsrecipients'];

    /**
     * Returns the active users chosen in a recipient setting, or the site administrators when there are none.
     *
     * @param string $setting The setting's name, such as finalsrecipients.
     * @return \stdClass[] The recipients, keyed by user id.
     */
    public static function recipients(string $setting): array {
        global $DB;

        // Read the chosen users who are neither deleted nor suspended.
        $users = [];
        $ids = self::parse_ids((string) get_config('local_pg_oce', $setting));
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'uid');
            $users = $DB->get_records_select('user', "id $insql AND deleted = 0 AND suspended = 0", $params);
        }

        // Fall back to the site administrators when no one usable is chosen.
        return $users ?: get_admins();
    }

    /**
     * Removes a user from every recipient setting.
     *
     * @param int $userid The user id.
     */
    public static function forget_recipient(int $userid): void {

        // Save each setting without the user, when it had them.
        foreach (self::RECIPIENT_SETTINGS as $setting) {
            $ids = self::parse_ids((string) get_config('local_pg_oce', $setting));
            $kept = array_values(array_diff($ids, [$userid]));
            if ($kept !== $ids) {
                set_config($setting, implode(',', $kept), 'local_pg_oce');
            }
        }
    }

    /**
     * Turns user ids separated by commas into a list of unique positive numbers, in their order.
     *
     * @param string $value The ids separated by commas.
     * @return int[] The ids.
     */
    public static function parse_ids(string $value): array {

        // Keep each positive id once.
        $ids = [];
        foreach (explode(',', $value) as $part) {
            $id = (int) trim($part);
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        // Return the ids.
        return $ids;
    }

    /**
     * Emails each refused-grade recipient about some refused submissions, queueing a retry for each one it cannot reach.
     *
     * @param int[] $ids The ids of the submissions in the postings table.
     * @return \stdClass The outcome, with sent (recipients who got every email) and queued (recipients whose email was
     *     queued to be tried again).
     */
    public static function email_refusals(array $ids): \stdClass {

        // Count the recipients reached now and those left for a retry.
        $outcome = (object) ['sent' => 0, 'queued' => 0];

        foreach (self::recipients('refusalsrecipients') as $recipient) {
            // Send the recipient every chunk, and remember the chunks that did not go out.
            $missed = [];
            foreach (array_chunk($ids, self::PER_EMAIL) as $chunk) {
                if (!self::deliver($recipient, $chunk)) {
                    $missed = array_merge($missed, $chunk);
                }
            }

            // Count a recipient who got everything.
            if (!$missed) {
                $outcome->sent++;
                continue;
            }

            // Queue the missed submissions for this recipient alone, so no grade is ever sent again to resend mail.
            $task = new task\retry_refusals();
            $task->set_custom_data(['userid' => (int) $recipient->id, 'postingids' => array_map('intval', $missed)]);
            \core\task\manager::queue_adhoc_task($task);
            $outcome->queued++;
        }

        // Return how many recipients were reached or queued.
        return $outcome;
    }

    /**
     * Emails one recipient about some refused submissions, read again from the history.
     *
     * Submissions deleted since, such as with their course, are left out, and nothing is sent when none are left.
     *
     * @param \stdClass $recipient The recipient.
     * @param int[] $ids The ids of the submissions, at most PER_EMAIL of them.
     * @return bool True when the email was sent or there was nothing left to send.
     */
    public static function deliver(\stdClass $recipient, array $ids): bool {
        global $DB;

        // Send nothing for no submissions.
        if (!$ids) {
            return true;
        }

        // Read surviving submissions with course names and section codes, and nothing about learners.
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'pid');
        [$codesql, $codeparams] = $DB->get_in_or_equal([400, 404], SQL_PARAMS_NAMED, 'http');
        $sql = "SELECT p.id, p.courseid, p.sectionid, p.program, p.source, p.httpcode, p.errorcode, p.message,
                       p.requestid, p.timecreated, c.fullname AS coursename, s.course_code, s.section_number
                  FROM {local_pg_oce_postings} p
            INNER JOIN {course} c ON c.id = p.courseid
            LEFT JOIN  {enrol_oce_sections} s ON s.sectionid = p.sectionid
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
        return (bool) email_to_user($recipient, \core_user::get_noreply_user(), $subject, $text, $html);
    }
}
