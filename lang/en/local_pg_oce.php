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
 * Defines the English strings for the OCE post grades plugin.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['apiheading'] = 'OCE web service';
$string['apiheading_desc'] = 'Each grade is sent as PUT {"grade", "completion_date"} to the domain root plus the grade endpoint, with the bearer token and an Idempotency-Key header.';
$string['auditfailed'] = 'The final tag audit could not finish. See the task log.';
$string['baddomainroot'] = 'The domain root "{$a}" must be a URL with only a scheme and host, such as https://somewhere.over.rainbow.';
$string['badendpoint'] = 'The grade endpoint "{$a}" must be a path starting with "/" with exactly one {id} and one {student_number} (or {learnerid}), using only letters, digits, ".", "_", "-" and "/", with no ".." or "//".';
$string['badlearnerid'] = 'The learner id "{$a}" has characters that are not allowed.';
$string['badtoken'] = 'The bearer token may only contain visible ASCII characters, with no spaces. Enter it without the word "Bearer".';
$string['completion_disabled'] = 'Course completion is turned off in this course, so no learner can complete it and none of its grades can be posted.';
$string['completion_intro'] = 'ODL grades, and PD grades when PD requires course completion, are posted only for learners who completed the course. No learner can complete these OCE courses, so none of their grades will ever be posted until course completion is set up. This list is sent every day until each course is fixed.';
$string['completion_nocriteria'] = 'This course has no course completion criteria, so no learner can complete it and none of its grades can be posted.';
$string['completion_settings'] = 'Course completion settings';
$string['completion_sitedisabled'] = 'Course completion is turned off for the whole site, so no learner can complete a course and no grade that needs course completion can be posted.';
$string['completion_subject'] = 'Course completion not enabled for {$a} courses';
$string['completion_subject_one'] = 'Course completion not enabled for {$a} course';
$string['completionrecipients'] = 'Course completion email recipients';
$string['completionrecipients_desc'] = 'Users who get the daily email about ODL courses, and PD courses when PD requires completion, that no learner can complete. When no one is chosen, the site administrators get it.';
$string['concurrency'] = 'Parallel requests';
$string['concurrency_desc'] = 'How many grade requests may be open at once. Lower this if the API answers with HTTP 429.';
$string['domainroot'] = 'Domain root';
$string['domainroot_desc'] = 'The HTTPS scheme and host of the OCE web service, with an optional port and no path. Plain HTTP is refused, so the token is never sent unencrypted.';
$string['emailheading'] = 'Problem emails';
$string['emailheading_desc'] = 'Choose who gets each email about problems. Search by name. When no one is chosen, or no chosen user is active, the site administrators get it.';
$string['event_grades_posted'] = 'Grades posted to OCE';
$string['finalfound'] = 'Final activity tagged "{$a}":';
$string['finalmultiple'] = 'More than one activity is tagged "{$a}", so no grades are posted from this course until only one carries the tag:';
$string['finalnone'] = 'No activity in this course is tagged "{$a}", so no grades can be posted. Tag the final activity in its settings.';
$string['finals_multiple_heading'] = 'Courses with more than one activity tagged "{$a->tag}" ({$a->count}). Their grades are not posted until only one activity carries the tag.';
$string['finals_none_heading'] = 'OCE courses with no activity tagged "{$a->tag}" ({$a->count})';
$string['finals_outro'] = 'Each course should have exactly one activity tagged "{$a->tag}". This list is sent every day until each course is fixed.';
$string['finals_subject'] = 'Final grade Tagging problems for {$a} courses';
$string['finals_subject_one'] = 'Final grade Tagging problems for {$a} course';
$string['finalsrecipients'] = 'Final tag email recipients';
$string['finalsrecipients_desc'] = 'Users who get the daily email about courses with no tagged final or more than one. The OCE enrollment plugin\'s contacts always get it too. When no one is chosen, the site administrators get it.';
$string['finaltag'] = 'Final tag';
$string['finaltag_desc'] = 'The tag that marks a course\'s final activity. Tag the activity in its settings. Only standard tags in the course module tag collection are listed, since Moodle never deletes a standard tag. Make a tag standard under Site administration > Appearance > Manage tags.';
$string['finaltag_none'] = 'None (posting is off)';
$string['gradeendpoint'] = 'Grade endpoint';
$string['gradeendpoint_desc'] = 'The path of the grade endpoint. {id} becomes the OCE section id and {student_number} the learner\'s OCE learner id (enrol_oce_learners.learnerid), which the API calls the student number. {learnerid} works as well. The path must contain exactly one of each, and only letters, digits, ".", "_", "-" and "/".';
$string['gradingheading'] = 'Finals and grades';
$string['gradingheading_desc'] = 'ODL learners get the gradebook letter for their course total. PD learners get Pass when both the tagged final and the course total reach the pass threshold.';
$string['history'] = 'Posting history';
$string['history_attempts'] = 'Attempts';
$string['history_completion'] = 'Completion date';
$string['history_grade'] = 'Grade';
$string['history_learner'] = 'Learner';
$string['history_learnerid'] = 'Learner id';
$string['history_limited'] = 'Showing the latest {$a} submissions.';
$string['history_message'] = 'Message';
$string['history_none'] = 'No grades have been submitted from this course yet.';
$string['history_ocestored'] = 'Stored in OCE';
$string['history_program'] = 'Program';
$string['history_requestid'] = 'OCE request id';
$string['history_section'] = 'Section';
$string['history_source'] = 'Source';
$string['history_status'] = 'Status';
$string['history_time'] = 'Time';
$string['history_view'] = 'View the OCE grade submission history';
$string['includesubcategories'] = 'Include subcategories';
$string['includesubcategories_desc'] = 'Treat courses in subcategories of a selected category as part of its program. The nearest selected category decides, and ODL wins when a category is selected for both.';
$string['laststatus'] = 'Last run {$a}.';
$string['laststatusnever'] = 'Has not run yet.';
$string['nocategories'] = 'No categories are selected for {$a}.';
$string['nofinaltag'] = 'No final tag is chosen, or the chosen tag no longer exists or is no longer a standard tag.';
$string['norecipients'] = 'No one chosen: the site administrators get it';
$string['notconfigured'] = 'The domain root, grade endpoint and this plugin\'s bearer token must be set.';
$string['notprogramcourse'] = 'This course is not in an ODL or PD category, or its name excludes it.';
$string['ocategories'] = 'ODL course categories';
$string['ocategories_desc'] = 'Courses in these categories post letter grades.';
$string['odl_daysprior'] = 'ODL days prior';
$string['odl_daysprior_desc'] = 'How many days back the hourly ODL task and "Post recent grades" look for changes.';
$string['outcome_badrequest'] = 'refused by OCE';
$string['outcome_blocked'] = 'blocked by several finals';
$string['outcome_exists'] = 'different grade already in OCE';
$string['outcome_failed'] = 'failed';
$string['outcome_invalid'] = 'invalid grade';
$string['outcome_nosection'] = 'no enrolled OCE section';
$string['outcome_notenrolled'] = 'not enrolled in OCE';
$string['outcome_notfound'] = 'section not found in OCE';
$string['outcome_posted'] = 'posted';
$string['outcome_unchanged'] = 'skipped, already posted';
$string['outcome_unsent'] = 'left for the next run';
$string['passthreshold'] = 'PD pass threshold (%)';
$string['passthreshold_desc'] = 'The percentage a PD learner needs on the tagged final and on the course total to pass. Learners below it are not posted.';
$string['pcategories'] = 'PD course categories';
$string['pcategories_desc'] = 'Courses in these categories post Pass.';
$string['pd_daysprior'] = 'PD days prior';
$string['pd_daysprior_desc'] = 'How many days back the daily PD task and "Post recent grades" look for changes.';
$string['pd_requirecompletion'] = 'PD requires course completion';
$string['pd_requirecompletion_desc'] = 'When on, a PD learner\'s grade is posted only after they have completed the course, as ODL always requires. The completion must be finished and not waiting to be recalculated, and is checked again just before each grade is sent. Mapped PD courses that no learner can complete are then reported like ODL courses. When off, PD posts on the final and course total alone, as the D1 plugin did.';
$string['pdexcludefullname'] = 'PD: skip full names starting with';
$string['pdexcludefullname_desc'] = 'One prefix per line. Spaces count, so "Master " does not match "Mastery".';
$string['pdexcludeshortname'] = 'PD: skip short names starting with';
$string['pdexcludeshortname_desc'] = 'One prefix per line.';
$string['percentinvalid'] = 'Enter a number from 0 to 100.';
$string['pg_oce:postall'] = 'Post every grade in a course to OCE';
$string['pg_oce:postgrades'] = 'Post recent grades in a course to OCE';
$string['pg_oce:viewhistory'] = 'View the OCE grade submission history';
$string['pluginname'] = 'OCE post grades';
$string['postall'] = 'Post all grades';
$string['postdone'] = '{$a->candidates} learner(s) qualified. Posted {$a->posted}, skipped because OCE has a different grade {$a->exists}, not posted {$a->problems}. Took {$a->elapsed} s.';
$string['postgrades'] = 'Post grades to OCE';
$string['postgrades_intro_odl'] = 'This is an {$a->program} course. Learners who finished the tagged final and completed the course get the gradebook letter for their course total. "Post recent grades" looks back {$a->days} day(s).';
$string['postgrades_intro_pd'] = 'This is a {$a->program} course. Learners with at least {$a->threshold}% on the tagged final and on the course total get Pass. "Post recent grades" looks back {$a->days} day(s).';
$string['postrecent'] = 'Post recent grades';
$string['preview_all'] = '"Post all grades" would send {$a} grade(s), looking at all time.';
$string['preview_blocked'] = '{$a} learner(s) are held back because the course has more than one tagged final.';
$string['preview_invalid'] = '{$a} grade(s) would be held back because OCE would not accept them. They are listed in the run log.';
$string['preview_nosection'] = '{$a} learner(s) qualify but have no OCE section that counts.';
$string['preview_recent'] = '"Post recent grades" would send {$a} grade(s) that changed in the look-back window.';
$string['previewstale'] = 'The settings or this course\'s tagged final changed after this page was loaded, so nothing was posted. Check the new counts below and press the button again.';
$string['privacy:metadata:attempts'] = 'OCE\'s answer to each request sent for a grade submission.';
$string['privacy:metadata:attempts:attempt'] = 'Which try of the submission the request was.';
$string['privacy:metadata:attempts:detail'] = 'The reason in OCE\'s answer, or the network error.';
$string['privacy:metadata:attempts:errorcode'] = 'The error code in OCE\'s answer.';
$string['privacy:metadata:attempts:httpcode'] = 'The HTTP status of OCE\'s answer.';
$string['privacy:metadata:attempts:oce_completion_date'] = 'The completion date OCE answered that it stores.';
$string['privacy:metadata:attempts:oce_grade'] = 'The grade OCE answered that it stores.';
$string['privacy:metadata:attempts:oce_student_number'] = 'The learner id OCE answered with.';
$string['privacy:metadata:attempts:postingid'] = 'The grade submission the request was sent for.';
$string['privacy:metadata:attempts:requestid'] = 'OCE\'s id for the request.';
$string['privacy:metadata:attempts:timesent'] = 'When the request was sent.';
$string['privacy:metadata:oce'] = 'Final grades are sent to the LSU Online & Continuing Education registration system.';
$string['privacy:metadata:oce:completion_date'] = 'The date the learner finished the course.';
$string['privacy:metadata:oce:grade'] = 'The learner\'s final grade.';
$string['privacy:metadata:oce:learnerid'] = 'The learner\'s OCE learner id.';
$string['privacy:metadata:postings'] = 'Each grade submission for a learner in an OCE section.';
$string['privacy:metadata:postings:attempts'] = 'The number of requests sent for the submission.';
$string['privacy:metadata:postings:completion_date'] = 'The completion date sent.';
$string['privacy:metadata:postings:courseid'] = 'The course.';
$string['privacy:metadata:postings:grade'] = 'The grade sent.';
$string['privacy:metadata:postings:learnerid'] = 'The learner\'s OCE learner id.';
$string['privacy:metadata:postings:message'] = 'The response to the last attempt.';
$string['privacy:metadata:postings:sectionid'] = 'The OCE section.';
$string['privacy:metadata:postings:source'] = 'Whether a scheduled task or a course page button made the submission.';
$string['privacy:metadata:postings:status'] = 'The outcome of the last attempt.';
$string['privacy:metadata:postings:timecreated'] = 'When the submission was made.';
$string['privacy:metadata:postings:userid'] = 'The learner.';
$string['program_odl'] = 'ODL';
$string['program_pd'] = 'PD';
$string['programheading'] = 'Programs';
$string['programheading_desc'] = 'A course\'s category decides whether it is ODL or PD. Only learners enrolled through OCE enrollment, in a section whose roster status is mapped to Enroll, are posted.';
$string['refusals_intro'] = 'OCE refused these grade submissions with a bad request (400) or did not find the section (404). Each needs to be fixed in Moodle or in OCE before the grade can be posted. Follow the link to see the learner and grade in Moodle. You are told about each problem once, and again only if it changes.';
$string['refusals_item'] = '{$a->program} grade from {$a->source} at {$a->time} for section {$a->section} in course {$a->courseid}: HTTP {$a->status} {$a->code}: {$a->detail} Request id: {$a->requestid}.';
$string['refusals_subject'] = '{$a->site}: OCE refused {$a->count} grade submission(s)';
$string['refusalsrecipients'] = 'Refused grade email recipients';
$string['refusalsrecipients_desc'] = 'Users who get the email, after each run, about grades OCE refused (400) or sections it did not find (404). Only those allowed to see the submission history can open its links. When no one is chosen, the site administrators get it.';
$string['refusalsretry'] = 'The email about refused grade submissions could not be delivered. It will be tried again.';
$string['responselog'] = 'Response log';
$string['responselog_attempt'] = 'Attempt';
$string['responselog_bodyrequestid'] = 'Request id in the body';
$string['responselog_code'] = 'Code';
$string['responselog_http'] = 'HTTP status';
$string['responselog_none'] = 'No request was sent for this submission, or it was made before response logs were kept in 0.4.0.';
$string['responselog_returned'] = 'Returned by OCE';
$string['runstopped'] = 'Grade posting stopped early: {$a} The rest are tried on the next run.';
$string['searchusers'] = 'Search users by name';
$string['settingsproblem'] = 'Grades cannot be sent with these settings: {$a}';
$string['settingsproblem_generic'] = 'Grades cannot be sent until a site administrator fixes the OCE post grades settings.';
$string['source_all'] = 'Post all grades';
$string['source_recent'] = 'Post recent grades';
$string['source_scheduled'] = 'Scheduled task';
$string['source_unknown'] = 'Before 0.3.0';
$string['status_badrequest'] = 'Refused by OCE';
$string['status_exists'] = 'Different grade already in OCE';
$string['status_failed'] = 'Failed';
$string['status_invalid'] = 'Not accepted';
$string['status_notenrolled'] = 'Not enrolled in OCE';
$string['status_notfound'] = 'Section not found in OCE';
$string['status_posted'] = 'Posted';
$string['statusheading'] = 'Last runs';
$string['task_audit_finals'] = 'Audit final tags and course completion for OCE grade posting';
$string['task_post_odl'] = 'Post ODL grades to OCE';
$string['task_post_pd'] = 'Post PD grades to OCE';
$string['task_retry_refusals'] = 'Email a recipient again about refused OCE grade submissions';
$string['timeout'] = 'Request timeout';
$string['timeout_desc'] = 'Seconds to wait for each request.';
$string['token'] = 'Bearer token';
$string['token_desc'] = 'Enter the token without the word "Bearer". This is the only token grades are sent with. The OCE enrollment plugin\'s token is never used, so posting stops until this is set.';
