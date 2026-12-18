# OCE Post Grades (local_pg_oce)

Posts final grades from Moodle to the LSU Online & Continuing Education
registration system. It replaces local_d1's grade posting for courses enrolled
through [enrol_oce](../../enrol/oce).

- Moodle 4.5 – 5.3
- PHP 8.3 – 8.5
- Requires enrol_oce
- Release 0.6.0-Flabbergasted-Fossa

## Install

1. Copy this folder to `local/pg_oce` (Moodle 5.1+: `public/local/pg_oce`).
2. Visit Site administration > Notifications.
3. Under Site administration > Plugins > Local plugins > OCE post grades,
   enter this plugin's **bearer token**, and choose the ODL and PD categories
   and the **Final** tag. Only **standard** tags are listed. If the site already
   has a standard course module tag named "Final", the install picks it for
   you. Under **Problem emails**, search by name for who gets each problem
   email; with no one chosen, the site admins get it. The top of the page warns
   if the web service settings would stop every run.

Nothing runs from the command line. Grades post from the scheduled tasks and
from the course buttons.

| Task | Default schedule |
| --- | --- |
| Post ODL grades to OCE | Every hour at :00 |
| Post PD grades to OCE | Every day at 05:00 |
| Audit final tags and course completion for OCE grade posting | Every day at 08:00 |

When an email about refused grades can't be delivered to a recipient, an ad hoc
task tries that recipient again.

All of the plugin's code is in classes under the `\local_pg_oce\` namespace.
The only global functions are the three Moodle looks up by name:
`local_pg_oce_extend_navigation_course()`, `xmldb_local_pg_oce_install()` and
`xmldb_local_pg_oce_upgrade()`.

## How grades are sent

Each grade is one request:

```
PUT {domain root}{grade endpoint}
Authorization: Bearer <token>
Accept: application/json, application/problem+json
Content-Type: application/json
Idempotency-Key: pg-oce-<section id>-<learner id>-<run time>
X-Request-ID: <32 hex characters, new for every attempt>

{"grade": "B+", "completion_date": "2026-12-01"}
```

The body never has any other field, since OCE refuses unknown fields with a 400.

| Setting | Default |
| --- | --- |
| Domain root | `https://somewhere.over.rainbow` |
| Grade endpoint | `/api/something/version/yep/{id}/grades/{student_number}/` |
| Bearer token | Empty. Posting stops until it is set |
| Request timeout | 30 seconds (at most 120; connecting at most 10) |
| Parallel requests | 5 (choose 1–20) |

**Only this plugin's own token is used.** enrol_oce's token is never read, even
when this one is empty, so a grade token is always chosen on purpose for the
grade service.

`{id}` is the OCE section id from `enrol_oce_sections.sectionid`.
`{student_number}` is the learner id, `enrol_oce_learners.learnerid`, not the
learner's student number. (`{learnerid}` and `{sectionid}` work as well.) A
learner id may only contain letters, digits, `.`, `_` and `-`, and be at most
64 characters.

The settings are checked strictly before anything is sent:

- The domain root must be **HTTPS**, with an optional port and nothing after
  the host, so the token is never sent unencrypted.
- The endpoint must start with `/` and have exactly one section placeholder
  and one learner placeholder. Its fixed parts may only use letters, digits,
  `.`, `_`, `-` and `/`, with no `..`, no `//` and no query.
- The token must be set, and may only contain visible ASCII characters, with
  no spaces. Enter it without the word "Bearer".

Redirects are never followed. Requests go through Moodle's HTTP client, so the
site's proxy and blocked-host settings apply. The token is marked as a
sensitive parameter, so it never appears in a stack trace.

### OCE's answers

OCE answers 200 for the first post and for the **same grade sent again**, so a
repeat never burns the row. Every answer carries `X-Request-ID`, which OCE
echoes from the request. It is logged with each result and stored with each
submission, so any submission can be found in OCE's logs.

| Answer | Recorded as | What happens |
| --- | --- | --- |
| 200 | `posted` | The only answer that counts as posted. The grade and date OCE says it stores are kept in their own columns. If they differ from what was sent (a repeat returns the first date), the run warns. |
| Any other 2xx | `failed` | Not counted as posted. Tried again on the next run. |
| 409 `grade_already_posted` | `exists` | OCE holds a **different** grade. Skipped and logged with OCE's reason. Scheduled runs don't send it again. |
| 409 `not_enrolled` | `notenrolled` | Skipped and logged with OCE's reason. Tried again on the next run, in case the learner is enrolled later. |
| 400 `invalid_grade` | `invalid` | Logged as an error and **emailed**. |
| Any other 400, such as `validation_error` | `badrequest` | Logged as an error, with each refused field, and **emailed**. |
| 404 `not_found` | `notfound` | Logged as an error and **emailed**. |
| 401 or 403 | `failed` | Stops the run. See below. |
| Network error, 408, 429, 5xx | `failed` after retries | Retried twice with the same idempotency key. See below. |

### Emails about refused requests

At the end of each run, the users chosen in **Refused grade email
recipients** (or the site admins, when no one usable is chosen) each get **one
email** listing every 400 and 404 from that run, up to 100 entries per email. Each entry has the course name,
course id and section, the program, the source (scheduled task or button), the
time, the HTTP status, OCE's code and reason (with each refused field for a
validation error), OCE's request id, and a **link to the submission** in the
protected history.

The email leaves out the learner's name, learner id and grade, since email is
outside Moodle's access checks. Following the link shows them to anyone allowed
to see the history, so choose recipients who can see it.

Each problem is emailed **once**. Later runs that get the same answer for the
same grade, date and destination log and store it again, but don't email it
again. A changed grade, date or answer counts as a new problem.

If the email can't be delivered to a recipient, an ad hoc task retries **that
recipient alone**, with Moodle's growing delay. It only sends email; it never
sends a grade again. Before sending, the retry checks that the user is still an
active recipient and leaves out submissions that have since been deleted.

### Every attempt is logged

Each request sent for a submission is stored as its own row in
`local_pg_oce_attempts`, in typed columns (no JSON). A row holds the time, the
HTTP status, OCE's code and detail, the `X-Request-ID` (from the answer's header,
or else from its body, or else the one sent), the `request_id` from a problem
answer's body, and the documented fields of a 200 answer: `section_id`,
`student_number`, `grade` and `completion_date`. A field is kept only when it
has the documented shape.

### Re-checks, locks and stopping

Grades go out one course at a time. The run holds a **lock on the course**
while sending, so a button press and a scheduled run never post the same course
at once. A run that finds a course locked leaves its grades for the next run.

**Just before every batch and every retry**, the run checks again that:

- the Final tag setting is the same and the course still has exactly the same
  one tagged final;
- each learner's roster row in the section still counts (see below), with the
  same learner id, and its grading scheme still accepts the grade;
- for a scheduled run, OCE hasn't accepted the grade meanwhile.

A learner who no longer qualifies isn't sent. If they were already tried in
this run, the failed try is stored with the reason.

Grades go out in batches of 50, up to *Parallel requests* at a time. Sending
**stops** when OCE refuses the token (HTTP 401 or 403), or when **two batches
in a row** failed with nothing but network or server errors even after
retries. One bad batch on its own doesn't stop the run. The rest are counted as
"left for the next run". A scheduled run that stops this way then **fails the
task**, so Moodle tries it again later with its usual growing delay instead of
hammering the API.

### Checks before sending

An ODL grade must be a letter OCE accepts: `A` through `D` with an optional
`+` or `-`, or `F`. A PD grade is always `Pass`. On top of that, the section's
own grading scheme is checked: a `pass_fail` section only takes `Pass` or
`Fail`, and a `letter` section only takes letters. A grade that doesn't fit,
such as a course letter of `E`, is recorded as `invalid` with the reason and
isn't sent. Since nothing was sent, it isn't emailed either.

## Who is posted, and when

These are local_d1's rules with these changes:

- A final activity is one that carries the **Final** tag. Activity names do
  not matter.
- The learner must be enrolled through enrol_oce, and have a roster row in
  `enrol_oce_enrollments` for the course that counts. They are posted once for
  each such section.
- Course completion is required for both ODL paths, not only the assignment
  path, and it must not be **waiting to be recalculated**.
- A course with more than one tagged final is **blocked**. See
  [Final tag problems](#final-tag-problems).

**Expired learners are posted. Departed learners are not.** An enrollment that
ran out still counts, so a learner who finishes at the last minute and expires
before the next run is still posted. A learner counts when all of these hold:

- their Moodle account is not suspended;
- their enrol_oce enrollment is **active**, and the enrol_oce method is enabled
  in the course, whatever the enrollment's **end date**;
- their roster row's status is mapped to **Enroll**, or is `expired`, whatever
  the row's end date;
- their roster row's status is not `dropped`, `suspended`, `unenrolled` or
  `missing`.

enrol_oce suspends a learner's Moodle enrollment when OCE drops them, so a drop
always stops posting, even when the end date has also passed.

### ODL (letter grades)

The ODL task runs **every hour at :00**. It looks back *ODL days prior* days
(default 7). A learner qualifies through either path below:

| | Assignment path | Quiz path |
| --- | --- | --- |
| Final | Tagged assignment | Tagged quiz |
| Needs | Latest submission is `submitted` | Quiz grade of 0 or more |
| Both need | Course complete, and a course total of 0 or more | Same |
| Window | Submission, course total or course completion changed | Latest finished attempt, quiz grade or course completion changed |
| Completion date | Submission time | Latest finished attempt, or else the quiz grade time |

**No ODL grade is ever sent before the course is complete.** The learner's
course completion must be recorded and not waiting to be recalculated. This
holds for the scheduled run and both buttons, including **Post all grades**.
The completion is checked again just before each batch and each retry, so a
completion removed or sent for recalculation mid-run stops that learner's
grade.

The completion time counts in the window. A learner whose course is marked
complete long after they submitted, such as by a teacher's manual completion,
is posted on the next run after it's complete.

The grade is the course total's letter, **exactly as the gradebook shows it**.
It comes from Moodle's own formatter, `grade_format_gradevalue()`, given the
course total item with the learner's own range and the item's decimals. That
is the function LSU's Better Letters changes hook into, so the letter posted
always matches what the learner and the teacher see. The letters themselves
come from the course, or else the nearest category above it, or else the site,
or else Moodle's defaults.

### PD (Pass)

The PD task runs **every day at 05:00**. It looks back *PD days prior* days
(default 7).

- The final can be any graded activity with the tag.
- The final's grade **and** the course total must both reach the **PD pass
  threshold** (default 70%).
- The final's completion, its grade, or the course total must have changed in
  the window.
- Course completion is required only when **PD requires course completion**
  is on (off by default, as in local_d1). When it's on, PD follows the ODL
  rule above: the course completion must be recorded and settled, it's checked
  again before each batch and retry, and its time counts in the window.
- Courses whose full name starts with `Master ` or whose short name starts
  with `LCCON.Online` or `LCRES.Online` are skipped. Both lists are settings.
- The grade is always `Pass`, so learners below the threshold are never sent.
- The completion date is the final's completion time, or else its grade time.
  Completion counts whether or not it requires a passing grade.

### Categories

A course belongs to ODL or PD by its category. With **Include subcategories**
on (the default), the nearest selected category above the course decides.
This matters because enrol_oce creates department categories under its base
category. ODL wins when the same category is selected for both programs.

## Submission history

Every submission is **its own row** in `local_pg_oce_postings`, even though a
grade should normally go to each learner and section only once. A row holds
the grade and date sent, where it was sent, what made it (the scheduled task
or a button), the final it came from, the outcome, the HTTP status, OCE's code,
message and request id, the grade and date OCE says it stores, and the number
of attempts. A later failure never erases an earlier acceptance.

Where a grade was sent is kept as a SHA-256 hash of the full URL, so the test
and production services are told apart even when they use the same section and
learner ids. A grade accepted by the test service never stops a grade going to
production.

A refusal made before anything is sent, such as a letter OCE doesn't accept,
would repeat on every hourly run. The same refusal of the same grade only
updates the time of the learner's latest row instead of adding another.

The scheduled tasks don't send a grade again once OCE answered 200 or
`grade_already_posted` for the same destination. If the Moodle grade later
changes, the run log warns that it must be changed in OCE. The course buttons
always send, so a grade OCE lost can be pushed again. A repeat of the same
grade gets a 200 and a new history row.

### The history page

**View the OCE grade submission history** (`local/pg_oce/history.php`) lists a
course's submissions, newest first, 100 to a page. It shows each learner, learner
id, section, grade, date, source, outcome, message, attempts and request id.
Each row opens that submission's **response log**: its details, what OCE says it
stores, and every attempt with its status, code, detail, both request ids and
the fields OCE returned.

Reading it needs **both** `local/pg_oce:viewhistory` (managers by default) and
`moodle/grade:viewall` in the course, since it shows every learner's grade.
Teachers can post grades but don't see the history unless they are given the
capability. A submission is only ever shown through its own course.

## Faculty buttons

Users with `local/pg_oce:postgrades` (editing teachers and managers by
default) see **Post grades to OCE** in the course's Participants menu. It
appears in ODL and PD courses that are mapped to an OCE section. The page
shows the course's tagged final and offers two buttons:

- **Post recent grades** uses the program's days-prior window.
- **Post all grades** looks at all time. It needs `local/pg_oce:postall`,
  which only site administrators have by default.

Before anything is sent, the page shows:

- how many grades **each button would send**, worked out the same way a run
  would but without sending, storing or emailing anything;
- how many learners are held back, and why: a course with several tagged
  finals, a grade OCE won't accept, or no OCE section that counts;
- a warning when an ODL course can't be completed (see
  [Course completion](#course-completion));
- a link to the **submission history**, for those allowed to read it.

**Stale previews are refused.** Each button carries a key made from the
destination, the program, the final tag, the course's tagged final, the
look-back window, the pass threshold and whether the program requires course
completion. If any of these changed after the page
was loaded, pressing the button posts nothing and shows a fresh preview with a
warning to check the new counts.

A run starts only from a **POST** with a valid sesskey, so a link, an image or
a crafted URL can never start one. The buttons are hidden while the course has
no tagged final or more than one, or while the web service settings would stop
the run. Only users who can change site settings see which setting is wrong.
Everyone else sees that a site admin needs to fix the settings, so the
service's address isn't shown to everyone who can post.

A run releases the user's session while it waits on OCE, so their other Moodle
pages keep working. The page streams the run log, says why if sending stopped
early, and links to the history. Each run is logged as the **Grades posted to
OCE** event.

## Final tag problems

**Posting runs** check their program's courses inline, before posting
anything. A course with more than one tagged final is **blocked**: none of its
grades are posted, the run log warns about it on every run, and its learners
are counted as "blocked by several finals", until only one activity carries
the tag. OCE courses with no tagged final are warned about in the run log.
Runs don't send email.

The **daily audit** (08:00) checks **every course mapped to an OCE section**,
whatever its category, plus every course in the ODL and PD categories. Hidden
and ungraded activities count. Activities being deleted don't.

Every course that fails the check goes into **one email**, sent on **every
audit** until the course is fixed. The email has two sections:

- Mapped courses with **no** tagged activity, with each course's full name and
  link.
- Courses with **more than one** tagged activity, with each course's full name
  and link and a link to each tagged activity.

The email goes to the users named in enrol_oce's **contacts** setting who are
active, and to the active users chosen in **Final tag email recipients**. When
no one usable is chosen there, the site admins get it instead. A contact that
isn't an active user is noted in the task log. If the email reaches no one, the task fails so Moodle runs it
again.

Staff who can post grades also see a **warning on the course page** of a mapped
course with no tagged final, or with several (each linked).

The final tag must be a **standard** tag (Site administration > Appearance >
Manage tags), because Moodle deletes a tag that isn't standard once nothing
carries it, which would turn posting off. The setting only lists standard tags.
If the chosen tag stops being standard, posting stops with a "no final tag"
error until it's standard again or another tag is chosen.

## Course completion

Every ODL path needs the learner's **course completion**, and so does PD when
**PD requires course completion** is on. A course that can't be completed will
never post a grade. The plugin checks the mapped courses of each program that
requires completion for three reasons, in this order:

1. Course completion is turned off for the whole site.
2. Course completion is turned off in the course.
3. The course has no completion criteria.

These courses are reported before anyone waits on a grade:

- Posting runs and course buttons warn in their log.
- Staff who can post grades see a warning, with a link to the course's
  completion settings, on the course page and on the post grades page.
- The daily audit sends **one email** listing every such course, each with its
  reason and links, to the active users chosen in **Course completion email
  recipients**, or the site admins when no one usable is chosen. It's sent on **every audit** until
  each course is fixed.

When **PD requires course completion** is off, PD courses aren't checked.

## Problem email recipients

Each problem email has its own list, chosen by searching users by name:

| Setting | Email |
| --- | --- |
| Final tag email recipients | Daily final tag audit (plus enrol_oce's contacts) |
| Course completion email recipients | Daily course completion audit |
| Refused grade email recipients | Refused grades (400) and unknown sections (404), after each run |

When a list is empty, or none of its users is active, the site admins get that
email. The settings store user ids. A user deleted from Moodle is taken off
every list. A suspended user stays chosen but isn't emailed.

## Security

- Posting starts only from the scheduled tasks or a POST with a valid sesskey
  by a user with `local/pg_oce:postgrades` in the course. "Post all grades"
  also needs `local/pg_oce:postall`.
- Only this plugin's own token is used, over HTTPS only, with no redirects.
  Moodle's blocked hosts and proxy settings apply. The token must be visible
  ASCII, so it can't break a header, and it's kept out of stack traces.
- The section id is a number, and the learner id must match
  `^[A-Za-z0-9._-]{1,64}$` exactly (a trailing newline is refused). It's
  URL-encoded in the path, so neither can change the URL or a header.
- Each request has a time limit (at most 120 seconds, connecting at most 10).
  An answer is cut off past 1 MB, whether or not it says how large it is.
- Text from OCE, or from a network error, is repaired to valid UTF-8 and
  stripped of control characters before it's stored, logged or emailed, so a
  broken answer can't stop a run after OCE stored the grade. Codes and request
  ids must match strict patterns. Returned fields are kept only when they have
  the documented shape.
- Everything shown on a page is escaped, including the run log, OCE's
  messages and course and activity names.
- The history needs `local/pg_oce:viewhistory` and `moodle/grade:viewall`. Emails
  leave out learners' names, learner ids and grades.
- Privacy export and deletion cover submissions and their attempts. Deleting
  a course or a user removes them.

## Tables

| Table | Key | Holds |
| --- | --- | --- |
| `local_pg_oce_postings` | One row per submission | Section, learner id, final, source, destination hash, grade, completion date, outcome, HTTP status, error code, message, OCE request id, attempts, when the admins were emailed, the grade and date OCE stores |
| `local_pg_oce_attempts` | One row per request | The submission, attempt number, time, HTTP status, code, detail, both request ids, and the fields of a 200 answer |

Deleting a course removes its rows from every table, and deleting a user
removes their submissions and attempts.

### Upgrading from 0.5.x

The three recipient lists start empty, so every problem email keeps going to
the site admins until users are chosen. Retries queued before the upgrade still
run, as long as their user is still a recipient.

### Upgrading from 0.5.1

The upgrade drops `local_pg_oce_finalalerts` and `local_pg_oce_complalerts`.
The audits no longer remember which courses they already reported. It also
makes the chosen final tag a standard tag, since only standard tags can be
chosen from now on, so posting carries on without choosing it again.

### Upgrading from 0.3.0

The upgrade adds the attempts and completion tables and the columns for what
OCE stores. Any submission stored as `posted` with an HTTP status other than
200 is marked `failed`, with the reason in its message, so the next run can send
it again. Submissions from before 0.4.0 have no response log.

### Upgrading from 0.2.0

The upgrade turns each stored row into a submission row. It adds the
destination from the current settings. When a row shows a later failure over a
grade OCE had accepted, the acceptance is kept as its own `posted` row. The
upgrade can be run again safely if it's interrupted.

## Tests

`tests/poster_test.php` covers both programs and both ODL paths. It also
covers the window, the threshold, expired and departed learners, grading
schemes, OCE letter checks, decimal letter boundaries, category letters,
exclusions, blocking, the audit task and its coverage, recipients and emails,
the course page warnings, the course completion check and the PD completion
setting, waiting for late completions, the completion re-check before retries,
the preview and its key,
course locks, the re-checks before retries, the per-submission history and its
access, the attempts log, every OCE answer (200, other 2xx, both 409s, 400s and
404), the refusal emails, their once-only rule and per-admin retry, retries,
stopping on a refused token or a down API, the settings checks, the guards on
external data, and the rule that enrol_oce's token is never used. It uses a
fake API, so it needs no network.
`tests/privacy/provider_test.php` covers the privacy provider.
