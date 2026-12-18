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
 * Defines the upgrade steps for the OCE post grades plugin.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin's tables.
 *
 * @param int $oldversion The version being upgraded from.
 * @return bool Always true.
 */
function xmldb_local_pg_oce_upgrade($oldversion) {
    global $DB;

    // Get the database manager, which changes the table structure.
    $dbman = $DB->get_manager();

    // Store the learner id the grade was sent for, instead of the student number, from 0.1.1 on.
    if ($oldversion < 2026121601) {
        // Rename the postings table's student_number column to learnerid, keeping its type and length.
        $table = new xmldb_table('local_pg_oce_postings');
        $field = new xmldb_field('student_number', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'program');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'learnerid');
        }

        // Replace the student numbers already stored with each row's learner id from its OCE roster row.
        $rs = $DB->get_recordset('local_pg_oce_postings', null, '', 'id, sectionid, userid');
        foreach ($rs as $row) {
            // Find the learner id of the user's roster row in the section.
            $learnerid = $DB->get_field(
                'enrol_oce_enrollments',
                'learnerid',
                ['sectionid' => $row->sectionid, 'userid' => $row->userid],
                IGNORE_MULTIPLE
            );

            // Store it (or clear it when the roster row is gone) and resend, since 0.1.0 used the student number URL.
            $DB->update_record('local_pg_oce_postings', (object) [
                'id' => $row->id,
                'learnerid' => $learnerid ?: null,
                'status' => 'failed',
                'errorcode' => null,
                'message' => 'Sent with the student number before 0.1.1, so it will be sent again with the learner id.',
                'posted_grade' => null,
                'posted_completion_date' => null,
                'timeposted' => 0,
            ]);
        }
        $rs->close();

        // Mark this upgrade step as done.
        upgrade_plugin_savepoint(true, 2026121601, 'local', 'pg_oce');
    }

    // Store one row per submission, with its destination, source, final, OCE request id and email time, from 0.3.0 on.
    if ($oldversion < 2026121603) {
        // Add the course module, source and destination columns.
        $table = new xmldb_table('local_pg_oce_postings');
        $fields = [
            new xmldb_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'courseid'),
            new xmldb_field('source', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'program'),
            new xmldb_field('destination', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'source'),
            new xmldb_field('requestid', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'attempts'),
            new xmldb_field('timeemailed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'requestid'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Let a learner have many rows in a section, by replacing the unique index with a plain one.
        $unique = new xmldb_index('sectionuser', XMLDB_INDEX_UNIQUE, ['sectionid', 'userid']);
        if ($dbman->index_exists($table, $unique)) {
            $dbman->drop_index($table, $unique);
        }
        $plain = new xmldb_index('sectionuser', XMLDB_INDEX_NOTUNIQUE, ['sectionid', 'userid']);
        if (!$dbman->index_exists($table, $plain)) {
            $dbman->add_index($table, $plain);
        }

        // Read the destination for stored rows, or leave it unset when unusable so OCE confirms on resend.
        try {
            $settings = \local_pg_oce\api::settings();
        } catch (\moodle_exception $e) {
            $settings = null;
        }

        // Give each row its destination, and keep an earlier acceptance that a later failure overwrote as its own row.
        $timeposted = new xmldb_field('timeposted');
        $hasposted = $dbman->field_exists($table, $timeposted);
        $rs = $DB->get_recordset('local_pg_oce_postings');
        foreach ($rs as $row) {
            // Work out the row's destination from its section and learner id, when both are usable.
            $destination = null;
            $learnerid = (string) $row->learnerid;
            if ($settings !== null && preg_match(\local_pg_oce\api::LEARNER_ID_PATTERN, $learnerid)) {
                $destination = \local_pg_oce\api::destination($settings, (int) $row->sectionid, $learnerid);
            }
            $DB->set_field('local_pg_oce_postings', 'destination', $destination, ['id' => $row->id]);

            // Keep OCE's accepted grade as its own row when a later attempt replaced it, unless already added.
            $kept = $hasposted && $DB->record_exists('local_pg_oce_postings', ['sectionid' => $row->sectionid,
                'userid' => $row->userid, 'status' => 'posted', 'timecreated' => $row->timeposted]);
            if ($hasposted && (int) $row->timeposted > 0 && $row->status !== 'posted' && !$kept) {
                $DB->insert_record('local_pg_oce_postings', (object) [
                    'sectionid' => $row->sectionid,
                    'userid' => $row->userid,
                    'courseid' => $row->courseid,
                    'cmid' => 0,
                    'program' => $row->program,
                    'source' => null,
                    'destination' => $destination,
                    'learnerid' => $row->learnerid,
                    'grade' => (string) $row->posted_grade,
                    'completion_date' => (string) $row->posted_completion_date,
                    'status' => 'posted',
                    'httpcode' => 200,
                    'errorcode' => null,
                    'message' => '',
                    'attempts' => 1,
                    'timecreated' => $row->timeposted,
                    'timemodified' => $row->timeposted,
                ]);
            }
        }
        $rs->close();

        // Index the destination, which scheduled runs look up to skip grades OCE already holds.
        $index = new xmldb_index('destination', XMLDB_INDEX_NOTUNIQUE, ['destination']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Drop the columns that tracked the last accepted grade, since each accepted grade is now its own row.
        foreach (['posted_grade', 'posted_completion_date', 'timeposted'] as $name) {
            $field = new xmldb_field($name);
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
        }

        // Mark this upgrade step as done.
        upgrade_plugin_savepoint(true, 2026121603, 'local', 'pg_oce');
    }

    // From 0.4.0: attempts get their own table, OCE's grade and date are kept, and only 200 counts as posted.
    if ($oldversion < 2026121604) {
        // Add the columns for the grade and date OCE answered that it stores.
        $table = new xmldb_table('local_pg_oce_postings');
        $fields = [
            new xmldb_field('oce_grade', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'timeemailed'),
            new xmldb_field('oce_completion_date', XMLDB_TYPE_CHAR, '10', null, null, null, null, 'oce_grade'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Create the table of attempts, one row for each request sent.
        $attempts = new xmldb_table('local_pg_oce_attempts');
        if (!$dbman->table_exists($attempts)) {
            $attempts->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $attempts->add_field('postingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $attempts->add_field('attempt', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, null);
            $attempts->add_field('timesent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $attempts->add_field('httpcode', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $attempts->add_field('errorcode', XMLDB_TYPE_CHAR, '50', null, null, null, null);
            $attempts->add_field('detail', XMLDB_TYPE_CHAR, '1333', null, null, null, null);
            $attempts->add_field('requestid', XMLDB_TYPE_CHAR, '64', null, null, null, null);
            $attempts->add_field('bodyrequestid', XMLDB_TYPE_CHAR, '64', null, null, null, null);
            $attempts->add_field('oce_sectionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
            $attempts->add_field('oce_student_number', XMLDB_TYPE_CHAR, '64', null, null, null, null);
            $attempts->add_field('oce_grade', XMLDB_TYPE_CHAR, '20', null, null, null, null);
            $attempts->add_field('oce_completion_date', XMLDB_TYPE_CHAR, '10', null, null, null, null);
            $attempts->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $attempts->add_key('postingid', XMLDB_KEY_FOREIGN, ['postingid'], 'local_pg_oce_postings', ['id']);
            $dbman->create_table($attempts);
        }

        // Create the table of ODL courses already emailed about because no learner can complete them.
        $complalerts = new xmldb_table('local_pg_oce_complalerts');
        if (!$dbman->table_exists($complalerts)) {
            $complalerts->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $complalerts->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $complalerts->add_field('reason', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
            $complalerts->add_field('timesent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $complalerts->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $complalerts->add_index('courseid', XMLDB_INDEX_UNIQUE, ['courseid']);
            $dbman->create_table($complalerts);
        }

        // Mark non-200 "posted" submissions as failed so the next run resends them.
        $message = $DB->sql_concat(
            "'Marked as failed by the 0.4.0 upgrade, because OCE answered HTTP '",
            'httpcode',
            "' and only 200 counts as posted.'"
        );
        $sql = "UPDATE {local_pg_oce_postings}
                   SET status = :failed, message = $message
                 WHERE status = :posted
                   AND httpcode <> 200";
        $DB->execute($sql, ['failed' => 'failed', 'posted' => 'posted']);

        // Mark this upgrade step as done.
        upgrade_plugin_savepoint(true, 2026121604, 'local', 'pg_oce');
    }

    // From 0.5.2: drop the alert tables, since audits resend every problem, and require a standard final tag.
    if ($oldversion < 2026121801) {
        foreach (['local_pg_oce_finalalerts', 'local_pg_oce_complalerts'] as $name) {
            $table = new xmldb_table($name);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }

        // Make the chosen final tag standard so posting continues without choosing it again.
        $tagid = (int) get_config('local_pg_oce', 'finaltag');
        $collection = \core_tag_area::get_collection('core', 'course_modules');
        if ($tagid > 0 && $DB->record_exists('tag', ['id' => $tagid, 'tagcollid' => $collection, 'isstandard' => 0])) {
            $DB->set_field('tag', 'isstandard', 1, ['id' => $tagid]);
        }

        // Mark this upgrade step as done.
        upgrade_plugin_savepoint(true, 2026121801, 'local', 'pg_oce');
    }

    // Report that the upgrade worked.
    return true;
}
