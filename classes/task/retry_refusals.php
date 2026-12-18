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
 * Tries again to email one recipient about refused submissions, after the first email could not be delivered.
 *
 * Only the email is tried again. No grade is ever sent again for it.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retry_refusals extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string The task name.
     */
    public function get_name() {

        // Use the task's name from the language file.
        return get_string('task_retry_refusals', 'local_pg_oce');
    }

    /**
     * Emails the recipient again, when they are still a refused-grade recipient and the submissions still exist.
     *
     * A failure throws, so Moodle tries again later with its usual growing delay.
     */
    public function execute() {

        // Read whom to email and about which submissions, keeping only plain numbers.
        $data = $this->get_custom_data();
        $userid = (int) ($data->userid ?? $data->adminid ?? 0);
        $ids = array_values(array_filter(array_map('intval', (array) ($data->postingids ?? []))));

        // Drop the retry when the user is no longer an active recipient (the chosen users, or the admins when none).
        $recipients = \local_pg_oce\notifier::recipients('refusalsrecipients');
        if (!isset($recipients[$userid])) {
            mtrace("User $userid is no longer an active refused-grade recipient, so the email is not sent.");
            return;
        }

        // Send each chunk, and fail the task when any could not be delivered.
        foreach (array_chunk($ids, \local_pg_oce\notifier::PER_EMAIL) as $chunk) {
            if (!\local_pg_oce\notifier::deliver($recipients[$userid], $chunk)) {
                throw new \moodle_exception('refusalsretry', 'local_pg_oce');
            }
        }
    }
}
