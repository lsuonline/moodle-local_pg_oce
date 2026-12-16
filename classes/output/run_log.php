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
 * Streams a run's log to the course page while the run goes on.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_log {

    /**
     * Prints one escaped line of a run log to the page, as it happens.
     *
     * @param string $line The line.
     */
    public static function print_line(string $line): void {

        // Print the line escaped, since it can hold course names and API messages.
        echo s($line) . "\n";

        // Send it to the browser now, so the log appears while the run goes on.
        @flush();
    }
}
