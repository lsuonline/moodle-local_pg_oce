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
 * Posts ODL letter grades every hour as a scheduled task.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class post_odl extends \core\task\scheduled_task {

    /**
     * Returns the task name shown to administrators.
     *
     * @return string The task name.
     */
    public function get_name() {

        // Use the task's name from the language file.
        return get_string('task_post_odl', 'local_pg_oce');
    }

    /**
     * Posts the ODL grades that changed in the look-back window.
     *
     * A missing setting is logged and the task ends without an error, so it does not retry until it is fixed.
     */
    public function execute() {

        // Post the program's grades, writing the run log to the task log.
        \local_pg_oce\poster::run_scheduled(\local_pg_oce\programs::ODL);
    }
}
