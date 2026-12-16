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

namespace local_pg_oce\task;

/**
 * Checks every course for a missing or repeated final tag, and every ODL course for course completion that cannot
 * happen, once a day, and emails the new problems.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class audit_finals extends \core\task\scheduled_task {

    /**
     * Returns the task name shown to administrators.
     *
     * @return string The task name.
     */
    public function get_name() {

        // Use the task's name from the language file.
        return get_string('task_audit_finals', 'local_pg_oce');
    }

    /**
     * Audits the final tags and ODL course completion, and emails the courses not reported yet.
     *
     * An email that reaches no administrator fails the task, so Moodle tries it again later.
     */
    public function execute() {

        // Start the audit's report, which writes to the task log.
        $report = \local_pg_oce\report::start('Final tag and completion audit', true);

        // Check the final tags and email the new problems.
        \local_pg_oce\finals::audit($report);

        // Check that every ODL course can be completed, and email the new problems.
        \local_pg_oce\completion_audit::audit($report);

        // Fail the task when something went wrong, such as an email that reached no one, so Moodle tries again.
        if ($report->errors) {
            throw new \moodle_exception('auditfailed', 'local_pg_oce');
        }
    }
}
