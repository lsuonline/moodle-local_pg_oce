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
 * Stores a list of users, chosen by searching their names, such as who gets an audit email.
 *
 * The user ids are stored separated by commas. The search uses core's user identity search, which site
 * administrators can use.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_users extends \admin_setting {
    /**
     * Creates the setting with no users chosen by default.
     *
     * @param string $name The setting's name, with its component.
     * @param string $visiblename The setting's label.
     * @param string $description The setting's description.
     */
    public function __construct($name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, []);
    }

    /**
     * Returns the chosen user ids.
     *
     * @return int[]|null The user ids, or null when the setting was never saved.
     */
    public function get_setting() {

        // Return null for a setting never saved, so the default is applied.
        $value = $this->config_read($this->name);
        if ($value === null) {
            return null;
        }

        // Return the stored ids as numbers.
        return \local_pg_oce\notifier::parse_ids((string) $value);
    }

    /**
     * Saves the chosen users that exist and are not deleted.
     *
     * @param mixed $data The submitted user ids.
     * @return string An empty string when saved, or the error message.
     */
    public function write_setting($data) {
        global $DB;

        // Ignore anything that is not a list, and the hidden entry that lets an empty list be submitted.
        if (!is_array($data)) {
            return '';
        }
        unset($data['xxxxx']);

        // Keep only ids of users that exist and are not deleted, in the order chosen.
        $ids = \local_pg_oce\notifier::parse_ids(implode(',', $data));
        $save = [];
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'uid');
            $known = array_map('intval', $DB->get_fieldset_select('user', 'id', "id $insql AND deleted = 0", $params));
            foreach ($ids as $id) {
                if (in_array($id, $known, true)) {
                    $save[] = $id;
                }
            }
        }

        // Store the ids separated by commas.
        return $this->config_write($this->name, implode(',', $save)) ? '' : get_string('errorsetting', 'admin');
    }

    /**
     * Shows the chosen users in a list that searches users by name as one types.
     *
     * @param mixed $data The chosen user ids.
     * @param string $query The admin search text.
     * @return string The setting's HTML.
     */
    public function output_html($data, $query = '') {
        global $DB, $PAGE;

        // Read the chosen users that still exist, in the order chosen.
        $ids = is_array($data) ? \local_pg_oce\notifier::parse_ids(implode(',', $data)) : [];
        $users = [];
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'uid');
            $users = $DB->get_records_select('user', "id $insql AND deleted = 0", $params);
        }

        // List each chosen user as a selected choice, by name and email.
        $options = '';
        foreach ($ids as $id) {
            if (isset($users[$id])) {
                $label = fullname($users[$id]) . ' (' . $users[$id]->email . ')';
                $options .= \html_writer::tag('option', s($label), ['value' => $id, 'selected' => 'selected']);
            }
        }

        // Build the list, disabled when it is forced in config.php.
        $id = $this->get_id();
        $name = $this->get_full_name();
        $attributes = ['id' => $id, 'name' => $name . '[]', 'multiple' => 'multiple', 'class' => 'form-select'];
        if ($this->is_readonly()) {
            $attributes['disabled'] = 'disabled';
        }
        // Add a hidden entry so an empty list is still submitted, and wrap both so the search box stays above the description.
        $hidden = \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name . '[xxxxx]', 'value' => '1']);
        $html = \html_writer::div($hidden . \html_writer::tag('select', $options, $attributes));

        // Turn the list into one that searches users by name, unless it cannot be changed.
        if (!$this->is_readonly()) {
            $PAGE->requires->js_call_amd('core/form-autocomplete', 'enhance', [
                '#' . $id,
                false,
                'core_user/form_user_selector',
                get_string('searchusers', 'local_pg_oce'),
                false,
                true,
                get_string('norecipients', 'local_pg_oce'),
            ]);
        }

        // Wrap the list with the setting's label and description.
        return format_admin_setting($this, $this->visiblename, $html, $this->description, true, '', null, $query);
    }
}
