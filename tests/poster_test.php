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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/gradelib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(poster::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(selector::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(api::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(finals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(programs::class)]
/**
 * Tests who is posted, what is posted and how API answers are recorded, against a fake OCE API.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pg_oce\poster
 * @covers     \local_pg_oce\selector
 * @covers     \local_pg_oce\api
 * @covers     \local_pg_oce\finals
 * @covers     \local_pg_oce\programs
 */
final class poster_test extends \advanced_testcase {
    /** @var string The fake API's domain root. */
    private const ROOT = 'https://api.example.com';

    /** @var string The learner id most tests use, in the API's UUID form. */
    private const LEARNER = 'b7651859-4f14-410e-9a62-2a95501155b5';

    /** @var array The requests the fake API received. */
    private array $calls = [];

    /** @var array<string,array> Queued responses by learner id, each a list used in order. */
    private array $answers = [];

    /** @var \stdClass The ODL category. */
    private \stdClass $odlcat;

    /** @var \stdClass The PD category. */
    private \stdClass $pdcat;

    /** @var int The id of the student role. */
    private int $studentrole;

    /** @var int The next OCE section id to use. */
    private int $nextsection = 100;

    /** @var array What the fake API changes in Moodle after its first answer: drop (a learner id) or retag (a cmid). */
    private array $afterfirst = [];

    /**
     * Configures the plugin with an ODL category, a PD category and the "Final" tag.
     */
    protected function setUp(): void {
        global $DB;

        // Run Moodle's own setup, and undo every change after each test.
        parent::setUp();
        $this->resetAfterTest();

        // Create one top-level category for each program, and keep them as plain records.
        $gen = $this->getDataGenerator();
        $odl = $gen->create_category(['name' => 'ODL']);
        $pd = $gen->create_category(['name' => 'PD']);
        $this->odlcat = $DB->get_record('course_categories', ['id' => $odl->id]);
        $this->pdcat = $DB->get_record('course_categories', ['id' => $pd->id]);

        // Find the student role, which learners are enrolled with.
        $this->studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);

        // Point at the fake API with this plugin's token, and give enrol_oce a different one that must never be sent.
        set_config('domainroot', self::ROOT, 'local_pg_oce');
        set_config('gradeendpoint', api::DEFAULT_ENDPOINT, 'local_pg_oce');
        set_config('token', 'grade-token', 'local_pg_oce');
        set_config('token', 'enrol-token', 'enrol_oce');
        set_config('concurrency', 3, 'local_pg_oce');

        // Put each program in its own category, counting subcategories, with the default window and threshold.
        set_config('ocategories', $odl->id, 'local_pg_oce');
        set_config('pcategories', $pd->id, 'local_pg_oce');
        set_config('includesubcategories', 1, 'local_pg_oce');
        set_config('odl_daysprior', 7, 'local_pg_oce');
        set_config('pd_daysprior', 7, 'local_pg_oce');
        set_config('passthreshold', 70, 'local_pg_oce');

        // Use the D1 plugin's PD exclusions.
        set_config('pdexcludefullname', 'Master ', 'local_pg_oce');
        set_config('pdexcludeshortname', "LCCON.Online\nLCRES.Online", 'local_pg_oce');

        // Create the "Final" tag in the course module collection as a standard tag, and choose it.
        $collection = \core_tag_area::get_collection('core', 'course_modules');
        $tag = \core_tag_tag::create_if_missing($collection, ['Final'], true)['final'];
        set_config('finaltag', $tag->id, 'local_pg_oce');

        // Forget any category map and course total items from an earlier test.
        programs::reset();
        selector::reset();

        // Answer every request from the fake API, with no wait between retries.
        api::set_transport([$this, 'answer'], 0);
    }

    /**
     * Puts Moodle's HTTP client back after each test.
     */
    protected function tearDown(): void {

        // Stop answering requests from the fake API, so no other test uses it by accident.
        api::set_transport(null);

        // Put the batch size back to its default.
        poster::$batchsize = 50;

        // Run Moodle's own teardown.
        parent::tearDown();
    }

    /**
     * Answers one request as the fake API, from the queued answers for its learner id.
     *
     * @param string $method The HTTP method.
     * @param string $url The URL.
     * @param array $headers The headers keyed by name.
     * @param string $body The JSON body.
     * @return array The response, with status, body and error.
     */
    public function answer(string $method, string $url, array $headers, string $body): array {

        // Keep the request, with its body decoded, so the tests can check it.
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => json_decode($body, true)];

        // Read the learner id from the end of the URL.
        preg_match('#/grades/([^/]+)/$#', $url, $m);
        $learnerid = urldecode($m[1]);

        // Make the change in Moodle that this test asked for after the first answer, such as dropping a learner.
        if (count($this->calls) === 1) {
            $this->change_after_first();
        }

        // Echo the request id, as OCE does.
        $echo = ['requestid' => $headers['X-Request-ID'] ?? ''];

        // Give the next queued answer for this learner id, when there is one.
        if (!empty($this->answers[$learnerid])) {
            return array_shift($this->answers[$learnerid]) + $echo;
        }

        // Accept the grade otherwise, answering with what OCE stores.
        $sent = json_decode($body, true);
        preg_match('#/(\d+)/grades/#', $url, $section);
        return ['status' => 200, 'error' => '', 'body' => json_encode(['section_id' => (int) $section[1],
            'student_number' => $learnerid, 'grade' => $sent['grade'], 'completion_date' => $sent['completion_date']])] + $echo;
    }

    /**
     * Makes the change in Moodle that a test asked the fake API to make after its first answer.
     */
    private function change_after_first(): void {
        global $DB;

        // Drop a learner from their section, as an OCE enrollment sync would.
        if (isset($this->afterfirst['drop'])) {
            $DB->set_field('enrol_oce_enrollments', 'status', 'dropped', ['learnerid' => $this->afterfirst['drop']]);
        }

        // Tag a second activity as the final, as a teacher would.
        if (isset($this->afterfirst['retag'])) {
            $this->tag($this->afterfirst['retag']);
        }

        // Mark a learner's course completion for recalculation, as Moodle does when a criterion changes.
        if (isset($this->afterfirst['reaggregate'])) {
            $DB->set_field('course_completions', 'reaggregate', time(), ['userid' => $this->afterfirst['reaggregate']]);
        }
    }

    /**
     * Creates a course with a tagged final of the given module type, and an OCE section mapped to it.
     *
     * @param \stdClass $category The category.
     * @param string $modname The final's module, such as assign or quiz.
     * @param array $course Extra course fields.
     * @param string $scheme The section's grading scheme.
     * @return array The course, the final's module instance and the section id.
     */
    private function course(
        \stdClass $category,
        string $modname = 'assign',
        array $course = [],
        string $scheme = 'letter'
    ): array {
        global $DB;

        // Create the course with completion on and a completion criterion, and its final out of 100, tagged as the final.
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['category' => $category->id, 'enablecompletion' => 1] + $course);
        $DB->insert_record('course_completion_criteria', (object) ['course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_SELF]);
        $final = $gen->create_module($modname, ['course' => $course->id, 'grade' => 100]);
        $this->tag($final->cmid);

        // Map an OCE section to the course.
        $sectionid = $this->nextsection++;
        $DB->insert_record('enrol_oce_sections', (object) [
            'sectionid' => $sectionid, 'course_code' => 'ACCT1001', 'code' => (string) $sectionid,
            'section_number' => (string) $sectionid, 'title' => 'Accounting', 'status' => 'active',
            'grading_scheme' => $scheme, 'courseid' => $course->id, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        // Return what the tests need to build on.
        return [$course, $final, $sectionid];
    }

    /**
     * Tags a course module with the final tag.
     *
     * @param int $cmid The course module id.
     */
    private function tag(int $cmid): void {

        // Add the "Final" tag to the course module, as a teacher would in its settings.
        \core_tag_tag::add_item_tag('core', 'course_modules', $cmid, \context_module::instance($cmid), 'Final');
    }

    /**
     * Creates a learner enrolled through OCE in a section, with a learner id and a different student number.
     *
     * @param \stdClass $course The course.
     * @param int $sectionid The OCE section id.
     * @param string $learnerid The learner id, which is what the API is sent.
     * @param string $status The roster status.
     * @return \stdClass The user.
     */
    private function learner(\stdClass $course, int $sectionid, string $learnerid, string $status = 'enrolled'): \stdClass {
        global $DB;

        // Create the user and enroll them through the course's OCE enrollment instance.
        $user = $this->getDataGenerator()->create_user();
        $plugin = enrol_get_plugin('oce');
        $instance = $plugin->get_or_create_instance($course);
        $plugin->enrol_user($instance, $user->id, $this->studentrole);

        // Store the learner as the OCE enrollment plugin would, with a student number that must never be sent.
        $DB->insert_record('enrol_oce_learners', (object) [
            'learnerid' => $learnerid, 'userid' => $user->id, 'student_number' => 'S-' . $user->id,
            'email' => $user->email, 'matchstatus' => 'matched', 'timecreated' => time(), 'timemodified' => time(),
        ]);

        // Store the learner's roster row in the section, with the given roster status.
        $DB->insert_record('enrol_oce_enrollments', (object) [
            'sectionid' => $sectionid, 'learnerid' => $learnerid, 'status' => $status, 'userid' => $user->id,
            'courseid' => $course->id, 'moodlestatus' => 'enrolled', 'timecreated' => time(), 'timemodified' => time(),
        ]);

        // Return the user.
        return $user;
    }

    /**
     * Gives a learner a grade on an activity and recalculates the course total.
     *
     * @param \stdClass $course The course.
     * @param string $modname The module name.
     * @param \stdClass $instance The module instance.
     * @param int $userid The user id.
     * @param float $grade The grade out of 100.
     */
    private function grade(\stdClass $course, string $modname, \stdClass $instance, int $userid, float $grade): void {

        // Find the activity's grade item and give the learner the grade.
        $item = \grade_item::fetch(['courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => $modname,
            'iteminstance' => $instance->id]);
        $item->update_final_grade($userid, $grade, 'test');

        // Recalculate the course total, as the gradebook would.
        grade_regrade_final_grades($course->id);
    }

    /**
     * Marks a learner's latest assignment submission as submitted at a time.
     *
     * @param \stdClass $assign The assignment.
     * @param int $userid The user id.
     * @param int $time The submission time.
     */
    private function submit(\stdClass $assign, int $userid, int $time): void {
        global $DB;

        // Store a latest submission with the submitted status at the given time.
        $DB->insert_record('assign_submission', (object) [
            'assignment' => $assign->id, 'userid' => $userid, 'timecreated' => $time, 'timemodified' => $time,
            'status' => 'submitted', 'latest' => 1, 'attemptnumber' => 0, 'groupid' => 0,
        ]);
    }

    /**
     * Marks a course complete for a learner.
     *
     * @param \stdClass $course The course.
     * @param int $userid The user id.
     */
    private function complete(\stdClass $course, int $userid): void {
        global $DB;

        // Store a finished course completion that is not waiting to be recalculated.
        $DB->insert_record('course_completions', (object) [
            'userid' => $userid, 'course' => $course->id, 'timeenrolled' => 0, 'timestarted' => 0,
            'timecompleted' => time(), 'reaggregate' => 0,
        ]);
    }

    /**
     * Sets every grade time of a learner in a course, to move them in or out of the window.
     *
     * @param \stdClass $course The course.
     * @param int $userid The user id.
     * @param int $time The time.
     */
    private function age_grades(\stdClass $course, int $userid, int $time): void {
        global $DB;

        // Find every grade item in the course.
        $itemids = $DB->get_fieldset_select('grade_items', 'id', "courseid = ?", [$course->id]);

        // Set the time of each of the learner's grades in those items.
        [$insql, $params] = $DB->get_in_or_equal($itemids);
        $DB->set_field_select(
            'grade_grades',
            'timemodified',
            $time,
            "userid = ? AND itemid $insql",
            array_merge([$userid], $params)
        );
    }

    /**
     * Sets up an ODL learner who submitted the final, completed the course and has a course total.
     *
     * @param float $grade The course total out of 100.
     * @param string $learnerid The learner id.
     * @return array The course, the assignment, the section id, the user and the submission time.
     */
    private function odl_learner(float $grade = 85, string $learnerid = self::LEARNER): array {

        // Create an ODL course with a tagged assignment and an enrolled learner.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        $user = $this->learner($course, $sectionid, $learnerid);

        // Submit the final at a fixed time, grade it, and complete the course.
        $submitted = make_timestamp(2026, 12, 1, 15, 0, 0);
        $this->submit($assign, $user->id, $submitted);
        $this->grade($course, 'assign', $assign, $user->id, $grade);
        $this->complete($course, $user->id);

        // Return what the tests need to build on.
        return [$course, $assign, $sectionid, $user, $submitted];
    }

    /**
     * Formats a time as a date in the server's timezone, as the plugin sends it.
     *
     * @param int $time The time.
     * @return string The date in YYYY-MM-DD format.
     */
    private function ymd(int $time): string {

        // Format the time in the server's timezone, which is how the plugin dates its grades.
        return (new \DateTime('@' . $time))->setTimezone(\core_date::get_server_timezone_object())->format('Y-m-d');
    }

    /**
     * Tests that an ODL learner is posted the gradebook letter with the submission date, as one PUT.
     */
    public function test_odl_assignment_posts_letter(): void {
        global $DB;

        // Set up a learner with 85%, which is a B with Moodle's default letters.
        [, $assign, $sectionid, $user, $submitted] = $this->odl_learner(85);

        // Run the scheduled ODL posting.
        $report = poster::run_scheduled(programs::ODL, false);

        // Check that one PUT went to the section's grade endpoint with the token, JSON and an idempotency key.
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame('PUT', $call['method']);
        $this->assertSame(self::ROOT . "/api/something/version/yep/$sectionid/grades/" . self::LEARNER . '/', $call['url']);
        $this->assertStringNotContainsString('S-' . $user->id, $call['url']);
        $this->assertSame('Bearer grade-token', $call['headers']['Authorization']);
        $this->assertSame('application/json', $call['headers']['Content-Type']);
        $this->assertStringStartsWith("pg-oce-$sectionid-" . self::LEARNER . '-', $call['headers']['Idempotency-Key']);

        // Check that the body holds the letter and the submission date.
        $date = $this->ymd($submitted);
        $this->assertSame(['grade' => 'B', 'completion_date' => $date], $call['body']);

        // Check the submission is stored as accepted with its learner id, destination, source, final and one attempt.
        $row = $DB->get_record(poster::TABLE, ['sectionid' => $sectionid, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertSame(poster::POSTED, $row->status);
        $this->assertSame(self::LEARNER, $row->learnerid);
        $this->assertSame('B', $row->grade);
        $this->assertSame(hash('sha256', $call['url']), $row->destination);
        $this->assertSame(poster::SOURCE_SCHEDULED, $row->source);
        $this->assertEquals(get_coursemodule_from_instance('assign', $assign->id)->id, $row->cmid);
        $this->assertEquals(1, $row->attempts);
        $this->assertSame($call['headers']['X-Request-ID'], $row->requestid);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row->requestid);
        $this->assertSame(1, $report->counts['posted']);
    }

    /**
     * Tests that a scheduled run does not send a grade OCE already accepted, but a course button does, as a new row.
     */
    public function test_scheduled_skips_posted_and_button_resends(): void {
        global $DB;

        // Post the learner's grade once.
        [$course] = $this->odl_learner();
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(1, $this->calls);

        // Check that the next scheduled run sends nothing and counts the grade as already posted.
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $report->counts['unchanged']);

        // Check that the course button sends it again, and records the API's "already posted" answer.
        $this->answers[self::LEARNER][] = ['status' => 409, 'body' => '{"code":"grade_already_posted","detail":"Already."}',
            'error' => ''];
        $report = poster::run_course($course->id, false, false);
        $this->assertCount(2, $this->calls);
        $this->assertSame(1, $report->counts['exists']);

        // Check that each submission has its own row, and that the first acceptance was kept.
        $rows = array_values($DB->get_records(poster::TABLE, null, 'id'));
        $this->assertCount(2, $rows);
        $this->assertSame([poster::POSTED, poster::EXISTS], [$rows[0]->status, $rows[1]->status]);
        $this->assertSame([poster::SOURCE_SCHEDULED, poster::SOURCE_RECENT], [$rows[0]->source, $rows[1]->source]);

        // Check that a later scheduled run still sees the grade as accepted.
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertCount(2, $this->calls);
        $this->assertSame(1, $report->counts['unchanged']);
    }

    /**
     * Tests that a changed grade after posting is reported but not sent by the scheduled run.
     */
    public function test_changed_grade_after_posting_is_warned(): void {

        // Post a B.
        [$course, $assign, , $user] = $this->odl_learner(85);
        poster::run_scheduled(programs::ODL, false);

        // Raise the grade to an A, and run again.
        $this->grade($course, 'assign', $assign, $user->id, 95);
        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing more was sent, and that the change was warned about.
        $this->assertCount(1, $this->calls);
        $this->assertCount(1, $report->warnings);
        $this->assertStringContainsString('is now A', $report->warnings[0]);
    }

    /**
     * Tests how each API error is recorded, and that a learner who was not enrolled is tried again.
     */
    public function test_api_errors_are_recorded(): void {
        global $DB;
        [, , $sectionid, $user] = $this->odl_learner();

        // Queue three errors, one for each run.
        $this->answers[self::LEARNER] = [
            ['status' => 409, 'body' => '{"code":"not_enrolled","detail":"Not enrolled."}', 'error' => ''],
            ['status' => 400, 'body' => '{"code":"invalid_grade","detail":"Bad grade."}', 'error' => ''],
            ['status' => 422, 'body' => '{"detail":"Unprocessable."}', 'error' => ''],
        ];

        // Run once per error, and check that each was stored as a new row with its status and code.
        $expected = [poster::NOTENROLLED => 'not_enrolled', poster::INVALID => 'invalid_grade', poster::FAILED => null];
        foreach ($expected as $status => $code) {
            poster::run_scheduled(programs::ODL, false);
            $rows = $DB->get_records(poster::TABLE, ['sectionid' => $sectionid, 'userid' => $user->id], 'id DESC');
            $row = reset($rows);
            $this->assertSame($status, $row->status);
            $this->assertSame($code, $row->errorcode);
        }

        // Check that every run sent the grade again as its own submission, and that the last message was kept.
        $this->assertCount(3, $this->calls);
        $this->assertSame(3, $DB->count_records(poster::TABLE));
        $this->assertSame('Unprocessable.', $row->message);
    }

    /**
     * Tests that a transient failure is retried with the same idempotency key.
     */
    public function test_transient_failure_is_retried_with_same_key(): void {
        global $DB;

        // Answer the first attempt with HTTP 503 and the second with a network error.
        $this->odl_learner();
        $this->answers[self::LEARNER] = [
            ['status' => 503, 'body' => '', 'error' => ''],
            ['status' => 0, 'body' => '', 'error' => 'Connection reset'],
        ];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that the third attempt went through with the first attempt's idempotency key, as one submission.
        $this->assertCount(3, $this->calls);
        $this->assertSame($this->calls[0]['headers']['Idempotency-Key'], $this->calls[2]['headers']['Idempotency-Key']);
        $this->assertSame(1, $report->counts['posted']);
        $this->assertEquals(3, $DB->get_field(poster::TABLE, 'attempts', []));
    }

    /**
     * Tests that ODL needs course completion, and that the window limits scheduled runs but not "Post all".
     */
    public function test_odl_completion_and_window(): void {
        global $DB;
        [$course, , , $user] = $this->odl_learner();

        // A learner who has not completed the course is not posted.
        $DB->delete_records('course_completions', ['userid' => $user->id]);
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(0, $this->calls);

        // Complete the course again for the rest of the test.
        $this->complete($course, $user->id);

        // A learner whose grades, submission and completion predate the window posts only via "Post all".
        $old = time() - 30 * DAYSECS;
        $DB->set_field('assign_submission', 'timemodified', $old, ['userid' => $user->id]);
        $DB->set_field('course_completions', 'timecompleted', $old, ['userid' => $user->id]);
        $this->age_grades($course, $user->id, $old);

        // Check that neither the scheduled run nor "Post recent grades" sends it.
        poster::run_scheduled(programs::ODL, false);
        poster::run_course($course->id, false, false);
        $this->assertCount(0, $this->calls);

        // Check that "Post all grades" does.
        poster::run_course($course->id, true, false);
        $this->assertCount(1, $this->calls);
    }

    /**
     * Tests that an ODL learner is never posted before the course is complete, and is posted as soon as it is, even
     * when their submission and grades are older than the window.
     */
    public function test_odl_waits_for_late_completion(): void {
        global $DB;

        // Set up a learner whose submission and grades are a month old, with no course completion yet.
        [$course, , , $user] = $this->odl_learner();
        $old = time() - 30 * DAYSECS;
        $DB->set_field('assign_submission', 'timemodified', $old, ['userid' => $user->id]);
        $this->age_grades($course, $user->id, $old);
        $DB->delete_records('course_completions', ['userid' => $user->id]);

        // Check that neither a run nor "Post all grades" sends anything while the course is incomplete.
        poster::run_scheduled(programs::ODL, false);
        poster::run_course($course->id, true, false);
        $this->assertCount(0, $this->calls);

        // Check that a completion waiting to be recalculated still holds the grade back.
        $this->complete($course, $user->id);
        $DB->set_field('course_completions', 'reaggregate', time(), ['userid' => $user->id]);
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(0, $this->calls);

        // Check that the scheduled run sends it once the completion is settled, since the completion is recent.
        $DB->set_field('course_completions', 'reaggregate', 0, ['userid' => $user->id]);
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(1, $this->calls);
    }

    /**
     * Tests that a learner whose completion is being recalculated before a retry is not sent again.
     */
    public function test_completion_rechecked_before_retry(): void {

        // Answer the first attempt with a server error, and mark the completion for recalculation before the retry.
        [, , , $user] = $this->odl_learner();
        $this->answers[self::LEARNER] = [['status' => 503, 'body' => '', 'error' => '']];
        $this->afterfirst = ['reaggregate' => $user->id];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that only the first attempt went out, and that it was stored as failed.
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $report->counts['failed']);
        $this->assertSame(0, $report->counts['posted']);
    }

    /**
     * Tests that PD needs course completion only when "PD requires course completion" is on.
     */
    public function test_pd_completion_setting(): void {
        global $DB;
        $this->redirectEmails();

        // Set up two PD learners who pass the final and the course total, with no course completion.
        $learners = [];
        foreach (['P-A', 'P-B'] as $learnerid) {
            [$course, $assign, $sectionid] = $this->course($this->pdcat, 'assign', [], 'pass_fail');
            $user = $this->learner($course, $sectionid, $learnerid);
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $learners[] = [$course, $user];
        }

        // Check that with the setting off, as by default, PD posts without course completion.
        poster::run_course($learners[0][0]->id, false, false);
        $this->assertCount(1, $this->calls);

        // Turn the setting on, and check that the second learner is held back and their course reported.
        set_config('pd_requirecompletion', 1, 'local_pg_oce');
        [$course, $user] = $learners[1];
        $report = poster::run_scheduled(programs::PD, false);
        $this->assertCount(1, $this->calls);
        $DB->delete_records('course_completion_criteria', ['course' => $course->id]);
        $this->assertArrayHasKey($course->id, completion_audit::problems(null, programs::PD));
        $DB->insert_record('course_completion_criteria', (object) ['course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_SELF]);

        // Check that the grade goes out once the learner completes the course.
        $this->complete($course, $user->id);
        poster::run_scheduled(programs::PD, false);
        $this->assertCount(2, $this->calls);
        $this->assertSame('Pass', $this->calls[1]['body']['grade']);

        // Check that the preview key changes with the setting, so a stale preview cannot post.
        $key = poster::preview_key($course->id, programs::PD);
        set_config('pd_requirecompletion', 0, 'local_pg_oce');
        $this->assertNotSame($key, poster::preview_key($course->id, programs::PD));
    }

    /**
     * Tests the ODL quiz path, whose date is the latest finished attempt.
     */
    public function test_odl_quiz_uses_latest_attempt(): void {
        global $DB;

        // Set up a learner with 72% on a tagged quiz, which is a C- with Moodle's default letters.
        [$course, $quiz, $sectionid] = $this->course($this->odlcat, 'quiz');
        $user = $this->learner($course, $sectionid, 'X-9');
        $this->grade($course, 'quiz', $quiz, $user->id, 72);
        $this->complete($course, $user->id);

        // Store two finished attempts, the later one in December.
        $times = [make_timestamp(2026, 11, 20, 12), make_timestamp(2026, 12, 3, 12)];
        foreach ($times as $i => $time) {
            $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => $i + 1, 'uniqueid' => 900000 + $i,
                'layout' => '', 'state' => 'finished', 'timestart' => $time - 600, 'timefinish' => $time,
                'timemodified' => $time, 'preview' => 0, 'currentpage' => 0,
            ]);
        }

        poster::run_scheduled(programs::ODL, false);

        // Check that the grade is dated by the later attempt.
        $this->assertCount(1, $this->calls);
        $this->assertSame(['grade' => 'C-', 'completion_date' => $this->ymd($times[1])], $this->calls[0]['body']);
    }

    /**
     * Tests that letters set on a parent category are used, as the gradebook uses them.
     */
    public function test_letters_come_from_parent_category(): void {
        global $DB;

        // Set up a learner with 85%, which is a B with Moodle's default letters.
        [$course] = $this->odl_learner(85);

        // Give the course's category its own letters, where 80% or more is an A.
        $context = \context_coursecat::instance($this->odlcat->id);
        foreach (['A' => 80, 'F' => 0] as $letter => $boundary) {
            $DB->insert_record('grade_letters', (object) ['contextid' => $context->id, 'lowerboundary' => $boundary,
                'letter' => $letter]);
        }

        // Forget the letters Moodle has cached.
        \cache::make('core', 'grade_letters')->purge();

        // Post every grade in the course.
        poster::run_course($course->id, true, false);

        // Check that the category's letter was sent instead of the default one.
        $this->assertCount(1, $this->calls);
        $this->assertSame('A', $this->calls[0]['body']['grade']);
    }

    /**
     * Tests that a grade the section's scheme refuses is recorded without a request.
     */
    public function test_grade_outside_scheme_is_not_sent(): void {
        global $DB;

        // Set up an ODL learner, who gets a letter, in a section that only takes Pass or Fail.
        [$course, $assign, $sectionid] = $this->course($this->odlcat, 'assign', [], 'pass_fail');
        $user = $this->learner($course, $sectionid, 'X-2');
        $this->submit($assign, $user->id, time());
        $this->grade($course, 'assign', $assign, $user->id, 90);
        $this->complete($course, $user->id);

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing was sent, and that the posting was stored and counted as invalid.
        $this->assertCount(0, $this->calls);
        $this->assertSame(1, $report->counts['invalid']);
        $this->assertSame(poster::INVALID, $DB->get_field(poster::TABLE, 'status', ['userid' => $user->id]));
    }

    /**
     * Tests that only roster statuses mapped to Enroll are posted, and a roster row needs its OCE learner record.
     */
    public function test_roster_status_and_learner_record(): void {
        global $DB;

        // Set up one learner whose roster status is dropped and one whose OCE learner record is missing.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        $dropped = $this->learner($course, $sectionid, 'L-3', 'dropped');
        $nonumber = $this->learner($course, $sectionid, 'L-4');
        $DB->delete_records('enrol_oce_learners', ['learnerid' => 'L-4']);

        // Give both of them everything else they need to qualify.
        foreach ([$dropped, $nonumber] as $user) {
            $this->submit($assign, $user->id, time());
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $this->complete($course, $user->id);
        }

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing was sent, that the dropped learner had no section, and the other one failed.
        $this->assertCount(0, $this->calls);
        $this->assertSame(1, $report->counts['nosection']);
        $this->assertSame(1, $report->counts['failed']);
        $this->assertSame(poster::FAILED, $DB->get_field(poster::TABLE, 'status', ['userid' => $nonumber->id]));
    }

    /**
     * Tests the PD threshold on both the final and the course total, and that it can be changed.
     */
    public function test_pd_pass_threshold(): void {
        global $DB;

        // Set up a PD learner with 75% on the final, which is also their course total.
        [$course, $assign, $sectionid] = $this->course($this->pdcat, 'assign', [], 'pass_fail');
        $user = $this->learner($course, $sectionid, 'P-1');
        $this->grade($course, 'assign', $assign, $user->id, 75);

        // Complete the final with a passing grade on a fixed date.
        $cm = get_coursemodule_from_instance('assign', $assign->id);
        $completed = make_timestamp(2026, 12, 10, 9);
        $DB->insert_record('course_modules_completion', (object) ['coursemoduleid' => $cm->id, 'userid' => $user->id,
            'completionstate' => COMPLETION_COMPLETE_PASS, 'timemodified' => time()]);
        $DB->set_field('course_modules_completion', 'timemodified', $completed, ['userid' => $user->id]);

        // Check that nothing is sent when the threshold is above the learner's grades.
        set_config('passthreshold', 80, 'local_pg_oce');
        poster::run_scheduled(programs::PD, false);
        $this->assertCount(0, $this->calls);

        // Check that Pass is sent, dated by the completion, once the threshold is met.
        set_config('passthreshold', 75, 'local_pg_oce');
        poster::run_scheduled(programs::PD, false);
        $this->assertCount(1, $this->calls);
        $this->assertSame(['grade' => 'Pass', 'completion_date' => $this->ymd($completed)], $this->calls[0]['body']);
    }

    /**
     * Tests the PD name exclusions and that subcategories follow the setting.
     */
    public function test_pd_exclusions_and_subcategories(): void {
        global $DB;

        // Set up a PD learner in a "Master" course inside a subcategory of the PD category.
        $sub = $DB->get_record(
            'course_categories',
            ['id' => $this->getDataGenerator()->create_category(['parent' => $this->pdcat->id])->id]
        );
        [$course, $assign, $sectionid] = $this->course($sub, 'assign', ['fullname' => 'Master copy'], 'pass_fail');
        $user = $this->learner($course, $sectionid, 'P-2');
        $this->grade($course, 'assign', $assign, $user->id, 90);

        // Check that the "Master " exclusion stops the course from being posted.
        poster::run_scheduled(programs::PD, false);
        $this->assertCount(0, $this->calls);

        // Check that the course is posted once the exclusion is removed, because subcategories count.
        set_config('pdexcludefullname', '', 'local_pg_oce');
        poster::run_scheduled(programs::PD, false);
        $this->assertCount(1, $this->calls);

        // Check that the course leaves the program when subcategories stop counting.
        set_config('includesubcategories', 0, 'local_pg_oce');
        programs::reset();
        $this->assertNull(programs::course_program($course));
    }

    /**
     * Tests that an activity without the tag is not a final, even when it is submitted and graded.
     */
    public function test_untagged_activity_is_not_final(): void {

        // Set up a course whose tagged final is untouched, and a second, untagged assignment.
        [$course, , $sectionid] = $this->course($this->odlcat);
        $other = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 100]);

        // Submit and grade only the untagged assignment, and complete the course.
        $user = $this->learner($course, $sectionid, 'X-4');
        $this->submit($other, $user->id, time());
        $this->grade($course, 'assign', $other, $user->id, 90);
        $this->complete($course, $user->id);

        // Check that nothing is sent.
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(0, $this->calls);
    }

    /**
     * Tests that the final tag audit emails every course with a problem in one email, every time, until it is fixed.
     */
    public function test_final_tag_audit_resends_every_problem(): void {
        // Catch the emails instead of sending them.
        $sink = $this->redirectEmails();

        // One course has two tagged finals, one OCE course has none, and one course without OCE has none.
        [$multi] = $this->course($this->odlcat);
        $second = $this->getDataGenerator()->create_module('quiz', ['course' => $multi->id]);
        $this->tag($second->cmid);
        [$none, $untagged] = $this->course($this->odlcat);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $untagged->cmid);
        $unmapped = $this->getDataGenerator()->create_course(['category' => $this->odlcat->id]);

        // Check that a posting run warns but emails no one, which is left to the audit.
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertCount(2, $report->warnings);
        $this->assertCount(0, $sink->get_messages());

        // Two audits each send one email listing both courses and activities, with no non-OCE course.
        foreach ([1, 2] as $run) {
            $sink->clear();
            finals::audit(report::start('audit', false));
            $messages = $sink->get_messages();
            $this->assertCount(1, $messages, "Audit $run");
            $this->assertSame('Final grade Tagging problems for 2 courses', $messages[0]->subject);
            $body = quoted_printable_decode($messages[0]->body);
            $this->assertStringContainsString('/course/view.php?id=' . $multi->id, $body);
            $this->assertStringContainsString('/mod/quiz/view.php?id=' . $second->cmid, $body);
            $this->assertStringContainsString('/course/view.php?id=' . $none->id, $body);
            $this->assertDoesNotMatchRegularExpression('#/course/view\.php\?id=' . $unmapped->id . '(?!\d)#', $body);
        }

        // Fix the course with two finals, and check that the next email lists only the course still without one.
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $second->cmid);
        $sink->clear();
        finals::audit(report::start('audit', false));
        $this->assertSame('Final grade Tagging problems for 1 course', $sink->get_messages()[0]->subject);
        $body = quoted_printable_decode($sink->get_messages()[0]->body);
        $this->assertStringContainsString('/course/view.php?id=' . $none->id, $body);
        $this->assertDoesNotMatchRegularExpression('#/course/view\.php\?id=' . $multi->id . '(?!\d)#', $body);

        // Fix the last course, and check that no email is sent.
        $this->tag($untagged->cmid);
        $sink->clear();
        finals::audit(report::start('audit', false));
        $this->assertCount(0, $sink->get_messages());
    }

    /**
     * Tests that the audit checks every mapped course whatever its category, and emails the contacts and administrators.
     */
    public function test_audit_covers_mapped_courses_and_emails_contacts(): void {
        global $DB;
        $sink = $this->redirectEmails();

        // Keep the tag in use, and map a course outside both programs' categories with no tagged final.
        $this->course($this->odlcat);
        $other = $DB->get_record('course_categories', ['id' => $this->getDataGenerator()->create_category()->id]);
        [$outside, $untagged] = $this->course($other);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $untagged->cmid);

        // Name an active contact, and one who does not exist.
        $contact = $this->getDataGenerator()->create_user(['username' => 'ocecontact']);
        set_config('contacts', 'OCEContact, nobody', 'enrol_oce');

        $report = report::start('audit', false);
        finals::audit($report);

        // Check the contact and the admin each got the email, and the missing user was noted.
        $messages = $sink->get_messages();
        $this->assertEqualsCanonicalizing([$contact->email, get_admin()->email], array_column($messages, 'to'));
        foreach ($messages as $message) {
            $this->assertStringContainsString('/course/view.php?id=' . $outside->id, quoted_printable_decode($message->body));
        }
        $this->assertStringContainsString('nobody', implode("\n", $report->warnings));
    }

    /**
     * Tests that each audit email goes to its own chosen users, falls back to the admins, and forgets deleted users.
     */
    public function test_audit_recipients(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/adminlib.php');
        $sink = $this->redirectEmails();

        // One course with no tagged final, keeping the tag in use, and one ODL course with completion off.
        $this->course($this->odlcat);
        [, $untagged] = $this->course($this->odlcat);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $untagged->cmid);
        [$off] = $this->course($this->odlcat);
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $off->id]);

        // Save one list per email through the setting, with a suspended user, a missing id and a repeat.
        $finals = $this->getDataGenerator()->create_user();
        $suspended = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $completion = $this->getDataGenerator()->create_user();
        $setting = new admin\setting_users('local_pg_oce/finalsrecipients', 'x', 'x');
        $setting->write_setting(['xxxxx' => 1, $finals->id, $suspended->id, 999999, $finals->id]);
        $this->assertSame([(int) $finals->id, (int) $suspended->id], $setting->get_setting());
        set_config('completionrecipients', (string) $completion->id, 'local_pg_oce');

        // Check that each email goes only to its active chosen users.
        finals::audit(report::start('audit', false));
        $this->assertSame([$finals->email], array_column($sink->get_messages(), 'to'));
        $sink->clear();
        completion_audit::audit(report::start('audit', false));
        $this->assertSame([$completion->email], array_column($sink->get_messages(), 'to'));

        // Check that deleting a user takes them off the list, and the admins get the email when no one usable is left.
        delete_user($finals);
        $this->assertSame((string) $suspended->id, get_config('local_pg_oce', 'finalsrecipients'));
        $sink->clear();
        finals::audit(report::start('audit', false));
        $this->assertSame([get_admin()->email], array_column($sink->get_messages(), 'to'));

        // Check that refused grades go to their own list, and that a retry is dropped once its user is off the list.
        $refusals = $this->getDataGenerator()->create_user();
        set_config('refusalsrecipients', (string) $refusals->id, 'local_pg_oce');
        $this->assertSame([(int) $refusals->id], array_keys(notifier::recipients('refusalsrecipients')));
        $task = new task\retry_refusals();
        $task->set_custom_data(['userid' => (int) get_admin()->id, 'postingids' => [1]]);
        $sink->clear();
        ob_start();
        $task->execute();
        $this->assertStringContainsString('no longer an active refused-grade recipient', ob_get_clean());
        $this->assertCount(0, $sink->get_messages());

        // Check that an emptied setting also falls back to the admins.
        $setting->write_setting(['xxxxx' => 1]);
        $this->assertSame('', get_config('local_pg_oce', 'finalsrecipients'));
        $this->assertSame([(int) get_admin()->id], array_keys(notifier::recipients('finalsrecipients')));
    }

    /**
     * Tests that every course missing its final tag goes in one email, not one email per course, every time.
     */
    public function test_missing_tags_are_one_email(): void {
        $sink = $this->redirectEmails();

        // Keep the tag in use, and set up three mapped courses with no tagged final.
        $this->course($this->odlcat);
        $missing = [];
        for ($i = 0; $i < 3; $i++) {
            [$course, $final] = $this->course($this->odlcat);
            \core_tag_tag::remove_all_item_tags('core', 'course_modules', $final->cmid);
            $missing[] = $course;
        }

        finals::audit(report::start('audit', false));

        // Check that one email lists all three courses.
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $body = quoted_printable_decode($messages[0]->body);
        foreach ($missing as $course) {
            $this->assertStringContainsString('/course/view.php?id=' . $course->id, $body);
        }

        // Check that a fourth course found later is added to the same email with the first three.
        [$later, $final] = $this->course($this->odlcat);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $final->cmid);
        $missing[] = $later;
        $sink->clear();
        finals::audit(report::start('audit', false));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $body = quoted_printable_decode($messages[0]->body);
        foreach ($missing as $course) {
            $this->assertStringContainsString('/course/view.php?id=' . $course->id, $body);
        }
    }

    /**
     * Tests that only standard tags can be the final tag.
     */
    public function test_final_tag_must_be_standard(): void {
        global $DB;

        // Set up a learner who qualifies, and a tag that is not standard.
        [$course, $assign] = $this->odl_learner();
        $collection = \core_tag_area::get_collection('core', 'course_modules');
        $loose = \core_tag_tag::create_if_missing($collection, ['Loose'])['loose'];
        $final = (int) get_config('local_pg_oce', 'finaltag');

        // Check that the setting lists the standard tag but not the other one.
        $choices = programs::tag_choices();
        $this->assertArrayHasKey($final, $choices);
        $this->assertArrayNotHasKey((int) $loose->id, $choices);

        // Check that a chosen tag that stops being standard counts as no tag, so nothing is posted.
        $DB->set_field('tag', 'isstandard', 0, ['id' => $final]);
        $this->assertSame(0, programs::final_tagid());
        $report = poster::run_course($course->id, true, false);
        $this->assertCount(0, $this->calls);
        $this->assertNotEmpty($report->errors);

        // Check that it works again once the tag is standard.
        $DB->set_field('tag', 'isstandard', 1, ['id' => $final]);
        $this->assertSame($final, programs::final_tagid());
        poster::run_course($course->id, true, false);
        $this->assertCount(1, $this->calls);
    }

    /**
     * Tests that the course page warns staff who post grades, and only them, about a missing or repeated final.
     */
    public function test_course_page_warns_posting_staff(): void {

        // Set up a course with two tagged finals, a teacher and a student.
        [$course, $assign] = $this->course($this->odlcat);
        $second = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->tag($second->cmid);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $context = \context_course::instance($course->id);

        // Check that the teacher sees both finals linked, and the student sees nothing.
        $this->setUser($teacher);
        $message = output\course_notice::message($course->id, $context);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $second->cmid, $message);
        $this->assertStringContainsString('/mod/assign/view.php?id=' . $assign->cmid, $message);
        $this->setUser($student);
        $this->assertNull(output\course_notice::message($course->id, $context));

        // Check that the teacher sees nothing once only one final is tagged.
        $this->setUser($teacher);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $second->cmid);
        $this->assertNull(output\course_notice::message($course->id, $context));
    }

    /**
     * Tests that the history needs the history capability and the right to see every grade.
     */
    public function test_history_needs_both_capabilities(): void {

        // Set up a course with a teacher and a manager.
        [$course] = $this->course($this->odlcat);
        $context = \context_course::instance($course->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $manager = $this->getDataGenerator()->create_and_enrol($course, 'manager');

        // Check that the teacher may post but not read the history, and the manager may read it.
        $this->setUser($teacher);
        $this->assertTrue(has_capability('local/pg_oce:postgrades', $context));
        $this->assertFalse(output\history::can_view($context));
        $this->setUser($manager);
        $this->assertTrue(output\history::can_view($context));

        // Check that taking away the right to see every grade hides it from the manager too.
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('moodle/grade:viewall', CAP_PROHIBIT, $roleid, $context->id);
        role_assign($roleid, $manager->id, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(output\history::can_view($context));
    }

    /**
     * Tests the guards on text and data that come from outside Moodle.
     */
    public function test_external_data_is_guarded(): void {

        // Check that a learner id with a trailing newline is refused, so it can never reach a header.
        $this->assertSame(0, preg_match(api::LEARNER_ID_PATTERN, "L-1\n"));
        $this->assertSame(1, preg_match(api::LEARNER_ID_PATTERN, 'L-1'));

        // Check that invalid UTF-8 and control characters are cleaned, and the length is capped.
        $clean = api::clean("bad \xC3\x28 byte\r\nInjected: header\x00", 1000);
        $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F]/', $clean);
        $this->assertSame(5, \core_text::strlen(api::clean(str_repeat('x', 50), 5)));

        // Check that a download is stopped once it passes the largest accepted answer.
        $this->assertSame(0, api::limit_body(null, 0, 1048576, 0, 0));
        $this->assertSame(1, api::limit_body(null, 0, 1048577, 0, 0));

        // Check that a token with a control character or a non-ASCII character is refused.
        set_config('token', "abc\x01def", 'local_pg_oce');
        $this->assertNotNull(api::settings_problem());
        set_config('token', 'abcé', 'local_pg_oce');
        $this->assertNotNull(api::settings_problem());

        // Check that the timeout cannot be made longer than the cap.
        set_config('token', 'grade-token', 'local_pg_oce');
        set_config('timeout', 100000, 'local_pg_oce');
        $this->assertSame(api::MAX_TIMEOUT, api::settings()->timeout);
    }

    /**
     * Tests that an answer with invalid UTF-8 is stored cleaned, rather than stopping the run after OCE was written.
     */
    public function test_invalid_utf8_answer_is_stored(): void {
        global $DB;

        // Answer with a problem whose detail has invalid UTF-8 bytes.
        $this->odl_learner();
        $this->answers[self::LEARNER] = [['status' => 400, 'error' => '',
            'body' => "{\"code\":\"validation_error\",\"detail\":\"bad \xC3\x28 value\"}"]];
        $this->redirectEmails();

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that the submission and its attempt were stored with valid text.
        $this->assertSame(1, $report->counts['badrequest']);
        $row = $DB->get_record(poster::TABLE, [], '*', MUST_EXIST);
        $this->assertTrue(mb_check_encoding((string) $row->message, 'UTF-8'));
        $this->assertSame(1, $DB->count_records(poster::ATTEMPTS_TABLE, ['postingid' => $row->id]));
    }

    /**
     * Tests that every attempt of a submission is logged with OCE's answer, and that a 200's stored values are kept.
     */
    public function test_attempts_are_logged(): void {
        global $DB;

        // Answer twice with a server error, then accept.
        [, , $sectionid] = $this->odl_learner(85);
        $down = ['status' => 503, 'body' => '', 'error' => ''];
        $this->answers[self::LEARNER] = [$down, $down];

        poster::run_scheduled(programs::ODL, false);

        // Check that one submission holds three attempts, each with the request id sent with it.
        $posting = $DB->get_record(poster::TABLE, [], '*', MUST_EXIST);
        $attempts = array_values($DB->get_records(poster::ATTEMPTS_TABLE, ['postingid' => $posting->id], 'attempt'));
        $this->assertCount(3, $attempts);
        $this->assertSame([503, 503, 200], array_map('intval', array_column($attempts, 'httpcode')));
        foreach ($attempts as $n => $attempt) {
            $this->assertSame($this->calls[$n]['headers']['X-Request-ID'], $attempt->requestid);
        }

        // Check that the 200's documented fields and the stored grade and date were kept.
        $this->assertEquals($sectionid, $attempts[2]->oce_sectionid);
        $this->assertSame(self::LEARNER, $attempts[2]->oce_student_number);
        $this->assertSame('B', $posting->oce_grade);
        $this->assertSame($attempts[2]->oce_completion_date, $posting->oce_completion_date);

        // Check that the response log shows every attempt, and deleting the course removes them.
        $sql = "SELECT p.*, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                       u.middlename, u.alternatename, NULL AS course_code, NULL AS section_number
                  FROM {local_pg_oce_postings} p
            INNER JOIN {user} u ON u.id = p.userid";
        $log = output\history::response_log($DB->get_record_sql($sql));
        $this->assertStringContainsString($attempts[1]->requestid, $log);
        delete_course($posting->courseid, false);
        $this->assertSame(0, $DB->count_records(poster::ATTEMPTS_TABLE));
    }

    /**
     * Tests that an email an administrator could not get is queued again for them alone, and sent by the retry task.
     */
    public function test_refusal_email_is_retried_per_admin(): void {
        global $DB;

        // Give the administrator an address the mailer refuses, and answer with an unknown section.
        $admin = get_admin();
        $DB->set_field('user', 'email', 'not-an-address', ['id' => $admin->id]);
        $this->odl_learner();
        $this->answers[self::LEARNER] = [$this->problem(404, 'not_found', 'Not found.')];
        $sink = $this->redirectEmails();

        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertDebuggingCalled();

        // Check that nothing was sent, a retry was queued, and the submission counts as emailed.
        $this->assertCount(0, $sink->get_messages());
        $this->assertNotEmpty($report->warnings);
        $tasks = \core\task\manager::get_adhoc_tasks('\\local_pg_oce\\task\\retry_refusals');
        $this->assertCount(1, $tasks);
        $this->assertGreaterThan(0, (int) $DB->get_field(poster::TABLE, 'timeemailed', []));

        // Fix the address, run the retry, and check that the email went out without the learner's id or grade.
        $DB->set_field('user', 'email', 'admin@example.com', ['id' => $admin->id]);
        $task = reset($tasks);
        ob_start();
        $task->execute();
        ob_end_clean();
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $body = quoted_printable_decode($messages[0]->body);
        $this->assertStringContainsString('/local/pg_oce/history.php?courseid=', $body);
        $this->assertStringNotContainsString(self::LEARNER, $body);
    }

    /**
     * Tests the check for ODL courses no learner can complete, in runs, on the course page and in the daily audit.
     */
    public function test_uncompletable_odl_courses_are_reported(): void {
        global $CFG, $DB;
        $sink = $this->redirectEmails();

        // ODL courses with completion off, with no criteria, and working, plus a PD course with completion off.
        [$off] = $this->course($this->odlcat);
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $off->id]);
        [$nocriteria] = $this->course($this->odlcat);
        $DB->delete_records('course_completion_criteria', ['course' => $nocriteria->id]);
        $this->course($this->odlcat);
        [$pd] = $this->course($this->pdcat, 'assign', [], 'pass_fail');
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $pd->id]);

        // Check that the problems are found with their reasons, and nothing else.
        $problems = completion_audit::problems();
        $this->assertEqualsCanonicalizing([$off->id, $nocriteria->id], array_keys($problems));
        $this->assertSame(completion_audit::DISABLED, $problems[$off->id]->reason);
        $this->assertSame(completion_audit::NO_CRITERIA, $problems[$nocriteria->id]->reason);

        // Check that an ODL run warns about both, and a button run about its own course only.
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertCount(2, array_filter($report->warnings, [$this, 'is_completion_warning']));
        $report = poster::run_course($off->id, false, false);
        $this->assertCount(1, array_filter($report->warnings, [$this, 'is_completion_warning']));

        // Check that the course page warns the teacher, with a link to the completion settings.
        $teacher = $this->getDataGenerator()->create_and_enrol($off, 'editingteacher');
        $this->setUser($teacher);
        $message = output\course_notice::message($off->id, \context_course::instance($off->id));
        $this->assertStringContainsString('/course/completion.php?id=' . $off->id, $message);
        $this->setAdminUser();

        // Check that two audits in a row each send one email listing both courses.
        foreach ([1, 2] as $run) {
            $sink->clear();
            completion_audit::audit(report::start('audit', false));
            $messages = $sink->get_messages();
            $this->assertCount(1, $messages, "Audit $run");
            $this->assertSame('Course completion not enabled for 2 courses', $messages[0]->subject);
            $body = quoted_printable_decode($messages[0]->body);
            $this->assertStringContainsString('/course/view.php?id=' . $off->id, $body);
            $this->assertStringContainsString('/course/view.php?id=' . $nocriteria->id, $body);
        }

        // Check that a fixed course is left out of the next email.
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $off->id]);
        $sink->clear();
        completion_audit::audit(report::start('audit', false));
        $this->assertSame('Course completion not enabled for 1 course', $sink->get_messages()[0]->subject);
        $body = quoted_printable_decode($sink->get_messages()[0]->body);
        $this->assertDoesNotMatchRegularExpression('#/course/view\.php\?id=' . $off->id . '(?!\d)#', $body);
        $this->assertStringContainsString('/course/view.php?id=' . $nocriteria->id, $body);

        // Check that turning completion off for the site is reported as its own reason.
        $CFG->enablecompletion = 0;
        $this->assertSame(completion_audit::SITE_DISABLED, completion_audit::problems()[$nocriteria->id]->reason);
    }

    /**
     * Checks whether a run warning is about course completion.
     *
     * @param string $warning The warning.
     * @return bool True when it is.
     */
    public function is_completion_warning(string $warning): bool {

        // Match the completion warnings by their wording.
        return str_contains($warning, 'no learner can complete');
    }

    /**
     * Tests that the audit is its own daily task at 08:00, and that it emails the problems it finds.
     */
    public function test_audit_task_runs_daily_at_eight(): void {

        // Check the task's default schedule.
        $task = \core\task\manager::get_scheduled_task('\\local_pg_oce\\task\\audit_finals');
        $this->assertSame('8', $task->get_hour());
        $this->assertSame('0', $task->get_minute());

        // Give one OCE course no tagged final, keeping another tagged, and run the task with its output caught.
        $sink = $this->redirectEmails();
        $this->course($this->odlcat);
        [, $untagged] = $this->course($this->odlcat);
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $untagged->cmid);
        ob_start();
        $task->execute();
        ob_end_clean();

        // Check that the administrators were emailed.
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * Tests that nothing is sent, and the problem is reported, when no final tag is chosen.
     */
    public function test_no_tag_means_no_posting(): void {

        // Set up a learner who would qualify, then clear the final tag.
        $this->odl_learner();
        set_config('finaltag', '', 'local_pg_oce');

        // Run the scheduled ODL posting.
        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing was sent and that the missing tag was reported.
        $this->assertCount(0, $this->calls);
        $this->assertNotEmpty($report->errors);
    }

    /**
     * Tests that deleting a user or course removes their postings.
     */
    public function test_observers_clean_up(): void {
        global $DB;

        // Post a learner's grade, so they have a stored posting.
        [, , , $user] = $this->odl_learner();
        poster::run_scheduled(programs::ODL, false);
        $this->assertTrue($DB->record_exists(poster::TABLE, ['userid' => $user->id]));

        // Check that deleting the user removes their posting.
        delete_user($user);
        $this->assertFalse($DB->record_exists(poster::TABLE, ['userid' => $user->id]));

        // Post another learner's grade in a new course.
        [$course] = $this->odl_learner(90, 'X-7');
        poster::run_scheduled(programs::ODL, false);
        $this->assertTrue($DB->record_exists(poster::TABLE, ['courseid' => $course->id]));

        // Check that deleting the course removes its postings.
        delete_course($course, false);
        $this->assertFalse($DB->record_exists(poster::TABLE, ['courseid' => $course->id]));
    }

    /**
     * Sets a course's own grade letters, replacing Moodle's defaults for that course.
     *
     * @param \stdClass $course The course.
     * @param float[] $letters The lower boundary of each letter, keyed by letter.
     */
    private function course_letters(\stdClass $course, array $letters): void {
        global $DB;

        // Store each letter at the course's context.
        $context = \context_course::instance($course->id);
        foreach ($letters as $letter => $boundary) {
            $DB->insert_record('grade_letters', (object) ['contextid' => $context->id, 'lowerboundary' => $boundary,
                'letter' => $letter]);
        }

        // Forget the letters Moodle has cached.
        \cache::make('core', 'grade_letters')->purge();
    }

    /**
     * Tests that a total just below a decimal boundary keeps the lower letter, and one on it gets the higher letter.
     */
    public function test_letters_use_unrounded_boundaries(): void {

        // Set up a learner with 92.49%, in a course whose A starts at 92.5%.
        [$course, $assign, , $user] = $this->odl_learner(92.49);
        $this->course_letters($course, ['A' => 92.5, 'B' => 80, 'F' => 0]);

        // Check that the total just below the boundary is sent as a B.
        poster::run_course($course->id, true, false);
        $this->assertSame('B', $this->calls[0]['body']['grade']);

        // Raise the total to exactly the boundary, and check that it is sent as an A.
        $this->grade($course, 'assign', $assign, $user->id, 92.5);
        poster::run_course($course->id, true, false);
        $this->assertSame('A', $this->calls[1]['body']['grade']);
    }

    /**
     * Tests that a Moodle letter OCE does not accept is held back and recorded, without a request.
     */
    public function test_non_oce_letter_is_withheld(): void {
        global $DB;

        // Set up a learner with 85%, in a course whose letters include an E that OCE has no use for.
        [$course, , , $user] = $this->odl_learner(85);
        $this->course_letters($course, ['A' => 90, 'E' => 0]);

        // Run the scheduled ODL posting.
        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing was sent, and that the posting was stored and counted as invalid.
        $this->assertCount(0, $this->calls);
        $this->assertSame(1, $report->counts['invalid']);
        $this->assertSame(poster::INVALID, $DB->get_field(poster::TABLE, 'status', ['userid' => $user->id]));
    }

    /**
     * Tests that a course with more than one tagged final is blocked and warned about in the run, until it is fixed.
     */
    public function test_multiple_finals_block_posting(): void {

        // Catch the emails instead of sending them.
        $sink = $this->redirectEmails();

        // Set up a learner who qualifies, in a course with a second tagged activity.
        [$course] = $this->odl_learner();
        $second = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->tag($second->cmid);

        // Check that the course page preview counts the learner as blocked and sends nothing.
        $preview = poster::preview($course->id, false);
        $this->assertSame(0, $preview[poster::SEND]);
        $this->assertSame(1, $preview[poster::BLOCKED]);

        // Run the scheduled ODL posting.
        $report = poster::run_scheduled(programs::ODL, false);

        // Check that nothing was sent, that the learner was counted as blocked, and that the run warned without emailing.
        $this->assertCount(0, $this->calls);
        $this->assertSame(1, $report->counts['blocked']);
        $this->assertCount(0, $sink->get_messages());
        $this->assertNotEmpty($report->warnings);

        // Remove the second tag, and check that the grade is sent on the next run.
        \core_tag_tag::remove_all_item_tags('core', 'course_modules', $second->cmid);
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(1, $this->calls);
    }

    /**
     * Tests that a refused token stops sending, leaves the rest for the next run, and fails the scheduled task.
     */
    public function test_auth_failure_stops_the_run(): void {
        global $DB;

        // Set up two learners in one course, and send one grade per batch.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        foreach (['L-A', 'L-B'] as $learnerid) {
            $user = $this->learner($course, $sectionid, $learnerid);
            $this->submit($assign, $user->id, time());
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $this->complete($course, $user->id);
        }
        poster::$batchsize = 1;

        // Refuse the token for every request.
        $this->answers['L-A'] = [['status' => 401, 'body' => '{"detail":"Invalid token."}', 'error' => '']];
        $this->answers['L-B'] = [['status' => 401, 'body' => '{"detail":"Invalid token."}', 'error' => '']];

        // Run a posting directly, so its report can be read.
        $report = report::start('test', false);
        poster::run($report, programs::ODL, null, null, false);

        // Check that only the first grade was sent, the second was left for the next run, and the reason was kept.
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $report->counts['failed']);
        $this->assertSame(1, $report->counts['unsent']);
        $this->assertStringContainsString('token', $report->aborted);
        $this->assertSame(1, $DB->count_records(poster::TABLE));

        // Check that the scheduled run fails the task, so Moodle tries it again later.
        $this->answers['L-A'] = [['status' => 401, 'body' => '', 'error' => '']];
        $this->expectException(\moodle_exception::class);
        poster::run_scheduled(programs::ODL, false);
    }

    /**
     * Tests that two batches in a row of nothing but server errors, after retries, stop sending.
     */
    public function test_api_down_stops_the_run(): void {
        global $DB;

        // Set up three learners in one course, and send one grade per batch.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        foreach (['L-C', 'L-D', 'L-E'] as $learnerid) {
            $user = $this->learner($course, $sectionid, $learnerid);
            $this->submit($assign, $user->id, time());
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $this->complete($course, $user->id);
        }
        poster::$batchsize = 1;

        // Answer the first two learners' three attempts each with server errors.
        $down = ['status' => 503, 'body' => '', 'error' => ''];
        $this->answers['L-C'] = [$down, $down, $down];
        $this->answers['L-D'] = [$down, $down, $down];

        // Run a posting directly, so its report can be read.
        $report = report::start('test', false);
        poster::run($report, programs::ODL, null, null, false);

        // Check that the first two learners were tried three times each, stored as failed, and the third left unsent.
        $this->assertCount(6, $this->calls);
        $this->assertSame(2, $report->counts['failed']);
        $this->assertSame(1, $report->counts['unsent']);
        $this->assertNotSame('', $report->aborted);
        $this->assertSame(2, $DB->count_records(poster::TABLE, ['status' => poster::FAILED]));
    }

    /**
     * Tests that one batch of server errors between good batches does not stop sending.
     */
    public function test_one_failed_batch_does_not_stop_the_run(): void {

        // Set up two learners in one course, and send one grade per batch.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        foreach (['L-F', 'L-G'] as $learnerid) {
            $user = $this->learner($course, $sectionid, $learnerid);
            $this->submit($assign, $user->id, time());
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $this->complete($course, $user->id);
        }
        poster::$batchsize = 1;

        // Answer only the first learner's three attempts with server errors.
        $down = ['status' => 503, 'body' => '', 'error' => ''];
        $this->answers['L-F'] = [$down, $down, $down];

        // Run a posting directly, so its report can be read.
        $report = report::start('test', false);
        poster::run($report, programs::ODL, null, null, false);

        // Check that the second learner was still posted.
        $this->assertCount(4, $this->calls);
        $this->assertSame(1, $report->counts['posted']);
        $this->assertSame('', $report->aborted);
    }

    /**
     * Tests that a learner whose enrollment expired before their grade was posted is still posted.
     */
    public function test_expired_learner_is_posted(): void {
        global $DB;

        // Set up a learner who finished, then let both their OCE and Moodle enrollments run out.
        [, , $sectionid, $user] = $this->odl_learner();
        $past = time() - DAYSECS;
        $DB->set_field('enrol_oce_enrollments', 'timeend', $past, ['userid' => $user->id]);
        $DB->set_field('user_enrolments', 'timeend', $past, ['userid' => $user->id]);

        // Check that the grade is still sent to the learner's section.
        poster::run_scheduled(programs::ODL, false);
        $this->assertCount(1, $this->calls);
        $this->assertStringContainsString("/yep/$sectionid/grades/", $this->calls[0]['url']);

        // Check that a learner whose roster status OCE changed to "expired" is posted too.
        [$course2, , , $user2] = $this->odl_learner(90, 'L-EXPIRED');
        $DB->set_field('enrol_oce_enrollments', 'status', 'expired', ['userid' => $user2->id]);
        poster::run_course($course2->id, true, false);
        $this->assertCount(2, $this->calls);
    }

    /**
     * Tests that a learner who left the section is never posted, even when their enrollment has also expired.
     */
    public function test_departed_learner_is_not_posted(): void {
        global $DB;

        // Set up one learner for each way of leaving, each with an expired OCE enrollment.
        $ways = ['dropped', 'missing', 'suspended', 'unenrolled', 'usersuspended', 'enrolsuspended', 'disabled'];
        $courses = [];
        foreach ($ways as $i => $way) {
            [$course, , , $user] = $this->odl_learner(90, 'L-LEFT-' . $i);
            $courses[] = $course;
            $DB->set_field('enrol_oce_enrollments', 'timeend', time() - DAYSECS, ['userid' => $user->id]);

            // Leave the section in this way, as the OCE enrollment sync or an administrator would.
            if (in_array($way, ['dropped', 'missing', 'suspended', 'unenrolled'], true)) {
                $DB->set_field('enrol_oce_enrollments', 'status', $way, ['userid' => $user->id]);
            } else if ($way === 'usersuspended') {
                $DB->set_field('user', 'suspended', 1, ['id' => $user->id]);
            } else if ($way === 'enrolsuspended') {
                $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $user->id]);
            } else {
                $DB->set_field('enrol', 'status', ENROL_INSTANCE_DISABLED, ['courseid' => $course->id, 'enrol' => 'oce']);
            }
        }

        // Check that neither the scheduled run nor "Post all grades" sends any of them.
        poster::run_scheduled(programs::ODL, false);
        foreach ($courses as $course) {
            poster::run_course($course->id, true, false);
        }
        $this->assertCount(0, $this->calls);
    }

    /**
     * Tests that a learner dropped while a retry waits is not sent again, and the failed try is recorded.
     */
    public function test_learner_dropped_before_retry_is_not_resent(): void {
        global $DB;

        // Answer the first attempt with a server error, and drop the learner before the retry.
        [, , , $user] = $this->odl_learner();
        $this->answers[self::LEARNER] = [['status' => 503, 'body' => '', 'error' => '']];
        $this->afterfirst = ['drop' => self::LEARNER];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that only the first attempt was sent, and that it was stored as a failed submission.
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $report->counts['failed']);
        $row = $DB->get_record(poster::TABLE, ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertSame(poster::FAILED, $row->status);
        $this->assertEquals(1, $row->attempts);
        $this->assertStringContainsString('no longer qualifies', $row->message);
    }

    /**
     * Tests that a second final tagged while a run is under way stops the course's remaining grades.
     */
    public function test_final_changed_mid_run_stops_the_course(): void {
        global $DB;

        // Set up two learners in one course, and send one grade per batch.
        [$course, $assign, $sectionid] = $this->course($this->odlcat);
        foreach (['L-H', 'L-I'] as $learnerid) {
            $user = $this->learner($course, $sectionid, $learnerid);
            $this->submit($assign, $user->id, time());
            $this->grade($course, 'assign', $assign, $user->id, 90);
            $this->complete($course, $user->id);
        }
        poster::$batchsize = 1;

        // Tag a second activity as the final after the first grade is sent.
        $second = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->afterfirst = ['retag' => $second->cmid];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that only the first grade went out, and that the second was left for the next run.
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $report->counts['posted']);
        $this->assertSame(1, $report->counts['unsent']);
        $this->assertSame(1, $DB->count_records(poster::TABLE));
    }

    /**
     * Tests that a course another run is posting is skipped and left for the next run.
     */
    public function test_locked_course_is_skipped(): void {
        global $CFG;

        // Use row locks, since Postgres advisory locks are reentrant on one connection.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';

        // Set up a learner who qualifies, and hold the course's lock as another run would.
        [$course] = $this->odl_learner();
        $lock = \core\lock\lock_config::get_lock_factory('local_pg_oce')->get_lock('course_' . $course->id, 0);
        $this->assertNotFalse($lock);

        // Check that the button sends nothing and leaves the grade unsent.
        $report = poster::run_course($course->id, false, false);
        $this->assertCount(0, $this->calls);
        $this->assertSame(1, $report->counts['unsent']);

        // Release the lock, and check that the next run sends the grade.
        $lock->release();
        poster::run_course($course->id, false, false);
        $this->assertCount(1, $this->calls);
    }

    /**
     * Tests that the preview key changes when the destination, the final or the threshold changes.
     */
    public function test_preview_key_detects_changes(): void {

        // Read the key of a course with one tagged final.
        [$course] = $this->odl_learner();
        $key = poster::preview_key($course->id, programs::ODL);
        $this->assertSame($key, poster::preview_key($course->id, programs::ODL));

        // Check that tagging a second final changes the key.
        $second = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->tag($second->cmid);
        $tagged = poster::preview_key($course->id, programs::ODL);
        $this->assertNotSame($key, $tagged);

        // Check that pointing at another server changes the key.
        set_config('domainroot', 'https://prod.example.com', 'local_pg_oce');
        $this->assertNotSame($tagged, poster::preview_key($course->id, programs::ODL));
    }

    /**
     * Tests that only this plugin's own token is ever used.
     */
    public function test_enrollment_token_is_never_used(): void {

        // Clear this plugin's token, leaving the OCE enrollment plugin's set.
        [$course] = $this->odl_learner();
        set_config('token', '', 'local_pg_oce');

        // Check that the settings are reported as unusable, and that a run sends nothing.
        $this->assertNotNull(api::settings_problem());
        $report = poster::run_course($course->id, true, false);
        $this->assertCount(0, $this->calls);
        $this->assertNotEmpty($report->errors);
    }

    /**
     * Tests that a refusal repeated by every run refreshes one row instead of adding one each time.
     */
    public function test_repeated_refusal_is_stored_once(): void {
        global $DB;

        // Set up a learner whose letter OCE does not accept, and run twice.
        [$course, , , $user] = $this->odl_learner(85);
        $this->course_letters($course, ['A' => 90, 'E' => 0]);
        poster::run_scheduled(programs::ODL, false);
        poster::run_scheduled(programs::ODL, false);

        // Check that one row holds the refusal.
        $this->assertSame(1, $DB->count_records(poster::TABLE, ['userid' => $user->id]));
    }

    /**
     * Tests that the course page preview counts what each button would send, without sending or storing anything.
     */
    public function test_preview_counts_without_sending(): void {
        global $DB;

        // Set up a learner who qualifies.
        [$course] = $this->odl_learner();

        // Check that both buttons would send one grade, and that nothing was sent or stored.
        $this->assertSame(1, poster::preview($course->id, false)[poster::SEND]);
        $this->assertSame(1, poster::preview($course->id, true)[poster::SEND]);
        $this->assertCount(0, $this->calls);
        $this->assertSame(0, $DB->count_records(poster::TABLE));
    }

    /**
     * Returns an OCE problem answer, as the API sends it.
     *
     * @param int $status The HTTP status.
     * @param string $code The error code.
     * @param string $detail The detail.
     * @param array $extra Extra fields, such as errors.
     * @return array The answer.
     */
    private function problem(int $status, string $code, string $detail, array $extra = []): array {

        // Build the problem JSON body with OCE's own request id in it.
        $titles = [400 => 'Bad Request', 404 => 'Not Found', 409 => 'Conflict'];
        $body = ['type' => 'about:blank', 'title' => $titles[$status], 'status' => $status, 'detail' => $detail,
            'code' => $code] + $extra + ['request_id' => str_repeat('a', 32)];
        return ['status' => $status, 'body' => json_encode($body), 'error' => ''];
    }

    /**
     * Tests that only a 200 counts as posted, and that conflicts are skipped and logged with their reason.
     */
    public function test_only_200_is_posted_and_conflicts_are_logged(): void {
        global $DB;
        [$course, , , $user] = $this->odl_learner();

        // Answer with a 201, which OCE never sends, and check that it is not counted as posted.
        $this->answers[self::LEARNER] = [['status' => 201, 'body' => '{}', 'error' => '']];
        $report = poster::run_course($course->id, false, false);
        $this->assertSame(0, $report->counts['posted']);
        $this->assertSame(1, $report->counts['failed']);

        // Answer with each conflict, and check that each is skipped, logged with its reason and not an error.
        $sink = $this->redirectEmails();
        $this->answers[self::LEARNER] = [
            $this->problem(409, 'not_enrolled', 'This student is not enrolled in this section.'),
            $this->problem(409, 'grade_already_posted', 'This student already has a final grade.'),
        ];
        foreach (['not enrolled', 'already has a final grade'] as $reason) {
            $report = poster::run_course($course->id, false, false);
            $this->assertSame([], $report->errors);
            $this->assertStringContainsString($reason, implode("\n", $report->lines));
        }
        $this->assertCount(0, $sink->get_messages());

        // Check that the different grade OCE keeps stops scheduled runs from sending again.
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertSame(1, $report->counts['unchanged']);
        $this->assertSame(poster::EXISTS, $DB->get_field_sql(
            "SELECT status FROM {local_pg_oce_postings} WHERE userid = ? ORDER BY id DESC",
            [$user->id],
            IGNORE_MULTIPLE
        ));
    }

    /**
     * Tests that a 200 whose stored date differs from the date sent is posted with a warning.
     */
    public function test_repeat_with_other_date_is_warned(): void {
        global $DB;

        // Answer with the date OCE stored when the same grade was first posted.
        [, , $sectionid] = $this->odl_learner(85);
        $this->answers[self::LEARNER] = [['status' => 200, 'error' => '', 'body' => json_encode(['section_id' => $sectionid,
            'student_number' => self::LEARNER, 'grade' => 'B', 'completion_date' => '2026-11-01'])]];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that it counts as posted, with a warning and the stored date kept as the message.
        $this->assertSame(1, $report->counts['posted']);
        $this->assertStringContainsString('stores B 2026-11-01', $report->warnings[0]);
        $this->assertSame('OCE stores B 2026-11-01.', $DB->get_field(poster::TABLE, 'message', []));
    }

    /**
     * Tests that bad requests and unknown sections are logged and emailed once to the administrators.
     */
    public function test_bad_requests_and_not_found_are_emailed(): void {
        global $DB;

        // Answer the first learner with a validation error and the second with an unknown section, twice each.
        $sink = $this->redirectEmails();
        $this->odl_learner(85);
        $this->odl_learner(90, 'L-404');
        $invalid = $this->problem(400, 'validation_error', 'One or more values are invalid.', ['errors' =>
            ['completion_date' => ['Date has wrong format. Use one of these formats instead: YYYY-MM-DD.']]]);
        $missing = $this->problem(404, 'not_found', 'Not found.');
        $this->answers[self::LEARNER] = [$invalid, $invalid];
        $this->answers['L-404'] = [$missing, $missing];

        $report = poster::run_scheduled(programs::ODL, false);

        // Check that both were counted and logged as errors, with the refused field in the stored message.
        $this->assertSame(1, $report->counts['badrequest']);
        $this->assertSame(1, $report->counts['notfound']);
        $this->assertCount(2, $report->errors);
        $row = $DB->get_record(poster::TABLE, ['status' => poster::BADREQUEST], '*', MUST_EXIST);
        $this->assertStringContainsString('completion_date: Date has wrong format', $row->message);
        $this->assertSame('validation_error', $row->errorcode);
        $this->assertGreaterThan(0, (int) $row->timeemailed);

        // Check that one email listed both, with OCE's codes and request ids.
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $body = quoted_printable_decode($messages[0]->body);
        $this->assertStringContainsString('validation_error', $body);
        $this->assertStringContainsString('not_found', $body);
        $this->assertStringContainsString('completion_date: Date has wrong format', $body);
        $this->assertStringContainsString('/local/pg_oce/history.php?courseid=', $body);
        $this->assertStringNotContainsString('L-404', $body);
        $this->assertStringNotContainsString(self::LEARNER, $body);

        // Check that the same problems on the next run are logged and stored again but not emailed again.
        $sink->clear();
        $report = poster::run_scheduled(programs::ODL, false);
        $this->assertSame(1, $report->counts['badrequest']);
        $this->assertSame(1, $report->counts['notfound']);
        $this->assertCount(0, $sink->get_messages());
        $this->assertSame(4, $DB->count_records(poster::TABLE));
    }

    /**
     * Tests the checks on the domain root, the endpoint's shape and the token.
     */
    public function test_settings_are_checked(): void {

        // Check that the working settings pass, and that the {learnerid} spelling is accepted.
        $this->assertNull(api::settings_problem());
        set_config('gradeendpoint', '/api/something/version/yep/{sectionid}/grades/{learnerid}/', 'local_pg_oce');
        $this->assertNull(api::settings_problem());

        // Check that a plain HTTP root and a root with a path are refused.
        foreach (['http://api.example.com', 'https://api.example.com/api'] as $root) {
            set_config('domainroot', $root, 'local_pg_oce');
            $this->assertNotNull(api::settings_problem(), $root);
        }
        set_config('domainroot', self::ROOT, 'local_pg_oce');

        // Check that endpoints with a missing, doubled or unsafe part are refused.
        foreach (
            ['/yep/{id}/grades/', '/yep/{id}/{id}/grades/{student_number}/',
                '/yep/{id}/../grades/{student_number}/', '/yep/{id}/grades/{student_number}/?x=1',
                'yep/{id}/grades/{student_number}/'] as $endpoint
        ) {
            set_config('gradeendpoint', $endpoint, 'local_pg_oce');
            $this->assertNotNull(api::settings_problem(), $endpoint);
        }
        set_config('gradeendpoint', api::DEFAULT_ENDPOINT, 'local_pg_oce');

        // Check that a token with a space in it is refused.
        set_config('token', 'Bearer abc', 'local_pg_oce');
        $this->assertNotNull(api::settings_problem());
    }
}
