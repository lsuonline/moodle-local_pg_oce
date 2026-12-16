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

namespace local_pg_oce\admin;

/**
 * Stores a percentage from 0 to 100, such as the PD pass threshold.
 *
 * It is the text setting with its own validation, so it is created with the text setting's parameters.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_percent extends \admin_setting_configtext {

    /**
     * Accepts only a number from 0 to 100.
     *
     * @param string $data The submitted value.
     * @return bool|string True when it is valid, or the error message.
     */
    public function validate($data) {

        // Refuse anything that is not a number, or that is below 0 or above 100.
        if (!is_numeric($data) || (float) $data < 0 || (float) $data > 100) {
            return get_string('percentinvalid', 'local_pg_oce');
        }

        // Accept every other value.
        return true;
    }
}
