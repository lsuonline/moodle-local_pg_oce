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

namespace local_pg_oce\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Tests the export and deletion of grade postings.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pg_oce\privacy\provider
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {

    /**
     * Stores a posting for a user in a course.
     *
     * @param int $userid The user id.
     * @param int $courseid The course id.
     * @param int $sectionid The section id.
     */
    private function posting(int $userid, int $courseid, int $sectionid): void {
        global $DB;

        // Store an accepted submission with a learner id made from the user id.
        $DB->insert_record('local_pg_oce_postings', (object) [
            'sectionid' => $sectionid, 'userid' => $userid, 'courseid' => $courseid, 'program' => 'odl',
            'source' => 'scheduled', 'learnerid' => "L-$userid", 'grade' => 'B', 'completion_date' => '2026-12-01',
            'status' => 'posted', 'httpcode' => 200, 'attempts' => 1, 'requestid' => str_repeat('a', 32),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Tests finding, exporting and deleting one user's postings.
     */
    public function test_user_data(): void {
        global $DB;
        $this->resetAfterTest();

        // Give two users a posting each in one course.
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $u1 = $gen->create_user();
        $u2 = $gen->create_user();
        $this->posting($u1->id, $course->id, 1);
        $this->posting($u2->id, $course->id, 1);
        $context = \context_course::instance($course->id);

        // Check that the first user's data is found in the course.
        $contexts = provider::get_contexts_for_userid($u1->id);
        $this->assertEquals([$context->id], $contexts->get_contextids());

        // Check that the export holds the first user's learner id.
        provider::export_user_data(new approved_contextlist($u1, 'local_pg_oce', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'local_pg_oce')]);
        $this->assertSame("L-{$u1->id}", $data->postings[0]->learnerid);

        // Check that both users are found in the course.
        $userlist = new userlist($context, 'local_pg_oce');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$u1->id, $u2->id], $userlist->get_userids());

        // Check that deleting the first user's data leaves the second user's alone.
        provider::delete_data_for_user(new approved_contextlist($u1, 'local_pg_oce', [$context->id]));
        $this->assertFalse($DB->record_exists('local_pg_oce_postings', ['userid' => $u1->id]));
        $this->assertTrue($DB->record_exists('local_pg_oce_postings', ['userid' => $u2->id]));

        // Check that deleting a list of users removes the second user's data.
        provider::delete_data_for_users(new approved_userlist($context, 'local_pg_oce', [$u2->id]));
        $this->assertFalse($DB->record_exists('local_pg_oce_postings', ['userid' => $u2->id]));
    }

    /**
     * Tests deleting every posting in a course.
     */
    public function test_delete_context(): void {
        global $DB;
        $this->resetAfterTest();

        // Give a user a posting in a course.
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->posting($gen->create_user()->id, $course->id, 1);

        // Delete everything in the course, and check that no posting is left.
        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));

        $this->assertSame(0, $DB->count_records('local_pg_oce_postings'));
    }
}
