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
 * Collects the log lines and counts of one posting run.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {

    /** @var string[] The outcomes that are counted, in the order the summary lists them. */
    public const OUTCOMES = ['posted', 'exists', 'unchanged', 'notenrolled', 'invalid', 'badrequest', 'notfound', 'failed',
        'nosection', 'blocked', 'unsent'];

    /** @var array<string,int> The number of learners or sections for each outcome, plus "candidates". */
    public array $counts = [];

    /** @var string[] The error lines. */
    public array $errors = [];

    /** @var string[] The warning lines. */
    public array $warnings = [];

    /** @var string[] Every line logged. */
    public array $lines = [];

    /** @var string Why sending stopped early, or an empty string when it did not. */
    public string $aborted = '';

    /** @var int The number of batches in a row whose every answer was a temporary failure. */
    public int $outagebatches = 0;

    /** @var int[] The ids of the submissions OCE refused with a 400 or a 404, which are emailed after the run. */
    public array $alertids = [];

    /** @var string The run's label, such as "ODL scheduled". */
    public string $label = '';

    /** @var callable|null The line printer, or null to use mtrace. */
    private $printer = null;

    /** @var bool True to print lines as they are logged. */
    private bool $verbose = true;

    /** @var float The start time. */
    private float $start = 0.0;

    /**
     * Starts a report.
     *
     * @param string $label The run's label.
     * @param bool $verbose True to print lines as they are logged.
     * @param callable|null $printer The line printer, such as a function name, or null to use mtrace.
     * @return report The report.
     */
    public static function start(string $label, bool $verbose = true, ?callable $printer = null): report {

        // Make the report and fill in how it prints.
        $report = new report();
        $report->label = $label;
        $report->verbose = $verbose;
        $report->printer = $printer;

        // Note the start time, so the summary can say how long the run took.
        $report->start = microtime(true);

        // Start every count at zero, so the summary always lists each outcome.
        $report->counts = ['candidates' => 0] + array_fill_keys(self::OUTCOMES, 0);

        // Return the report.
        return $report;
    }

    /**
     * Logs a line.
     *
     * Line breaks are removed, so a value from a course or the API cannot forge another line.
     *
     * @param string $line The line.
     */
    public function log(string $line): void {

        // Turn line breaks into spaces, and keep the line.
        $line = str_replace(["\r", "\n"], ' ', $line);
        $this->lines[] = $line;

        // Print nothing for a quiet run.
        if (!$this->verbose) {
            return;
        }

        // Print through the given printer, such as the course page's, or else to the task log.
        if ($this->printer !== null) {
            call_user_func($this->printer, $line);
        } else {
            mtrace($line);
        }
    }

    /**
     * Logs and keeps a warning.
     *
     * @param string $line The warning.
     */
    public function warn(string $line): void {

        // Keep the warning for the summary, and log it with its label.
        $this->warnings[] = $line;
        $this->log("WARNING: $line");
    }

    /**
     * Logs and keeps an error.
     *
     * @param string $line The error.
     */
    public function error(string $line): void {

        // Keep the error for the summary, and log it with its label.
        $this->errors[] = $line;
        $this->log("ERROR: $line");
    }

    /**
     * Adds one to an outcome's count.
     *
     * @param string $outcome The outcome.
     */
    public function count(string $outcome): void {

        // Add one, starting from zero for an outcome that is not counted yet.
        $this->counts[$outcome] = ($this->counts[$outcome] ?? 0) + 1;
    }

    /**
     * Returns the number of seconds since the report started.
     *
     * @return float The seconds, rounded to two places.
     */
    public function elapsed(): float {

        // Subtract the start time from now.
        return round(microtime(true) - $this->start, 2);
    }

    /**
     * Returns a one-line summary of the counts.
     *
     * @return string The summary.
     */
    public function summary(): string {

        // Start with the number of learners who qualified.
        $parts = ["{$this->counts['candidates']} learner(s) qualified"];

        // Add each outcome with its count, in a fixed order.
        foreach (self::OUTCOMES as $outcome) {
            $parts[] = get_string('outcome_' . $outcome, 'local_pg_oce') . ': ' . $this->counts[$outcome];
        }

        // Add the number of errors and warnings.
        $parts[] = count($this->errors) . ' error(s)';
        $parts[] = count($this->warnings) . ' warning(s)';

        // Join everything after the run's label and how long it took.
        return $this->label . ' (' . $this->elapsed() . ' s): ' . implode(', ', $parts) . '.';
    }
}
