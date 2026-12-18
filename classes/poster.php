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
 * Posts the grades the selector finds to the OCE web service and records each submission.
 *
 * A learner is posted once for each OCE section of the course they are enrolled in, or were until their enrollment
 * expired. Every run first plans what it would do without changing anything, which is also how the course page
 * previews a run. Courses with more than one tagged final are blocked until they are fixed. Scheduled runs skip a
 * learner and section the API has already accepted or already holds a grade for, because the API does not let a
 * posted grade change. The course buttons send every grade they find, so a grade the API lost can be sent again.
 *
 * Grades are sent one course at a time, while holding a lock on the course, so a button press and a scheduled run
 * never post the same course at once. Just before each batch and each retry, the course's final and each learner's
 * roster row are checked again, and a learner who no longer qualifies is not sent. Every submission is stored as
 * its own history row with OCE's request id. Only a 200 answer counts as posted. A 409 is logged with its reason and
 * skipped. A 400 or a 404 is logged and emailed to the site administrators, once for each distinct problem. Sending
 * stops when the token is refused or the API is down, and a scheduled run then fails so Moodle tries it again later.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class poster {
    /** @var string The postings table, which holds one row per submission. */
    public const TABLE = 'local_pg_oce_postings';

    /** @var string The attempts table, which holds one row per request sent for a submission. */
    public const ATTEMPTS_TABLE = 'local_pg_oce_attempts';

    /** @var string The API accepted the grade. */
    public const POSTED = 'posted';

    /** @var string The API already held a different grade for the learner in the section, and kept it. */
    public const EXISTS = 'exists';

    /** @var string The API said the learner is not enrolled in the section. */
    public const NOTENROLLED = 'notenrolled';

    /** @var string The grade is not one OCE accepts, or does not fit the section's grading scheme. */
    public const INVALID = 'invalid';

    /** @var string The API refused the request body for a reason other than the grade, such as a bad date. */
    public const BADREQUEST = 'badrequest';

    /** @var string The API does not know the section, or it is not a Moodle section. */
    public const NOTFOUND = 'notfound';

    /** @var string The grade could not be sent or was refused for another reason. */
    public const FAILED = 'failed';

    /** @var string The plan's action for a grade that will be sent. */
    public const SEND = 'send';

    /** @var string The plan's action for a grade OCE already holds, which a scheduled run leaves alone. */
    public const UNCHANGED = 'unchanged';

    /** @var string The plan's action for a learner in a course with more than one tagged final. */
    public const BLOCKED = 'blocked';

    /** @var string The plan's action for a learner with no OCE section that counts. */
    public const NOSECTION = 'nosection';

    /** @var string The source of a submission made by a scheduled task. */
    public const SOURCE_SCHEDULED = 'scheduled';

    /** @var string The source of a submission made by the "Post recent grades" button. */
    public const SOURCE_RECENT = 'recent';

    /** @var string The source of a submission made by the "Post all grades" button. */
    public const SOURCE_ALL = 'all';

    /** @var string The grade OCE accepts for a PD learner who passed. */
    public const PASS = 'Pass';

    /** @var string The letters OCE accepts: A through D with an optional plus or minus, or F. */
    public const LETTER_PATTERN = '/^([A-D][+-]?|F)$/D';

    /** @var array<string,string> The grades each OCE grading scheme accepts. */
    public const SCHEMES = [
        'pass_fail' => '/^(Pass|Fail)$/D',
        'letter' => self::LETTER_PATTERN,
    ];

    /** @var int The number of batches in a row that may fail for temporary reasons before the run stops. */
    public const OUTAGE_BATCHES = 2;

    /** @var int The most grades sent before checking whether to stop, which keeps a bad token from being tried long. */
    public static int $batchsize = 50;

    /**
     * Runs a program's scheduled posting over its look-back window.
     *
     * @param string $program The program.
     * @param bool $verbose True to print progress lines.
     * @param callable|null $printer The line printer, such as a function name, or null to use mtrace.
     * @return report The report for the run.
     * @throws \moodle_exception When sending stopped because the token was refused or the API was down, so Moodle
     *     marks the task as failed and tries it again later.
     */
    public static function run_scheduled(string $program, bool $verbose = true, ?callable $printer = null): report {

        // Start the run's report, named after the program.
        $report = report::start(strtoupper($program) . ' scheduled', $verbose, $printer);

        // Stop when a setting the run needs is missing, which the report already explains.
        if (!self::ready($report, $program)) {
            return $report;
        }

        // Read how far back to look, and say so in the log.
        $days = programs::days_prior($program);
        $report->log("Posting " . strtoupper($program) . " grades that changed in the last $days day(s).");

        // Warn about the courses whose final tag is missing or used more than once, and block the latter.
        $blocked = finals::blocked(finals::check($program, $report));

        // Warn about the courses no learner can complete, when the program requires completion, since their grades
        // can never be posted.
        if (programs::requires_completion($program)) {
            completion_audit::check($report, $program);
        }

        // Post the grades that changed in the window, leaving alone those OCE already holds.
        self::run($report, $program, time() - $days * DAYSECS, null, false, $blocked, self::SOURCE_SCHEDULED);

        // End the log with the summary.
        $report->log($report->summary());

        // Keep the time and summary of this run for the settings page.
        set_config("lastrun_$program", time(), 'local_pg_oce');
        set_config("lastrunsummary_$program", $report->summary(), 'local_pg_oce');

        // Fail the task when sending stopped, so Moodle tries it again later with its usual growing delay.
        if ($report->aborted !== '') {
            throw new \moodle_exception('runstopped', 'local_pg_oce', '', $report->aborted);
        }

        // Return the report.
        return $report;
    }

    /**
     * Posts the grades of one course, from a course page button.
     *
     * @param int $courseid The course id.
     * @param bool $all True to look at all time, or false to use the program's look-back window.
     * @param bool $verbose True to print progress lines.
     * @param callable|null $printer The line printer, such as a function name, or null to use mtrace.
     * @return report The report for the run.
     */
    public static function run_course(int $courseid, bool $all, bool $verbose = true, ?callable $printer = null): report {
        global $DB;

        // Read the course, and start the run's report, named after the button and the course.
        $course = $DB->get_record('course', ['id' => $courseid], 'id, category, fullname, shortname', MUST_EXIST);
        $report = report::start(($all ? 'Post all' : 'Post recent') . " {$course->shortname}", $verbose, $printer);

        // Stop when the course is in neither program.
        $program = programs::course_program($course);
        if ($program === null) {
            $report->error(get_string('notprogramcourse', 'local_pg_oce'));
            return $report;
        }

        // Stop when a setting the run needs is missing, which the report already explains.
        if (!self::ready($report, $program)) {
            return $report;
        }

        // Say in the log whether this run looks at all time or only at the window.
        $days = programs::days_prior($program);
        $report->log($all
            ? "Posting every " . strtoupper($program) . " grade in course $courseid."
            : "Posting " . strtoupper($program) . " grades in course $courseid that changed in the last $days day(s).");

        // Warn about this course's final tag problem, if it has one, and block it when it has more than one tagged final.
        $blocked = finals::blocked(finals::check($program, $report, $courseid));

        // Warn when this course cannot be completed and its program requires completion, since none of its grades
        // can be posted then.
        if (programs::requires_completion($program)) {
            completion_audit::check($report, $program, $courseid);
        }

        // Post the course's grades, sending again those OCE already holds.
        self::run(
            $report,
            $program,
            $all ? null : time() - $days * DAYSECS,
            $courseid,
            true,
            $blocked,
            $all ? self::SOURCE_ALL : self::SOURCE_RECENT
        );

        // End the log with the summary.
        $report->log($report->summary());

        // Return the report.
        return $report;
    }

    /**
     * Counts what a course button would do, without sending, storing or emailing anything.
     *
     * @param int $courseid The course id.
     * @param bool $all True for "Post all grades", or false for "Post recent grades".
     * @return array<string,int> The number of grades for each plan action, plus "candidates".
     */
    public static function preview(int $courseid, bool $all): array {
        global $DB;

        // Start every count at zero, so the page can always show each one.
        $counts = ['candidates' => 0, self::SEND => 0, self::BLOCKED => 0, self::NOSECTION => 0,
            self::INVALID => 0, self::FAILED => 0];

        // Count nothing for a course in neither program, or when there is no final tag.
        $course = $DB->get_record('course', ['id' => $courseid], 'id, category, fullname, shortname', MUST_EXIST);
        $program = programs::course_program($course);
        $tagid = programs::final_tagid();
        if ($program === null || $tagid <= 0) {
            return $counts;
        }

        // Find whether the course is blocked, without emailing anyone.
        $blocked = finals::blocked(finals::problems($program, $tagid, programs::categories($program), $courseid));

        // Plan the run the button would make, and count each action.
        $since = $all ? null : time() - programs::days_prior($program) * DAYSECS;
        $plan = self::plan($program, $since, $courseid, true, $blocked);
        $counts['candidates'] = $plan->candidates;
        foreach ($plan->items as $item) {
            $counts[$item->action] = ($counts[$item->action] ?? 0) + 1;
        }

        // Return the counts.
        return $counts;
    }

    /**
     * Returns a key for what a course's preview was based on, so a button press can tell the preview is stale.
     *
     * The key changes when the destination, the final tag, the course's tagged final, the look-back window, the
     * pass threshold or whether the program requires course completion changes. The course page sends the key with
     * the button, and refuses to post when it no longer matches, showing a fresh preview instead.
     *
     * @param int $courseid The course id.
     * @param string $program The course's program.
     * @return string The key.
     */
    public static function preview_key(int $courseid, string $program): string {

        // Read the destination as a run would, or note that the settings are unusable.
        try {
            $settings = api::settings();
            $destination = $settings->root . $settings->endpoint;
        } catch (\moodle_exception $e) {
            $destination = 'unusable';
        }

        // Read the final tag and which of the course's activities carry it.
        $tagid = programs::final_tagid();
        $cmids = $tagid > 0 ? finals::tagged($courseid, $tagid) : [];

        // Hash everything that changes what the buttons would send.
        return hash('sha256', implode("\n", [
            $destination,
            $program,
            $tagid,
            implode(',', $cmids),
            programs::days_prior($program),
            programs::pass_threshold(),
            (int) programs::requires_completion($program),
        ]));
    }

    /**
     * Checks that the API, the final tag and the program's categories are set, and logs what is missing.
     *
     * @param report $report The run report.
     * @param string $program The program.
     * @return bool True when grades can be posted.
     */
    private static function ready(report $report, string $program): bool {

        // Check every setting, so the log lists everything that is missing at once.
        $ready = true;

        // Check the domain root, the grade endpoint and the token, including their shape.
        $problem = api::settings_problem();
        if ($problem !== null) {
            $report->error($problem);
            $ready = false;
        }

        // Check that a final tag is chosen and still exists.
        if (programs::final_tagid() <= 0) {
            $report->error(get_string('nofinaltag', 'local_pg_oce'));
            $ready = false;
        }

        // Check that the program has at least one category.
        if (!programs::categories($program)) {
            $report->error(get_string('nocategories', 'local_pg_oce', strtoupper($program)));
            $ready = false;
        }

        // Return whether the run can go ahead.
        return $ready;
    }

    /**
     * Works out what a run would do with each learner and section, without changing anything.
     *
     * @param string $program The program.
     * @param int|null $since The earliest change time that counts, or null to look at all time.
     * @param int|null $courseid The only course, or null for every course in the program.
     * @param bool $resend True to send grades the API already accepted or holds, as the course buttons do.
     * @param int[] $blocked The courses with more than one tagged final, whose grades are not posted.
     * @return \stdClass The plan, with candidates (the number of learners who qualified) and items, where each
     *     item has action, posting, previous, message and errorcode.
     */
    public static function plan(string $program, ?int $since, ?int $courseid, bool $resend, array $blocked = []): \stdClass {

        // Find the learners who qualify, with their grade, final and completion time.
        $candidates = selector::candidates($program, $since, $courseid);
        $plan = (object) ['candidates' => count($candidates), 'items' => []];

        // Stop when no one qualified.
        if (!$candidates) {
            return $plan;
        }

        // Read the settings, which name the destination, or plan without destinations when they are unusable,
        // as a preview may.
        try {
            $settings = api::settings();
        } catch (\moodle_exception $e) {
            $settings = null;
        }

        // Find each learner's OCE sections and the grades OCE already confirmed.
        $sections = selector::sections($candidates);
        $confirmed = self::confirmed(selector::courseids($candidates));

        // Turn the blocked course list into a set, so it can be looked up quickly.
        $blocked = array_flip($blocked);

        // Write completion dates in the server's timezone.
        $timezone = \core_date::get_server_timezone_object();

        foreach ($candidates as $key => $c) {
            // Describe the learner by course and user, for the items that have no section yet.
            $base = (object) [
                'courseid' => $c->courseid,
                'cmid' => $c->cmid,
                'userid' => $c->userid,
                'shortname' => $c->shortname,
                'program' => $program,
                'grade' => $c->grade,
            ];

            // Hold back every learner in a course with more than one tagged final, until the course is fixed.
            if (isset($blocked[$c->courseid])) {
                $plan->items[] = self::item(self::BLOCKED, $base);
                continue;
            }

            // Skip a learner who has no OCE section that counts.
            if (empty($sections[$key])) {
                $plan->items[] = self::item(self::NOSECTION, $base);
                continue;
            }

            // Turn the completion time into the date the API expects.
            $date = (new \DateTime('@' . $c->finaltime))->setTimezone($timezone)->format('Y-m-d');

            // Plan the grade once for each of the learner's sections.
            foreach ($sections[$key] as $section) {
                // Describe this posting with everything that is sent and stored.
                $posting = (object) [
                    'courseid' => $c->courseid,
                    'cmid' => $c->cmid,
                    'userid' => $c->userid,
                    'shortname' => $c->shortname,
                    'program' => $program,
                    'sectionid' => $section->sectionid,
                    'label' => $section->label,
                    'learnerid' => $section->learnerid,
                    'grade' => $c->grade,
                    'completion_date' => $date,
                    'destination' => '',
                ];

                // Refuse a learner or grade that cannot be sent, such as a missing learner record or a grade outside the
                // section's grading scheme.
                $refusal = self::refusal($program, $c->grade, $section);
                if ($refusal !== null) {
                    $plan->items[] = self::item($refusal->status, $posting, null, $refusal->message, $refusal->errorcode);
                    continue;
                }

                // Name where the grade goes, when the settings are usable.
                if ($settings !== null) {
                    $posting->destination = api::destination($settings, $section->sectionid, $section->learnerid);
                }

                // Leave alone a grade the API already holds, since it cannot be changed through the API.
                $previous = $confirmed[$posting->destination] ?? null;
                if (!$resend && $previous) {
                    $plan->items[] = self::item(self::UNCHANGED, $posting, $previous);
                    continue;
                }

                // Plan to send the grade.
                $plan->items[] = self::item(self::SEND, $posting, $previous);
            }
        }

        // Return the plan.
        return $plan;
    }

    /**
     * Finds, sends and records the grades of a program.
     *
     * @param report $report The run report.
     * @param string $program The program.
     * @param int|null $since The earliest change time that counts, or null to look at all time.
     * @param int|null $courseid The only course, or null for every course in the program.
     * @param bool $resend True to send grades the API already accepted or holds, as the course buttons do.
     * @param int[] $blocked The courses with more than one tagged final, whose grades are not posted.
     * @param string $source What started the run, which is one of the SOURCE_ constants.
     */
    public static function run(
        report $report,
        string $program,
        ?int $since,
        ?int $courseid,
        bool $resend,
        array $blocked = [],
        string $source = self::SOURCE_SCHEDULED
    ): void {

        // Work out what to do with each learner and section, and count the learners who qualified.
        $plan = self::plan($program, $since, $courseid, $resend, $blocked);
        $report->counts['candidates'] += $plan->candidates;
        $report->log($plan->candidates . " learner(s) qualified.");

        // Use one time for the run's idempotency keys, so retries in this run share them and a later run does not.
        $runstamp = time();

        // Collect the grades to send by course, so each course can be sent under its own lock.
        $tosend = [];
        $blockedcourses = [];

        foreach ($plan->items as $item) {
            $p = $item->posting;
            $p->source = $source;

            // Describe the learner the same way in every log line about them.
            $who = "user {$p->userid} in course {$p->courseid} ({$p->shortname})";
            $where = isset($p->label) ? "{$p->label} for user {$p->userid}" : $who;

            if ($item->action === self::BLOCKED) {
                // Count the blocked learner, and name each blocked course once in the log.
                $report->count(self::BLOCKED);
                if (!isset($blockedcourses[$p->courseid])) {
                    $blockedcourses[$p->courseid] = true;
                    $report->warn("Not posting course {$p->courseid} ({$p->shortname}), because it has more than one "
                        . "activity tagged as the final.");
                }
            } else if ($item->action === self::NOSECTION) {
                // Count and log a learner with no OCE section that counts.
                $report->log("  Skipped $who: no OCE section that is enrolled or expired.");
                $report->count(self::NOSECTION);
            } else if ($item->action === self::UNCHANGED) {
                // Count a grade OCE already holds, and warn when it changed in Moodle after this plugin posted it.
                $report->count(self::UNCHANGED);
                self::warn_changed($report, $p, $item->previous, $where);
            } else if ($item->action === self::FAILED || $item->action === self::INVALID) {
                // Log, store and count a grade that is refused before sending.
                $report->error("$where: {$item->message}");
                self::record($p, $item->action, 0, $item->errorcode, $item->message, 0);
                $report->count($item->action);
            } else {
                // Give the posting its idempotency key, and queue it under its course.
                $p->idempotencykey = "pg-oce-{$p->sectionid}-{$p->learnerid}-$runstamp";
                $p->attempts = 0;
                $p->log = [];
                $tosend[$p->courseid][] = $p;
            }
        }

        // Stop when there is nothing to send.
        if (!$tosend) {
            return;
        }

        // Read the settings and build the HTTP client once for the whole run.
        $settings = api::settings();
        $client = api::client($settings);
        $tagid = programs::final_tagid();

        // Get the lock factory, which keeps two runs from posting the same course at once.
        $factory = \core\lock\lock_config::get_lock_factory('local_pg_oce');

        foreach ($tosend as $id => $postings) {
            // Leave the rest unsent once the run has stopped.
            if ($report->aborted !== '') {
                self::count_unsent($report, $postings);
                continue;
            }

            // Skip the course when another run holds its lock, leaving its grades for the next run.
            $lock = $factory->get_lock('course_' . $id, 0);
            if (!$lock) {
                $report->warn("Course $id is being posted by another run, so its grades were left for the next run.");
                self::count_unsent($report, $postings);
                continue;
            }

            // Send the course's grades, and always release the lock, even when sending fails.
            try {
                self::send($report, $settings, $client, $tagid, $resend, (int) $id, $postings);
            } finally {
                $lock->release();
            }
        }

        // Email the administrators about the requests OCE refused and the sections it did not know.
        self::email_alerts($report);
    }

    /**
     * Sends one course's grades in batches, checking each learner again before each batch and each retry.
     *
     * @param report $report The run report, whose aborted reason is set when sending stops.
     * @param \stdClass $settings The settings from api::settings().
     * @param \core\http_client|null $client The HTTP client, or null when the unit tests replaced it.
     * @param int $tagid The final tag id the run started with.
     * @param bool $resend True when grades OCE already holds may be sent again.
     * @param int $courseid The course id.
     * @param \stdClass[] $postings The course's postings to send.
     */
    private static function send(
        report $report,
        \stdClass $settings,
        ?\core\http_client $client,
        int $tagid,
        bool $resend,
        int $courseid,
        array $postings
    ): void {

        // Read how many requests may be open at once.
        $concurrency = max(1, (int) get_config('local_pg_oce', 'concurrency'));

        foreach (array_chunk($postings, max(1, self::$batchsize)) as $batch) {
            // Leave the rest unsent once the run has stopped.
            if ($report->aborted !== '') {
                self::count_unsent($report, $batch);
                continue;
            }

            // Keep the latest answer to each posting, and count the postings that failed for temporary reasons.
            $pending = $batch;
            $last = [];
            $finished = 0;
            $exhausted = 0;

            for ($round = 1; $pending && $round <= api::MAX_ATTEMPTS; $round++) {
                // Wait a little longer before each round of retries.
                if ($round > 1) {
                    api::backoff($round - 1);
                }

                // Check again that the course has the same final and each learner still qualifies.
                $eligible = self::recheck($report, $tagid, $resend, $courseid, $pending);
                foreach (array_diff_key($pending, $eligible) as $i => $posting) {
                    // Record a learner who was already tried in this run, so the last failed attempt is not lost.
                    if ($posting->attempts > 0) {
                        $message = 'Not sent again, because the learner or the course no longer qualifies. '
                            . $last[$i]->detail;
                        self::record(
                            $posting,
                            self::FAILED,
                            $last[$i]->status,
                            $last[$i]->code,
                            $message,
                            $posting->attempts,
                            $last[$i]->requestid
                        );
                        $report->count(self::FAILED);
                    }
                }
                $pending = $eligible;

                // Stop the batch when no one is left to send.
                if (!$pending) {
                    break;
                }

                // Send this round.
                try {
                    $results = api::put_round($settings, $client, $pending, $concurrency);
                } catch (\Throwable $e) {
                    // Count the round as failed and stop the run when the requests could not be sent at all.
                    $report->error('Could not send grades: ' . $e->getMessage());
                    $report->counts[self::FAILED] += count($pending);
                    $report->aborted = $e->getMessage();
                    return;
                }

                // Read each answer, and hold back the temporary failures for the next round.
                $retry = [];
                foreach ($pending as $i => $posting) {
                    $posting->attempts++;
                    $result = $results[$i];
                    $last[$i] = $result;

                    // Keep this attempt's answer for the submission's response log.
                    $posting->log[] = (object) ['time' => time(), 'result' => $result];

                    // Send a temporary failure again in the next round, until the attempts run out.
                    if ($result->transient && $round < api::MAX_ATTEMPTS) {
                        $retry[$i] = $posting;
                        continue;
                    }

                    // Store the final answer, and note a temporary failure that ran out of attempts.
                    self::finish($report, $posting, $result);
                    $finished++;
                    $exhausted += $result->transient ? 1 : 0;

                    // Stop starting new requests when the token was refused, since every other request would be too.
                    if (api::auth_failed($result->status)) {
                        $report->aborted = 'The OCE API refused the token.';
                    }
                }

                // Store the postings waiting for a retry as failed when the run has stopped.
                if ($report->aborted !== '') {
                    foreach ($retry as $i => $posting) {
                        self::finish($report, $posting, $last[$i]);
                    }
                    break;
                }

                // Send the temporary failures again in the next round.
                $pending = $retry;
            }

            // Count a batch whose every answer was a temporary failure, and reset the count after any other batch.
            $report->outagebatches = ($finished > 0 && $exhausted === $finished) ? $report->outagebatches + 1 : 0;

            // Stop the run when the API looks down, rather than keep trying every course.
            if ($report->aborted === '' && $report->outagebatches >= self::OUTAGE_BATCHES) {
                $report->aborted = 'The OCE API did not answer, or answered with a server error, for '
                    . self::OUTAGE_BATCHES . ' batches in a row.';
            }

            // Say why sending stopped, when it did.
            if ($report->aborted !== '') {
                $report->error('Stopped sending: ' . $report->aborted);
            }
        }
    }

    /**
     * Checks again, just before sending, that the course has the same one final and that each learner still qualifies.
     *
     * A learner is dropped when the final tag setting changed, when the course no longer has exactly the final the
     * run started with, when their roster row in the section no longer counts or has a different learner id or a
     * grading scheme that refuses the grade, when the program requires course completion and the learner's course
     * completion is no longer finished, or, for a scheduled run, when OCE confirmed a grade for them meanwhile.
     *
     * @param report $report The run report.
     * @param int $tagid The final tag id the run started with.
     * @param bool $resend True when grades OCE already holds may be sent again.
     * @param int $courseid The course id.
     * @param \stdClass[] $postings The postings, keyed by their place in the batch.
     * @return array<int,\stdClass> The postings that may be sent, under the same keys.
     */
    private static function recheck(report $report, int $tagid, bool $resend, int $courseid, array $postings): array {

        // Drop everyone when the final tag setting changed, or the course no longer has exactly the same final.
        $first = reset($postings);
        if (programs::final_tagid() !== $tagid || finals::tagged($courseid, $tagid) !== [(int) $first->cmid]) {
            $report->warn("The final of course $courseid changed while its grades were being posted, so "
                . count($postings) . " grade(s) were left for the next run.");

            // Count only the grades never tried as unsent, since the caller records the tried ones as failed.
            $untried = [];
            foreach ($postings as $posting) {
                if ($posting->attempts === 0) {
                    $untried[] = $posting;
                }
            }
            self::count_unsent($report, $untried);
            return [];
        }

        // Read the learners' roster rows again, the grades OCE confirmed since the run was planned, and, when the
        // program requires it, which learners still have a finished course completion.
        $userids = array_values(array_unique(array_map('intval', array_column($postings, 'userid'))));
        $roster = selector::roster([$courseid], $userids);
        $confirmed = $resend ? [] : self::confirmed([$courseid]);
        $mustcomplete = programs::requires_completion($first->program);
        $completed = $mustcomplete ? selector::completed($courseid, $userids) : [];

        $eligible = [];
        foreach ($postings as $i => $posting) {
            // Find the learner's roster row in this section, if it still counts.
            $section = null;
            foreach ($roster[$courseid . ':' . $posting->userid] ?? [] as $candidate) {
                if ($candidate->sectionid === (int) $posting->sectionid) {
                    $section = $candidate;
                }
            }

            // Drop a learner whose roster row no longer counts, changed learner, or no longer accepts the grade.
            if (
                $section === null || $section->learnerid !== $posting->learnerid
                    || self::refusal($posting->program, $posting->grade, $section) !== null
            ) {
                $report->log("  Not sending {$posting->label} for user {$posting->userid}: the learner no longer "
                    . "qualifies in this section.");
                if ($posting->attempts === 0) {
                    self::count_unsent($report, [$posting]);
                }
                continue;
            }

            // Drop a learner whose course completion was removed or is being recalculated, since a grade is never
            // sent before the course is complete.
            if ($mustcomplete && !isset($completed[(int) $posting->userid])) {
                $report->log("  Not sending {$posting->label} for user {$posting->userid}: the course is no longer "
                    . "complete for this learner.");
                if ($posting->attempts === 0) {
                    self::count_unsent($report, [$posting]);
                }
                continue;
            }

            // Drop a grade OCE confirmed since the run was planned, such as one a button posted meanwhile.
            if (isset($confirmed[$posting->destination])) {
                $report->count(self::UNCHANGED);
                continue;
            }

            // Keep the learner.
            $eligible[$i] = $posting;
        }

        // Return the learners who may be sent.
        return $eligible;
    }

    /**
     * Logs, stores and counts the final answer to one posting, and queues a refused request for the administrators.
     *
     * @param report $report The run report.
     * @param \stdClass $posting The posting.
     * @param \stdClass $result The API result, with status, code, detail, requestid, grade and completion_date.
     */
    private static function finish(report $report, \stdClass $posting, \stdClass $result): void {

        // Decide what the answer means.
        $status = self::outcome($result);

        // Describe what was sent, to whom, and OCE's id for the request, for the log.
        $what = "\"{$posting->grade}\" ({$posting->completion_date}) to {$posting->label} for "
            . "learner {$posting->learnerid} (user {$posting->userid})";
        $ref = $result->requestid !== null ? " [request {$result->requestid}]" : '';
        $message = $result->detail;

        if ($status === self::POSTED) {
            // Log the accepted grade, and keep no message unless OCE stores something other than what was sent.
            $report->log("  Posted $what.$ref");
            $message = '';

            // Warn when OCE stores a different date or grade, as it does when the same grade was posted earlier with
            // another date.
            $stored = ($result->grade ?? $posting->grade) . ' ' . ($result->completion_date ?? $posting->completion_date);
            if ($stored !== "{$posting->grade} {$posting->completion_date}") {
                $message = "OCE stores $stored.";
                $report->warn("OCE accepted $what but stores $stored.$ref");
            }
        } else if ($status === self::EXISTS || $status === self::NOTENROLLED) {
            // Log a conflict as skipped, with OCE's reason, since it is not something to fix in Moodle.
            $report->log("  Skipped $what: HTTP 409 {$result->code}: {$result->detail}$ref");
        } else {
            // Log every other answer as an error, with its code and reason.
            $report->error("Could not post $what: HTTP {$result->status}"
                . ($result->code ? " {$result->code}" : '') . ": {$result->detail}$ref");
        }

        // Store the submission with OCE's request id and, for a 200, the grade and date OCE stores, and count it.
        $id = self::record(
            $posting,
            $status,
            $result->status,
            $result->code,
            $message,
            $posting->attempts,
            $result->requestid,
            $status === self::POSTED ? $result : null
        );
        $report->count($status);

        // Queue a bad request or an unknown section for the administrators, unless the same problem was already emailed.
        if (in_array($result->status, [400, 404], true) && !self::emailed($posting, $result)) {
            $report->alertids[] = $id;
        }
    }

    /**
     * Checks whether the administrators were already emailed about the same refusal of the same grade.
     *
     * @param \stdClass $posting The posting.
     * @param \stdClass $result The API result.
     * @return bool True when an earlier, emailed submission had the same destination, grade, date, status and code.
     */
    private static function emailed(\stdClass $posting, \stdClass $result): bool {
        global $DB;

        // Look for an emailed submission with the same grade, date and answer to the same destination.
        $select = "destination = :destination
               AND grade = :grade
               AND completion_date = :completion_date
               AND httpcode = :httpcode
               AND timeemailed > 0";
        $params = [
            'destination' => $posting->destination,
            'grade' => $posting->grade,
            'completion_date' => $posting->completion_date,
            'httpcode' => $result->status,
        ];

        // Match the error code too, or its absence.
        if ($result->code === null) {
            $select .= " AND errorcode IS NULL";
        } else {
            $select .= " AND errorcode = :errorcode";
            $params['errorcode'] = $result->code;
        }

        // Report whether such a submission exists.
        return $DB->record_exists_select(self::TABLE, $select, $params);
    }

    /**
     * Emails the administrators about the bad requests and unknown sections of a run, and marks them as emailed.
     *
     * A submission counts as emailed once one administrator got it or a retry was queued for them, so the next run
     * does not email the same problem again.
     *
     * @param report $report The run report, whose queued submission ids are emailed.
     */
    private static function email_alerts(report $report): void {
        global $DB;

        // Send nothing when nothing was queued.
        if (!$report->alertids) {
            return;
        }

        // Email every administrator, queueing a retry for anyone the email did not reach.
        $count = count($report->alertids);
        $outcome = notifier::email_refusals($report->alertids);

        // Mark the submissions as emailed when the email reached someone or will be tried again.
        if ($outcome->sent || $outcome->queued) {
            [$insql, $params] = $DB->get_in_or_equal($report->alertids);
            $DB->set_field_select(self::TABLE, 'timeemailed', time(), "id $insql", $params);
            $report->log("Emailed {$outcome->sent} administrator(s) about $count refused submission(s).");
        }

        // Say when the email will be tried again for some administrators.
        if ($outcome->queued) {
            $report->warn("Could not email {$outcome->queued} administrator(s) about $count refused submission(s). "
                . "The email is queued to be tried again for each of them.");
        }

        // Report a site with no administrator to email, leaving the problems to be emailed when they happen again.
        if (!$outcome->sent && !$outcome->queued) {
            $report->error("Could not email any administrator about $count refused submission(s). They will be emailed "
                . "when the problem happens again.");
        }

        // Clear the queue.
        $report->alertids = [];
    }

    /**
     * Returns why a grade cannot be sent to a section, or null when it can.
     *
     * @param string $program The program.
     * @param string $grade The grade.
     * @param \stdClass $section The section, with learnerid and grading_scheme.
     * @return \stdClass|null The refusal, with status, message and errorcode, or null.
     */
    private static function refusal(string $program, string $grade, \stdClass $section): ?\stdClass {

        // Refuse a roster row with no usable learner id, such as one whose learner record is missing.
        if (!preg_match(api::LEARNER_ID_PATTERN, $section->learnerid)) {
            $message = $section->learnerid === '' ? 'The roster row has no OCE learner record.'
                : 'The learner id has characters that are not allowed.';
            return (object) ['status' => self::FAILED, 'message' => $message, 'errorcode' => null];
        }

        // Refuse a grade OCE never accepts, such as a Moodle letter with no OCE equivalent or no letter at all.
        $allowed = $program === programs::ODL ? self::LETTER_PATTERN : '/^' . self::PASS . '$/D';
        if (!preg_match($allowed, $grade)) {
            $message = $grade === ''
                ? 'No grade letter fits the course total.'
                : "The Moodle letter \"$grade\" is not a grade OCE accepts. Check the course's grade letters.";
            return (object) ['status' => self::INVALID, 'message' => $message, 'errorcode' => 'invalid_grade'];
        }

        // Refuse a grade the section's grading scheme does not accept, as the API would.
        $pattern = self::SCHEMES[$section->grading_scheme] ?? null;
        if ($pattern !== null && !preg_match($pattern, $grade)) {
            $message = "The grade $grade does not fit the section's {$section->grading_scheme} grading scheme.";
            return (object) ['status' => self::INVALID, 'message' => $message, 'errorcode' => 'invalid_grade'];
        }

        // Find no reason to refuse.
        return null;
    }

    /**
     * Warns when a grade OCE accepted from this plugin no longer matches the grade or date in Moodle.
     *
     * @param report $report The run report.
     * @param \stdClass $posting The posting as it would be sent now.
     * @param \stdClass $previous The confirmed submission.
     * @param string $where The learner and section, for the log.
     */
    private static function warn_changed(report $report, \stdClass $posting, \stdClass $previous, string $where): void {

        // Compare only with a grade this plugin posted, since a grade OCE already held was never sent from here.
        if ($previous->status !== self::POSTED) {
            return;
        }

        // Warn when the grade or the date changed since it was posted.
        $sent = "{$previous->grade} {$previous->completion_date}";
        if ($sent !== "{$posting->grade} {$posting->completion_date}") {
            $report->warn("$where was posted as $sent but is now {$posting->grade} {$posting->completion_date}. "
                . "Posted grades can only be changed in OCE.");
        }
    }

    /**
     * Counts and logs grades left unsent, which are tried again on the next run.
     *
     * @param report $report The run report.
     * @param \stdClass[] $postings The postings that were not sent.
     */
    private static function count_unsent(report $report, array $postings): void {

        // Count and log them, when there are any.
        if ($postings) {
            $report->counts['unsent'] += count($postings);
            $report->log("  Left " . count($postings) . " grade(s) unsent for the next run.");
        }
    }

    /**
     * Decides what an API result means.
     *
     * @param \stdClass $result The result, with status and code.
     * @return string The posting status.
     */
    public static function outcome(\stdClass $result): string {

        // Count only a 200 answer as the grade being posted, which OCE also gives when the same grade is sent again.
        if ($result->status === 200) {
            return self::POSTED;
        }

        // Treat a 409 for a grade that is already there as OCE keeping a different grade.
        if ($result->status === 409 && $result->code === 'grade_already_posted') {
            return self::EXISTS;
        }

        // Treat a 409 for a learner who is not enrolled as such, so it is tried again on a later run.
        if ($result->status === 409 && $result->code === 'not_enrolled') {
            return self::NOTENROLLED;
        }

        // Treat a 400 for a grade outside the section's grading scheme as an invalid grade.
        if ($result->status === 400 && $result->code === 'invalid_grade') {
            return self::INVALID;
        }

        // Treat every other 400, such as a validation error, as a refused request.
        if ($result->status === 400) {
            return self::BADREQUEST;
        }

        // Treat a 404 as OCE not knowing the section.
        if ($result->status === 404) {
            return self::NOTFOUND;
        }

        // Treat every other answer, including no answer at all and any other 2xx, as a failure.
        return self::FAILED;
    }

    /**
     * Builds one plan item.
     *
     * @param string $action The action.
     * @param \stdClass $posting The posting, or the learner when there is no section.
     * @param \stdClass|null $previous The confirmed submission to the same destination, or null.
     * @param string $message The reason a grade is refused, or an empty string.
     * @param string|null $errorcode The error code to store with a refused grade, or null.
     * @return \stdClass The item.
     */
    private static function item(
        string $action,
        \stdClass $posting,
        ?\stdClass $previous = null,
        string $message = '',
        ?string $errorcode = null
    ): \stdClass {

        // Keep everything the run needs to log, store and send the posting.
        return (object) [
            'action' => $action,
            'posting' => $posting,
            'previous' => $previous,
            'message' => $message,
            'errorcode' => $errorcode,
        ];
    }

    /**
     * Returns the submissions OCE accepted or already held, in some courses, keyed by destination.
     *
     * When a destination has several, the latest accepted one wins, and a "grade already posted" answer is used only
     * when no grade was ever accepted from here.
     *
     * @param int[] $courseids The course ids.
     * @return array<string,\stdClass> The submissions, each with status, grade and completion_date.
     */
    private static function confirmed(array $courseids): array {
        global $DB;

        // Collect the confirmed submissions of every course.
        $confirmed = [];

        // Read them in chunks of courses, so no single query gets too many parameters.
        foreach (array_chunk($courseids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cid');
            [$statussql, $statusparams] = $DB->get_in_or_equal([self::POSTED, self::EXISTS], SQL_PARAMS_NAMED, 'st');
            $rs = $DB->get_recordset_select(
                self::TABLE,
                "courseid $insql AND status $statussql AND destination IS NOT NULL",
                $params + $statusparams,
                'id ASC',
                'id, destination, status, grade, completion_date'
            );

            // Keep the latest accepted submission, or the first "already posted" one when none was accepted.
            foreach ($rs as $row) {
                $current = $confirmed[$row->destination] ?? null;
                if ($row->status === self::POSTED || $current === null) {
                    $confirmed[$row->destination] = $row;
                }
            }

            // Release the recordset.
            $rs->close();
        }

        // Return the confirmed submissions.
        return $confirmed;
    }

    /**
     * Stores one submission as its own history row.
     *
     * A refusal made before anything was sent, which a run repeats every time it sees the learner, updates the time of
     * the learner's latest identical refusal instead of adding another row.
     *
     * @param \stdClass $posting The posting.
     * @param string $status The posting status.
     * @param int $httpcode The HTTP status of the last attempt, or 0 when nothing was sent.
     * @param string|null $errorcode The API's error code, or null.
     * @param string $message The detail.
     * @param int $attempts The number of requests sent for this submission.
     * @param string|null $requestid OCE's id for the last request, or null.
     * @param \stdClass|null $accepted The 200 result, whose grade and date OCE stores, or null.
     * @return int The id of the row stored or refreshed.
     */
    private static function record(
        \stdClass $posting,
        string $status,
        int $httpcode,
        ?string $errorcode,
        string $message,
        int $attempts,
        ?string $requestid = null,
        ?\stdClass $accepted = null
    ): int {
        global $DB;

        // Use one time for every time field of this record.
        $now = time();

        // Build the record, cutting each text value to its column's length.
        $record = (object) [
            'sectionid' => $posting->sectionid,
            'userid' => $posting->userid,
            'courseid' => $posting->courseid,
            'cmid' => (int) ($posting->cmid ?? 0),
            'program' => $posting->program,
            'source' => $posting->source ?? self::SOURCE_SCHEDULED,
            'destination' => ($posting->destination ?? '') === '' ? null : $posting->destination,
            'learnerid' => \core_text::substr($posting->learnerid, 0, 64),
            'grade' => \core_text::substr($posting->grade, 0, 20),
            'completion_date' => $posting->completion_date,
            'status' => $status,
            'httpcode' => $httpcode,
            'errorcode' => $errorcode === null ? null : \core_text::substr($errorcode, 0, 50),
            'message' => \core_text::substr($message, 0, 1333),
            'attempts' => $attempts,
            'requestid' => $requestid,
            'oce_grade' => $accepted->grade ?? null,
            'oce_completion_date' => $accepted->completion_date ?? null,
            'timemodified' => $now,
        ];

        // Refresh the learner's latest row in the section instead of adding one, when it is the same unsent refusal.
        if ($attempts === 0) {
            $latest = $DB->get_records(
                self::TABLE,
                ['sectionid' => $record->sectionid, 'userid' => $record->userid],
                'id DESC',
                'id, status, grade, completion_date, message, attempts',
                0,
                1
            );
            $latest = reset($latest);
            if (
                $latest && (int) $latest->attempts === 0 && $latest->status === $status && $latest->grade === $record->grade
                    && $latest->completion_date === $record->completion_date
                    && (string) $latest->message === $record->message
            ) {
                $DB->set_field(self::TABLE, 'timemodified', $now, ['id' => $latest->id]);
                return (int) $latest->id;
            }
        }

        // Add the submission as a new row.
        $record->timecreated = $now;
        $id = (int) $DB->insert_record(self::TABLE, $record);

        // Add one row for each request sent, with the documented fields of OCE's answer to it.
        foreach ($posting->log ?? [] as $n => $entry) {
            $r = $entry->result;
            $DB->insert_record(self::ATTEMPTS_TABLE, (object) [
                'postingid' => $id,
                'attempt' => $n + 1,
                'timesent' => $entry->time,
                'httpcode' => $r->status,
                'errorcode' => $r->code,
                'detail' => $r->detail,
                'requestid' => $r->requestid,
                'bodyrequestid' => $r->bodyrequestid,
                'oce_sectionid' => $r->sectionid,
                'oce_student_number' => $r->student_number,
                'oce_grade' => $r->grade,
                'oce_completion_date' => $r->completion_date,
            ]);
        }

        // Return the new row's id.
        return $id;
    }

    /**
     * Deletes some submissions and the attempts stored for them.
     *
     * @param string $select The condition on the postings table, with named parameters.
     * @param array $params The parameters.
     */
    public static function delete_postings(string $select, array $params): void {
        global $DB;

        // Delete the attempts of the matching submissions first, then the submissions.
        $DB->delete_records_select(
            self::ATTEMPTS_TABLE,
            "postingid IN (SELECT id FROM {local_pg_oce_postings} WHERE $select)",
            $params
        );
        $DB->delete_records_select(self::TABLE, $select, $params);
    }
}
