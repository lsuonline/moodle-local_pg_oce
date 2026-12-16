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
 * Removes the plugin's rows for courses and users that are deleted.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /**
     * Removes a deleted course's postings and final tag reports.
     *
     * @param \core\event\course_deleted $event The event.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;

        // Delete the course's grade postings.
        poster::delete_postings('courseid = :courseid', ['courseid' => $event->objectid]);

        // Delete what was emailed about the course's completion.
        $DB->delete_records(completion_audit::TABLE, ['courseid' => $event->objectid]);

        // Delete what was emailed about the course's final tag.
        $DB->delete_records(finals::TABLE, ['courseid' => $event->objectid]);
    }

    /**
     * Removes a deleted user's submissions and their attempts.
     *
     * @param \core\event\user_deleted $event The event.
     */
    public static function user_deleted(\core\event\user_deleted $event): void {

        // Delete the user's grade postings in every course.
        poster::delete_postings('userid = :userid', ['userid' => $event->objectid]);
    }
}
