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

namespace local_pg_oce;

/**
 * Reads the plugin settings that decide which courses belong to which program and how they are graded.
 *
 * A course belongs to ODL or PD by its category. With "Include subcategories" on, the nearest selected
 * category above the course decides, and ODL wins when one category is selected for both programs.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class programs {
    /** @var string The online distance learning program, which posts letter grades. */
    public const ODL = 'odl';

    /** @var string The professional development program, which posts Pass. */
    public const PD = 'pd';

    /** @var string The component that owns course module tags. */
    public const TAG_COMPONENT = 'core';

    /** @var string The tag item type of course modules. */
    public const TAG_ITEMTYPE = 'course_modules';

    /** @var array<int,string>|null The program of each category, kept for the rest of the request. */
    private static ?array $map = null;

    /**
     * Returns both programs.
     *
     * @return string[] The program names.
     */
    public static function all(): array {

        // List ODL first, because ODL wins when a category is selected for both programs.
        return [self::ODL, self::PD];
    }

    /**
     * Forgets the category map, so the next call reads the categories again.
     */
    public static function reset(): void {

        // Clear the cached map, which the unit tests do after changing the category settings.
        self::$map = null;
    }

    /**
     * Returns the program of every category that belongs to one.
     *
     * @return array<int,string> The program, keyed by category id.
     */
    public static function category_map(): array {
        global $DB;

        // Return the map built earlier in this request, if there is one.
        if (self::$map !== null) {
            return self::$map;
        }

        // Read the selected ODL and PD categories and whether their subcategories count too.
        $odl = self::ids(get_config('local_pg_oce', 'ocategories'));
        $pd = self::ids(get_config('local_pg_oce', 'pcategories'));
        $recursive = (bool) get_config('local_pg_oce', 'includesubcategories');

        // Start an empty map, and stop there when no category is selected for either program.
        self::$map = [];
        if (!$odl && !$pd) {
            return self::$map;
        }

        // Read every category with its path, which lists its parents from the top down.
        $categories = $DB->get_records('course_categories', null, '', 'id, path');
        foreach ($categories as $category) {
            // Turn the path into category ids, starting with the category itself and going up to the top.
            $path = array_reverse(array_map('intval', array_filter(explode('/', (string) $category->path))));

            // Look only at the category itself when subcategories do not count.
            if (!$recursive) {
                $path = [(int) $category->id];
            }

            // Take the first selected category on the way up, checking ODL before PD at each level.
            foreach ($path as $id) {
                if (isset($odl[$id])) {
                    self::$map[(int) $category->id] = self::ODL;
                    break;
                }
                if (isset($pd[$id])) {
                    self::$map[(int) $category->id] = self::PD;
                    break;
                }
            }
        }

        // Return the map, which is kept for the rest of the request.
        return self::$map;
    }

    /**
     * Returns the categories whose courses belong to a program.
     *
     * @param string $program The program.
     * @return int[] The category ids.
     */
    public static function categories(string $program): array {

        // Pick the category ids whose program is the one asked for.
        return array_keys(self::category_map(), $program, true);
    }

    /**
     * Returns the program of a course.
     *
     * @param \stdClass $course The course, with at least its category, fullname and shortname.
     * @return string|null The program, or null when the course belongs to none or is excluded.
     */
    public static function course_program(\stdClass $course): ?string {

        // Look up the program of the course's category.
        $program = self::category_map()[(int) $course->category] ?? null;

        // Treat a course in no program, or one the name rules exclude, as belonging to none.
        if ($program === null || self::excluded($program, $course)) {
            return null;
        }

        // Return the course's program.
        return $program;
    }

    /**
     * Checks whether a course is excluded from a program by its full or short name.
     *
     * Only PD has exclusions, as in the D1 plugin.
     *
     * @param string $program The program.
     * @param \stdClass $course The course, with its fullname and shortname.
     * @return bool True when the course must not be posted.
     */
    public static function excluded(string $program, \stdClass $course): bool {

        // Exclude nothing from ODL, as the D1 plugin did.
        if ($program !== self::PD) {
            return false;
        }

        // Exclude a PD course whose full name starts with one of the configured prefixes.
        foreach (self::prefixes('pdexcludefullname') as $prefix) {
            if (str_starts_with((string) $course->fullname, $prefix)) {
                return true;
            }
        }

        // Exclude a PD course whose short name starts with one of the configured prefixes.
        foreach (self::prefixes('pdexcludeshortname') as $prefix) {
            if (str_starts_with((string) $course->shortname, $prefix)) {
                return true;
            }
        }

        // Keep every other PD course.
        return false;
    }

    /**
     * Returns the id of the tag that marks a final activity.
     *
     * @return int The tag id, or 0 when none is chosen, the chosen tag no longer exists, it is in a tag
     *     collection that course modules do not use, or it is not a standard tag.
     */
    public static function final_tagid(): int {
        global $DB;

        // Read the chosen tag.
        $tagid = (int) get_config('local_pg_oce', 'finaltag');

        // Treat no choice as no tag.
        if ($tagid <= 0) {
            return 0;
        }

        // A deleted, uncarriable or non-standard tag counts as no tag; Moodle never deletes standard tags.
        $collection = \core_tag_area::get_collection(self::TAG_COMPONENT, self::TAG_ITEMTYPE);
        if (!$DB->record_exists('tag', ['id' => $tagid, 'tagcollid' => $collection, 'isstandard' => 1])) {
            return 0;
        }

        // Return the tag id.
        return $tagid;
    }

    /**
     * Returns the percentage a PD learner must reach on the final activity and the course total to pass.
     *
     * @return float The threshold, from 0 to 100.
     */
    public static function pass_threshold(): float {

        // Read the threshold, and use 70 when it has never been set.
        $value = get_config('local_pg_oce', 'passthreshold');
        $value = ($value === false || $value === '') ? 70.0 : (float) $value;

        // Keep the threshold between 0 and 100, whatever was stored.
        return max(0.0, min(100.0, $value));
    }

    /**
     * Checks whether a program's learners must have completed the course before their grade is posted.
     *
     * ODL always needs course completion. PD needs it only when "PD requires course completion" is on.
     *
     * @param string $program The program.
     * @return bool True when course completion is required.
     */
    public static function requires_completion(string $program): bool {

        // Always require completion for ODL, and for PD only when the setting says so.
        return $program === self::ODL || (bool) get_config('local_pg_oce', 'pd_requirecompletion');
    }

    /**
     * Returns how many days back a program's scheduled run looks.
     *
     * @param string $program The program.
     * @return int The number of days, at least 1.
     */
    public static function days_prior(string $program): int {

        // Choose the program's own setting.
        $name = $program === self::ODL ? 'odl_daysprior' : 'pd_daysprior';

        // Read the number of days, and never look back less than one day.
        return max(1, (int) get_config('local_pg_oce', $name));
    }

    /**
     * Lists the standard tags a course module can carry, for the "Final tag" setting.
     *
     * @return array<int|string,string> The tag names keyed by id, after an empty choice.
     */
    public static function tag_choices(): array {
        global $DB;

        // Start with the empty choice, which turns posting off.
        $choices = ['' => get_string('finaltag_none', 'local_pg_oce')];

        // Offer only the empty choice while Moodle is being installed, because the tag tables are not ready.
        if (during_initial_install()) {
            return $choices;
        }

        // Find the tag collection that course module tags are stored in.
        $collection = \core_tag_area::get_collection(self::TAG_COMPONENT, self::TAG_ITEMTYPE);

        // List every standard tag in that collection by its display name, since Moodle never deletes a standard tag.
        $tags = $DB->get_records('tag', ['tagcollid' => $collection, 'isstandard' => 1], 'rawname', 'id, rawname');
        foreach ($tags as $tag) {
            $choices[(int) $tag->id] = $tag->rawname;
        }

        // Return the choices.
        return $choices;
    }

    /**
     * Turns a comma-separated list of ids into a set.
     *
     * @param mixed $value The setting.
     * @return array<int,bool> The ids as keys.
     */
    private static function ids(mixed $value): array {

        // Keep each positive id as a key, so it can be looked up quickly.
        $ids = [];
        foreach (explode(',', (string) $value) as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }

        // Return the set.
        return $ids;
    }

    /**
     * Reads a setting that holds one name prefix per line.
     *
     * Spaces are kept, so "Master " does not match "Mastery".
     *
     * @param string $name The setting name.
     * @return string[] The non-empty prefixes.
     */
    private static function prefixes(string $name): array {

        // Split the setting into lines, keep each line's spaces, and skip the blank lines.
        $prefixes = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) get_config('local_pg_oce', $name)) ?: [] as $line) {
            if (trim($line) !== '') {
                $prefixes[] = $line;
            }
        }

        // Return the prefixes.
        return $prefixes;
    }
}
