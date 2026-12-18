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

namespace local_pg_oce\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Describes and exports the grade postings the plugin stores, and the data it sends to OCE.
 *
 * Postings are stored per course, so each posting belongs to its course's context.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string The postings table. */
    private const TABLE = 'local_pg_oce_postings';

    /**
     * Describes the stored and sent data.
     *
     * @param collection $collection The collection to add to.
     * @return collection The collection.
     */
    public static function get_metadata(collection $collection): collection {

        // Describe each stored field of the postings table with its language string.
        $fields = [];
        foreach (
            ['userid', 'courseid', 'sectionid', 'learnerid', 'grade', 'completion_date', 'source', 'status', 'message',
                'attempts', 'timecreated'] as $field
        ) {
            $fields[$field] = "privacy:metadata:postings:$field";
        }
        $collection->add_database_table(self::TABLE, $fields, 'privacy:metadata:postings');

        // Describe each stored field of the attempts table, which holds OCE's answer to each request.
        $fields = [];
        foreach (
            ['postingid', 'attempt', 'timesent', 'httpcode', 'errorcode', 'detail', 'requestid', 'oce_student_number',
                'oce_grade', 'oce_completion_date'] as $field
        ) {
            $fields[$field] = "privacy:metadata:attempts:$field";
        }
        $collection->add_database_table(\local_pg_oce\poster::ATTEMPTS_TABLE, $fields, 'privacy:metadata:attempts');

        // Describe the data that is sent to the OCE registration system.
        $collection->add_external_location_link('oce', [
            'learnerid' => 'privacy:metadata:oce:learnerid',
            'grade' => 'privacy:metadata:oce:grade',
            'completion_date' => 'privacy:metadata:oce:completion_date',
        ], 'privacy:metadata:oce');

        // Return the collection with both descriptions added.
        return $collection;
    }

    /**
     * Returns the course contexts that have postings for a user.
     *
     * @param int $userid The user id.
     * @return contextlist The contexts.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {

        // Find the context of each course where the user has a posting.
        $contextlist = new contextlist();
        $sql = "SELECT ctx.id
                  FROM {context} ctx
            INNER JOIN {local_pg_oce_postings} p ON p.courseid = ctx.instanceid AND ctx.contextlevel = :level
                 WHERE p.userid = :userid";
        $contextlist->add_from_sql($sql, ['level' => CONTEXT_COURSE, 'userid' => $userid]);

        // Return the contexts.
        return $contextlist;
    }

    /**
     * Adds the users who have postings in a course context.
     *
     * @param userlist $userlist The user list to add to.
     */
    public static function get_users_in_context(userlist $userlist) {

        // Look only in course contexts, since postings belong to courses.
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }

        // Add every user with a posting in the course.
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {local_pg_oce_postings} WHERE courseid = :courseid",
            ['courseid' => $context->instanceid]
        );
    }

    /**
     * Exports a user's postings in each approved course context.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        // Export the user's postings course by course.
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            // Skip any context that is not a course.
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }

            // Read the user's submissions in the course, in section order and then in the order they were made.
            $rows = $DB->get_records(self::TABLE, ['userid' => $userid, 'courseid' => $context->instanceid], 'sectionid, id');

            // Keep each posting's fields that describe the user, with readable times.
            $postings = [];
            foreach ($rows as $row) {
                $postings[] = (object) [
                    'sectionid' => $row->sectionid,
                    'learnerid' => $row->learnerid,
                    'grade' => $row->grade,
                    'completion_date' => $row->completion_date,
                    'source' => $row->source,
                    'status' => $row->status,
                    'message' => $row->message,
                    'attempts' => (int) $row->attempts,
                    'oce_grade' => $row->oce_grade,
                    'oce_completion_date' => $row->oce_completion_date,
                    'timecreated' => \core_privacy\local\request\transform::datetime($row->timecreated),
                    'responses' => self::responses((int) $row->id),
                ];
            }

            // Write the postings under the plugin's name in the course's export.
            if ($postings) {
                writer::with_context($context)->export_data(
                    [get_string('pluginname', 'local_pg_oce')],
                    (object) ['postings' => $postings]
                );
            }
        }
    }

    /**
     * Deletes every posting in a course context.
     *
     * @param \context $context The context.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        // Delete every posting in the course, and nothing for any other kind of context.
        if ($context->contextlevel === CONTEXT_COURSE) {
            \local_pg_oce\poster::delete_postings("courseid = :courseid", ['courseid' => $context->instanceid]);
        }
    }

    /**
     * Deletes a user's postings in the approved course contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        // Delete the user's postings in each approved course.
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel === CONTEXT_COURSE) {
                \local_pg_oce\poster::delete_postings(
                    "userid = :userid AND courseid = :courseid",
                    ['userid' => $userid, 'courseid' => $context->instanceid]
                );
            }
        }
    }

    /**
     * Deletes the postings of the approved users in a course context.
     *
     * @param approved_userlist $userlist The approved users.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        // Delete nothing outside a course, or when no users were approved.
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_COURSE || !$userlist->get_userids()) {
            return;
        }

        // Delete the approved users' postings in the course.
        [$insql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['courseid'] = $context->instanceid;
        \local_pg_oce\poster::delete_postings("courseid = :courseid AND userid $insql", $params);
    }

    /**
     * Returns OCE's answer to each request sent for one submission, for an export.
     *
     * @param int $postingid The submission id.
     * @return \stdClass[] The answers, in the order the requests were sent.
     */
    private static function responses(int $postingid): array {
        global $DB;

        // Read each attempt, with readable times.
        $responses = [];
        foreach ($DB->get_records(\local_pg_oce\poster::ATTEMPTS_TABLE, ['postingid' => $postingid], 'attempt, id') as $a) {
            $responses[] = (object) [
                'attempt' => (int) $a->attempt,
                'timesent' => \core_privacy\local\request\transform::datetime($a->timesent),
                'httpcode' => (int) $a->httpcode,
                'errorcode' => $a->errorcode,
                'detail' => $a->detail,
                'requestid' => $a->requestid,
                'oce_student_number' => $a->oce_student_number,
                'oce_grade' => $a->oce_grade,
                'oce_completion_date' => $a->oce_completion_date,
            ];
        }

        // Return the answers.
        return $responses;
    }
}
