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

namespace local_pg_oce\event;

/**
 * Records that someone posted a course's grades to OCE from the course page.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grades_posted extends \core\event\base {

    /**
     * Sets the event's basic properties.
     */
    protected function init() {

        // Mark the event as creating data, done by a teacher.
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Returns the event name.
     *
     * @return string The name.
     */
    public static function get_name() {

        // Use the event's name from the language file.
        return get_string('event_grades_posted', 'local_pg_oce');
    }

    /**
     * Describes what happened.
     *
     * @return string The description.
     */
    public function get_description() {

        // Say whether every grade or only the recent ones were posted.
        $mode = $this->other['mode'] === 'all' ? 'every' : 'the recent';

        // Describe who posted which program's grades in which course, and how many went through.
        return "The user with id '{$this->userid}' posted $mode {$this->other['program']} grades of the course with id "
            . "'{$this->courseid}' to OCE: {$this->other['posted']} posted and {$this->other['failed']} not posted.";
    }

    /**
     * Returns the page the event happened on.
     *
     * @return \moodle_url The URL.
     */
    public function get_url() {

        // Link to the course's post grades page.
        return new \moodle_url('/local/pg_oce/postgrades.php', ['courseid' => $this->courseid]);
    }

    /**
     * Checks that the event has the data it needs.
     *
     * @throws \coding_exception When something is missing.
     */
    protected function validate_data() {

        // Run the standard event checks first.
        parent::validate_data();

        // Require a course context, since grades are posted per course.
        if ($this->contextlevel !== CONTEXT_COURSE) {
            throw new \coding_exception('The context must be a course context.');
        }

        // Require every value the description uses.
        foreach (['program', 'mode', 'posted', 'failed'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }

    /**
     * Returns how the other values are mapped during a backup and restore.
     *
     * @return bool False, because none of them refer to other objects.
     */
    public static function get_other_mapping() {

        // Map nothing, since the other values are only counts and names.
        return false;
    }
}
