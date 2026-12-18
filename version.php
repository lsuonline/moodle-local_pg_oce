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
 * Defines the version information for the OCE post grades plugin.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_pg_oce';
$plugin->version   = 2026121803;

// The plugin requires Moodle 4.5 or later.
$plugin->requires  = 2024100700;

// The plugin supports Moodle 4.5 through 5.3.
$plugin->supported = [405, 503];
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.6.0-Flabbergasted-Fossa';

// The plugin reads the sections, learners, roster and roster status tables of the OCE enrollment plugin.
$plugin->dependencies = [
    'enrol_oce' => 2026121103,
];
