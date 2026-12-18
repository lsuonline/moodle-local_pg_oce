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
 * Defines the administration settings for the OCE post grades plugin.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Add the settings page only for users who may change site settings.
if ($hassiteconfig) {
    // Use a short name for the component.
    $c = 'local_pg_oce';

    // Add the plugin's settings page under the local plugins.
    $settings = new admin_settingpage($c, new lang_string('pluginname', $c));
    $ADMIN->add('localplugins', $settings);

    // Build the settings only when the page itself is shown, not whenever the admin menu is built.
    if ($ADMIN->fulltree) {
        // Show the last scheduled run of each program, because posting only runs from the scheduled tasks.
        $status = '';
        foreach (\local_pg_oce\programs::all() as $program) {
            // Read when the program's task last ran, and link to the task's schedule.
            $last = (int) get_config($c, "lastrun_$program");
            $tasklink = html_writer::link(new moodle_url(
                '/admin/tool/task/scheduledtasks.php',
                ['action' => 'edit', 'task' => "local_pg_oce\\task\\post_$program"]
            ), get_string("task_post_$program", $c));

            // Show the time and summary of the last run, or say that it has not run yet.
            $status .= html_writer::tag('p', $tasklink . ': ' . ($last
                ? get_string('laststatus', $c, userdate($last))
                    . html_writer::tag('pre', s((string) get_config($c, "lastrunsummary_$program")), ['class' => 'mt-1'])
                : get_string('laststatusnever', $c)));
        }

        // Warn at the top of the page when the saved web service settings would stop every run.
        $problem = \local_pg_oce\api::settings_problem();
        if ($problem !== null) {
            $status = html_writer::div(s(get_string('settingsproblem', $c, $problem)), 'alert alert-warning') . $status;
        }

        // Add the run status at the top of the page.
        $settings->add(new admin_setting_heading("$c/statusheading", get_string('statusheading', $c), $status));

        // Add the web service settings.
        $settings->add(new admin_setting_heading(
            "$c/apiheading",
            get_string('apiheading', $c),
            get_string('apiheading_desc', $c)
        ));

        // Set the scheme and host of the web service.
        $settings->add(new admin_setting_configtext(
            "$c/domainroot",
            get_string('domainroot', $c),
            get_string('domainroot_desc', $c),
            \local_pg_oce\api::DEFAULT_ROOT,
            PARAM_URL,
            50
        ));

        // Set the grade endpoint's path, with its placeholders.
        $settings->add(new admin_setting_configtext(
            "$c/gradeendpoint",
            get_string('gradeendpoint', $c),
            get_string('gradeendpoint_desc', $c),
            \local_pg_oce\api::DEFAULT_ENDPOINT,
            PARAM_RAW_TRIMMED,
            60
        ));

        // Set this plugin's own bearer token, which is the only token grades are ever sent with.
        $settings->add(new admin_setting_configpasswordunmask(
            "$c/token",
            get_string('token', $c),
            get_string('token_desc', $c),
            ''
        ));

        // Set how long to wait for each request.
        $settings->add(new admin_setting_configtext(
            "$c/timeout",
            get_string('timeout', $c),
            get_string('timeout_desc', $c),
            30,
            PARAM_INT,
            5
        ));

        // Choose how many requests may be open at once, from 1 to 20.
        $choices = array_combine(range(1, 20), range(1, 20));
        $settings->add(new admin_setting_configselect(
            "$c/concurrency",
            get_string('concurrency', $c),
            get_string('concurrency_desc', $c),
            5,
            $choices
        ));

        // Choose the categories of each program, loading the category list only when the page is shown.
        $settings->add(new admin_setting_heading(
            "$c/programheading",
            get_string('programheading', $c),
            get_string('programheading_desc', $c)
        ));
        $categories = 'core_course_category::make_categories_list';

        // Choose the categories whose courses post letter grades.
        $settings->add(new admin_setting_configmultiselect(
            "$c/ocategories",
            get_string('ocategories', $c),
            get_string('ocategories_desc', $c),
            [],
            $categories
        ));

        // Choose the categories whose courses post Pass.
        $settings->add(new admin_setting_configmultiselect(
            "$c/pcategories",
            get_string('pcategories', $c),
            get_string('pcategories_desc', $c),
            [],
            $categories
        ));

        // Choose whether courses in subcategories belong to their parent's program.
        $settings->add(new admin_setting_configcheckbox(
            "$c/includesubcategories",
            get_string('includesubcategories', $c),
            get_string('includesubcategories_desc', $c),
            1
        ));

        // Choose how far back the ODL task looks.
        $settings->add(new admin_setting_configtext(
            "$c/odl_daysprior",
            get_string('odl_daysprior', $c),
            get_string('odl_daysprior_desc', $c),
            7,
            PARAM_INT,
            5
        ));

        // Choose how far back the PD task looks.
        $settings->add(new admin_setting_configtext(
            "$c/pd_daysprior",
            get_string('pd_daysprior', $c),
            get_string('pd_daysprior_desc', $c),
            7,
            PARAM_INT,
            5
        ));

        // Choose whether a PD learner must complete the course before their grade is posted, which ODL always needs.
        $settings->add(new admin_setting_configcheckbox(
            "$c/pd_requirecompletion",
            get_string('pd_requirecompletion', $c),
            get_string('pd_requirecompletion_desc', $c),
            0
        ));

        // Choose how final activities are found and when a PD learner passes.
        $settings->add(new admin_setting_heading(
            "$c/gradingheading",
            get_string('gradingheading', $c),
            get_string('gradingheading_desc', $c)
        ));

        // Choose the tag that marks a final activity, loading the tag list only when the page is shown.
        $settings->add(new admin_setting_configselect_autocomplete(
            "$c/finaltag",
            get_string('finaltag', $c),
            get_string('finaltag_desc', $c),
            '',
            '\local_pg_oce\programs::tag_choices'
        ));

        // Set the PD pass threshold as a percentage from 0 to 100.
        $settings->add(new \local_pg_oce\admin\setting_percent(
            "$c/passthreshold",
            get_string('passthreshold', $c),
            get_string('passthreshold_desc', $c),
            70,
            PARAM_RAW_TRIMMED,
            6
        ));

        // Choose who gets each problem email, searching users by name.
        $settings->add(new admin_setting_heading(
            "$c/emailheading",
            get_string('emailheading', $c),
            get_string('emailheading_desc', $c)
        ));
        $settings->add(new \local_pg_oce\admin\setting_users(
            "$c/finalsrecipients",
            get_string('finalsrecipients', $c),
            get_string('finalsrecipients_desc', $c)
        ));
        $settings->add(new \local_pg_oce\admin\setting_users(
            "$c/completionrecipients",
            get_string('completionrecipients', $c),
            get_string('completionrecipients_desc', $c)
        ));
        $settings->add(new \local_pg_oce\admin\setting_users(
            "$c/refusalsrecipients",
            get_string('refusalsrecipients', $c),
            get_string('refusalsrecipients_desc', $c)
        ));

        // Keep the D1 plugin's PD course exclusions, now as settings, starting with the full name prefixes.
        $settings->add(new admin_setting_configtextarea(
            "$c/pdexcludefullname",
            get_string('pdexcludefullname', $c),
            get_string('pdexcludefullname_desc', $c),
            'Master ',
            PARAM_RAW,
            40,
            3
        ));

        // Set the short name prefixes that exclude a PD course.
        $settings->add(new admin_setting_configtextarea(
            "$c/pdexcludeshortname",
            get_string('pdexcludeshortname', $c),
            get_string('pdexcludeshortname_desc', $c),
            "LCCON.Online\nLCRES.Online",
            PARAM_RAW,
            40,
            3
        ));
    }
}
