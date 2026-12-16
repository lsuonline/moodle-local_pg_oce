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
 * Defines the scheduled tasks for the OCE post grades plugin.
 *
 * The posting schedules are the D1 plugin's: ODL every hour on the hour and PD every day at 05:00. The final tag
 * audit runs every day at 08:00, so the administrators see its email at the start of the work day.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [

    // Post ODL grades every hour on the hour, as the D1 plugin did.
    [
        'classname' => '\local_pg_oce\task\post_odl',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],

    // Post PD grades every day at 05:00, as the D1 plugin did.
    [
        'classname' => '\local_pg_oce\task\post_pd',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '5',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],

    // Check every course's final tag every day at 08:00, and email the administrators about new problems.
    [
        'classname' => '\local_pg_oce\task\audit_finals',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '8',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
