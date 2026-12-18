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

use moodle_exception;

defined('MOODLE_INTERNAL') || die();

// Load Moodle's file and HTTP helpers, which the HTTP client relies on.
require_once($GLOBALS['CFG']->libdir . '/filelib.php');

/**
 * Sends final grades to the OCE web service.
 *
 * Each grade is a PUT of {"grade", "completion_date"} to the grade endpoint, with the bearer token, an
 * Idempotency-Key header, so a retried request never writes twice, and an X-Request-ID header, which OCE echoes back
 * so each answer can be traced in OCE's logs. OCE answers 200 with the grade it stores, also when the same grade is
 * sent again, 409 with a code when it holds a different grade or the learner is not enrolled, 400 with a code when the
 * grade or the body is refused, and 404 when it does not know the section. Each call sends one round of requests, and the
 * poster sends network errors, HTTP 408, HTTP 429 and HTTP 5xx again with the same key, after checking the learner
 * still qualifies. The domain root must be HTTPS and the endpoint must have exactly one section placeholder and one
 * learner placeholder. Only this plugin's own token is used, never the OCE enrollment plugin's, and redirects are
 * never followed, so the token never leaves the configured host.
 *
 * @package    local_pg_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api {
    /** @var string The default domain root. */
    public const DEFAULT_ROOT = 'https://somewhere.over.rainbow';

    /** @var string The default grade endpoint. */
    public const DEFAULT_ENDPOINT = '/api/something/version/yep/{id}/grades/{student_number}/';

    /** @var string The placeholder the endpoint uses for the OCE section id. */
    public const SECTION_PLACEHOLDER = '{id}';

    /** @var string The placeholder the endpoint uses for the learner id, which the API calls the student number. */
    public const LEARNER_PLACEHOLDER = '{student_number}';

    /** @var string The characters a learner id may have, so it can never change the request path. */
    public const LEARNER_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    /** @var int The number of attempts per request when there is a network error, HTTP 429 or HTTP 5xx. */
    public const MAX_ATTEMPTS = 3;

    /** @var int The maximum number of characters of a response body to keep as the error detail. */
    private const SNIPPET_LENGTH = 1000;

    /** @var int The largest response body accepted, in bytes. */
    private const MAX_BODY_BYTES = 1048576;

    /** @var int The longest one request may take, in seconds, whatever the timeout setting says. */
    public const MAX_TIMEOUT = 120;

    /** @var callable|null A replacement for the HTTP layer, which the unit tests use. */
    private static $transport = null;

    /** @var int The number of seconds to wait before the first retry, which grows with each retry. */
    private static int $retrydelay = 2;

    /** @var int The number of HTTP requests made since the transport was last set. */
    public static int $requests = 0;

    /**
     * Replaces the HTTP layer, which the unit tests use to answer requests without a network.
     *
     * The transport is called with the method, URL, headers and body, and must return an array with the
     * keys status, body and error, where error is an empty string when a response arrived.
     *
     * @param callable|null $transport The replacement, or null to use Moodle's HTTP client again.
     * @param int $retrydelay The number of seconds to wait before the first retry.
     */
    public static function set_transport(?callable $transport, int $retrydelay = 2): void {

        // Keep the replacement and the retry delay, and start counting requests from zero.
        self::$transport = $transport;
        self::$retrydelay = max(0, $retrydelay);
        self::$requests = 0;
    }

    /**
     * Returns this plugin's own bearer token.
     *
     * The OCE enrollment plugin's token is never used, even when this plugin has none, so a grade token is always
     * chosen on purpose for the grade service it is sent to.
     *
     * @param \stdClass|null $config The plugin configuration, or null to load it.
     * @return string The token, or an empty string when none is set.
     */
    public static function token(?\stdClass $config = null): string {

        // Read this plugin's own token, and nothing else.
        $config = $config ?? get_config('local_pg_oce');
        return trim((string) ($config->token ?? ''));
    }

    /**
     * Checks whether the domain root, endpoint and a token are all set.
     *
     * @return bool True when grades can be sent.
     */
    public static function is_configured(): bool {

        // Read the settings once, and check each one the requests need.
        $config = get_config('local_pg_oce');

        return trim((string) ($config->domainroot ?? '')) !== ''
            && trim((string) ($config->gradeendpoint ?? '')) !== ''
            && self::token($config) !== '';
    }

    /**
     * Reads and checks the settings a request needs.
     *
     * @return \stdClass The settings, with root, endpoint, token and timeout.
     * @throws moodle_exception When a setting is missing or does not have the shape the API needs.
     */
    public static function settings(): \stdClass {

        // Read the settings, trimming the domain root's trailing slash and never waiting less than 5 seconds.
        $config = get_config('local_pg_oce');
        $settings = (object) [
            'root' => rtrim(trim((string) ($config->domainroot ?? '')), '/'),
            'endpoint' => trim((string) ($config->gradeendpoint ?? '')),
            'token' => self::token($config),
            'timeout' => min(self::MAX_TIMEOUT, max(5, (int) ($config->timeout ?? 30))),
        ];

        // Refuse to send anything when a setting is missing.
        if ($settings->root === '' || $settings->endpoint === '' || $settings->token === '') {
            throw new moodle_exception('notconfigured', 'local_pg_oce');
        }

        // Refuse a domain root that is not HTTPS, or that has anything after the host and port, so the token is
        // always encrypted and the endpoint always decides the path.
        if (
            !preg_match('#^https://[a-z0-9.-]+(:[0-9]{1,5})?$#iD', $settings->root)
                || !filter_var($settings->root, FILTER_VALIDATE_URL)
        ) {
            throw new moodle_exception('baddomainroot', 'local_pg_oce', '', s($settings->root));
        }

        // Write the accepted aliases as the standard placeholders, so the shape check sees one spelling of each.
        $settings->endpoint = strtr($settings->endpoint, [
            '{sectionid}' => self::SECTION_PLACEHOLDER,
            '{learnerid}' => self::LEARNER_PLACEHOLDER,
        ]);

        // Refuse an endpoint that does not have the API's shape.
        if (!self::endpoint_ok($settings->endpoint)) {
            throw new moodle_exception('badendpoint', 'local_pg_oce', '', s($settings->endpoint));
        }

        // Refuse a token with spaces in it, which would break the Authorization header.
        if (!preg_match('/^[\x21-\x7E]+$/D', $settings->token)) {
            throw new moodle_exception('badtoken', 'local_pg_oce');
        }

        // Return the settings.
        return $settings;
    }

    /**
     * Checks that an endpoint is a plain path with one section placeholder and one learner placeholder.
     *
     * @param string $endpoint The endpoint, with the standard placeholders.
     * @return bool True when the endpoint has the shape the API needs.
     */
    public static function endpoint_ok(string $endpoint): bool {

        // Require exactly one of each placeholder.
        if (
            substr_count($endpoint, self::SECTION_PLACEHOLDER) !== 1
                || substr_count($endpoint, self::LEARNER_PLACEHOLDER) !== 1
        ) {
            return false;
        }

        // Put plain text where the placeholders are, so only the fixed parts of the path are checked.
        $literal = str_replace([self::SECTION_PLACEHOLDER, self::LEARNER_PLACEHOLDER], 'x', $endpoint);

        // Require a path that starts with a slash and holds only letters, digits, dots, dashes, underscores and slashes,
        // with no "..", no "//", and no query or fragment.
        return (bool) preg_match('#^/[A-Za-z0-9._/-]+$#D', $literal)
            && !str_contains($literal, '..')
            && !str_contains($literal, '//');
    }

    /**
     * Returns why the settings cannot be used, for the settings page.
     *
     * @return string|null The problem, or null when the settings are usable.
     */
    public static function settings_problem(): ?string {

        // Try the same checks a run makes, and give back the message of the first one that fails.
        try {
            self::settings();
        } catch (moodle_exception $e) {
            return $e->getMessage();
        }

        // Report no problem.
        return null;
    }

    /**
     * Builds the URL for one learner's grade in one section.
     *
     * @param \stdClass $settings The settings from settings().
     * @param int $sectionid The OCE section id.
     * @param string $learnerid The learner id from enrol_oce_learners, which the API calls the student number.
     * @return string The URL.
     * @throws moodle_exception When the learner id has characters that are not allowed.
     */
    public static function url(\stdClass $settings, int $sectionid, string $learnerid): string {

        // Refuse a learner id that could change the request path.
        if (!preg_match(self::LEARNER_ID_PATTERN, $learnerid)) {
            throw new moodle_exception('badlearnerid', 'local_pg_oce', '', s($learnerid));
        }

        // Fill the section id and the encoded learner id into the endpoint, whose placeholders settings() has already
        // written in their standard spelling.
        $path = strtr($settings->endpoint, [
            self::SECTION_PLACEHOLDER => (string) $sectionid,
            self::LEARNER_PLACEHOLDER => rawurlencode($learnerid),
        ]);

        // Join the domain root and the path with exactly one slash.
        return $settings->root . '/' . ltrim($path, '/');
    }

    /**
     * Returns the hash that names where a learner's grade in a section is sent.
     *
     * The history keeps this instead of the URL, so the test and production services are told apart even when they
     * use the same section and learner ids, and a grade accepted by one never stops a grade going to the other.
     *
     * @param \stdClass $settings The settings from settings().
     * @param int $sectionid The OCE section id.
     * @param string $learnerid The learner id.
     * @return string The SHA-256 hash of the URL.
     */
    public static function destination(\stdClass $settings, int $sectionid, string $learnerid): string {

        // Hash the full URL the grade is sent to.
        return hash('sha256', self::url($settings, $sectionid, $learnerid));
    }

    /**
     * Sends one round of grades, with up to $concurrency requests open at once.
     *
     * Each grade needs sectionid, learnerid, grade, completion_date and idempotencykey. Each request gets a new
     * X-Request-ID, so every attempt can be found in OCE's logs. Nothing is retried here.
     * The caller checks each learner again and sends the transient failures in a later round with the same key.
     *
     * @param \stdClass $settings The settings from settings().
     * @param \core\http_client|null $client The client from client(), or null when the unit tests replaced it.
     * @param \stdClass[] $grades The grades, keyed by any key.
     * @param int $concurrency The largest number of requests to have open at once.
     * @return array<int|string,\stdClass> Each result under the same key, as describe() returns it, with transient
     *     (true when the request is worth sending again) added.
     */
    public static function put_round(
        \stdClass $settings,
        ?\core\http_client $client,
        array $grades,
        int $concurrency
    ): array {

        // Build each request, so it has exactly the same URL, body and idempotency key in every round.
        $requests = [];
        foreach ($grades as $key => $grade) {
            $requests[$key] = (object) [
                'url' => self::url($settings, (int) $grade->sectionid, (string) $grade->learnerid),
                'body' => json_encode(
                    ['grade' => $grade->grade, 'completion_date' => $grade->completion_date],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                ),
                'headers' => self::headers($settings->token, (string) $grade->idempotencykey, bin2hex(random_bytes(16))),
            ];
        }

        // Send every request, and read each answer.
        $results = [];
        foreach (self::send_many($client, $requests, max(1, $concurrency)) as $key => $response) {
            // Count the request.
            self::$requests++;

            // Describe the answer, falling back to the request id that was sent when OCE gave none back.
            $result = self::describe($response, $requests[$key]->headers['X-Request-ID']);

            // Note whether the answer is worth sending again.
            $result->transient = self::transient($response['status'], $response['error']);
            $results[$key] = $result;
        }

        // Return the results in the order the grades were given.
        return array_replace(array_intersect_key($grades, $results), $results);
    }

    /**
     * Waits before a round of retries, a little longer for each round.
     *
     * @param int $round The number of rounds already sent, which is 1 before the first retry.
     */
    public static function backoff(int $round): void {

        // Wait the retry delay times the round, when there is a delay at all.
        $wait = self::$retrydelay * max(1, $round);
        if ($wait > 0) {
            sleep($wait);
        }
    }

    /**
     * Checks whether an answer is a temporary failure worth trying again.
     *
     * @param int $status The HTTP status, or 0 when no response arrived.
     * @param string $error The transport error, or an empty string.
     * @return bool True for a network error, a timeout, too many requests, or a server error.
     */
    public static function transient(int $status, string $error = ''): bool {

        // Treat a request with no answer, a timeout, a rate limit and any server error as temporary.
        return $error !== '' || $status === 0 || $status === 408 || $status === 429 || $status >= 500;
    }

    /**
     * Checks whether an answer means the token was refused.
     *
     * @param int $status The HTTP status.
     * @return bool True for HTTP 401 or 403.
     */
    public static function auth_failed(int $status): bool {

        // Treat unauthorised and forbidden as a token problem, which no retry can fix.
        return $status === 401 || $status === 403;
    }

    /**
     * Builds the request headers.
     *
     * @param string $token The bearer token, which is kept out of stack traces.
     * @param string $key The idempotency key.
     * @param string $requestid The request id, which OCE echoes back.
     * @return array The headers keyed by name.
     */
    private static function headers(#[\SensitiveParameter] string $token, string $key, string $requestid): array {

        // Send the bearer token, accept JSON and problem JSON, say the body is JSON, and add both ids.
        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json, application/problem+json',
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $key,
            'X-Request-ID' => $requestid,
        ];
    }

    /**
     * Builds Moodle's HTTP client, which applies the site's proxy settings and blocked hosts.
     *
     * @param \stdClass $settings The settings from settings().
     * @return \core\http_client|null The client, which keeps connections open between requests, or null when the unit
     *     tests replaced the HTTP layer.
     */
    public static function client(\stdClass $settings): ?\core\http_client {

        // Build no client when the unit tests answer the requests themselves.
        if (self::$transport !== null) {
            return null;
        }

        // Limit how long each request may take, never follow a redirect, return HTTP errors as answers instead of
        // exceptions, and refuse a body that is too large.
        return new \core\http_client([
            'timeout' => $settings->timeout,
            'connect_timeout' => min(10, $settings->timeout),
            'allow_redirects' => false,
            'http_errors' => false,
            'curl' => [
                CURLOPT_MAXFILESIZE => self::MAX_BODY_BYTES,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => '\\local_pg_oce\\api::limit_body',
            ],
        ]);
    }

    /**
     * Sends PUT requests through the transport, or through Guzzle's pool with up to $concurrency open at once.
     *
     * The pool starts a new request as soon as one finishes, and returns each response, or the error that
     * stopped it, under the request's key.
     *
     * @param \core\http_client|null $client The client, or null when the transport is set.
     * @param \stdClass[] $requests The requests, each with url, body and headers.
     * @param int $concurrency The largest number of requests to have open at once.
     * @return array<int|string,array> The responses under the same keys, each with status, body and error.
     */
    private static function send_many(?\core\http_client $client, array $requests, int $concurrency): array {
        $responses = [];

        // Use the replacement transport when one was set, which is how the unit tests run.
        if ($client === null) {
            foreach ($requests as $key => $r) {
                // Ask the replacement for an answer, and read it the same way as a real one.
                $response = call_user_func(self::$transport, 'PUT', $r->url, $r->headers, $r->body);
                $responses[$key] = [
                    'status' => (int) ($response['status'] ?? 0),
                    'body' => (string) ($response['body'] ?? ''),
                    'error' => (string) ($response['error'] ?? ''),
                    'requestid' => (string) ($response['requestid'] ?? ''),
                ];
            }
            return $responses;
        }

        // Turn each request into a PUT request that Guzzle can send, under the same key.
        $psr = [];
        foreach ($requests as $key => $r) {
            $psr[$key] = new \GuzzleHttp\Psr7\Request('PUT', $r->url, $r->headers, $r->body);
        }

        // Send them all through the pool, which keeps up to $concurrency open and waits until each has an answer.
        $results = \GuzzleHttp\Pool::batch($client, $psr, ['concurrency' => $concurrency]);

        // Read each answer, or the error that stopped it, under its request's key.
        foreach ($requests as $key => $r) {
            $responses[$key] = self::response($results[$key] ?? null);
        }

        // Return the answers.
        return $responses;
    }

    /**
     * Turns one pool result into a response.
     *
     * @param mixed $result The response, or the error that stopped the request.
     * @return array The response, with status, body and error.
     */
    private static function response(mixed $result): array {

        // Read the status and body of an answer, whatever its status.
        if ($result instanceof \Psr\Http\Message\ResponseInterface) {
            return ['status' => $result->getStatusCode(), 'body' => (string) $result->getBody(), 'error' => '',
                'requestid' => $result->getHeaderLine('X-Request-ID')];
        }

        // Keep the message of an error that stopped the request, such as a connection failure or a timeout.
        $message = $result instanceof \Throwable ? $result->getMessage() : '';

        // Report a request with no answer as status 0, with a message that is never empty.
        return ['status' => 0, 'body' => '', 'error' => $message !== '' ? $message : 'Request failed', 'requestid' => ''];
    }

    /**
     * Turns a raw response into a result with the API's error code, a short detail and OCE's request id.
     *
     * A 200 answer carries the grade and completion date OCE stores, which on a repeat are the first ones sent.
     * A problem answer carries a code, a detail and, for a validation error, the message for each refused field.
     *
     * @param array $response The response, with the keys status, body, error and requestid.
     * @param string $sentid The request id that was sent, used when the answer has none.
     * @return \stdClass The result, with status, code, detail, requestid (the header's id, or the body's, or the one
     *     sent), bodyrequestid (the body's id), and the section_id, student_number, grade and completion_date of a 200
     *     answer, each null when the answer does not have a valid one.
     */
    private static function describe(array $response, string $sentid = ''): \stdClass {

        // Start the result with the status, and the request id OCE sent back in its header.
        $result = (object) [
            'status' => (int) $response['status'],
            'code' => null,
            'detail' => '',
            'requestid' => self::request_id((string) ($response['requestid'] ?? '')),
            'bodyrequestid' => null,
            'sectionid' => null,
            'student_number' => null,
            'grade' => null,
            'completion_date' => null,
        ];

        // Report a request that got no answer as status 0, with the cleaned error as its detail and the id that was
        // sent as its request id.
        if ($response['error'] !== '') {
            $result->status = 0;
            $result->detail = self::clean($response['error'], 1000);
            $result->requestid ??= self::request_id($sentid);
            return $result;
        }

        // Read no more of the body than is accepted, and decode it when it is JSON.
        $body = substr((string) $response['body'], 0, self::MAX_BODY_BYTES);
        try {
            $data = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $data = null;
        }

        if (is_object($data)) {
            // Keep the API's error code, such as not_enrolled, when it is a plain code.
            if (isset($data->code) && is_scalar($data->code) && preg_match('/^[A-Za-z0-9_.-]{1,50}$/D', (string) $data->code)) {
                $result->code = (string) $data->code;
            }

            // Take the message from the first of the usual fields that has one.
            foreach (['detail', 'message', 'error'] as $field) {
                if (isset($data->$field) && is_scalar($data->$field) && (string) $data->$field !== '') {
                    $result->detail = (string) $data->$field;
                    break;
                }
            }

            // Add each refused field and its messages, as a validation error lists them.
            if (isset($data->errors) && is_object($data->errors)) {
                $parts = [];
                foreach (get_object_vars($data->errors) as $field => $messages) {
                    $messages = is_array($messages) ? $messages : [$messages];
                    $parts[] = $field . ': ' . implode(' ', array_filter($messages, 'is_scalar'));
                }
                $result->detail = trim($result->detail . ' ' . implode('; ', $parts));
            }

            // Keep the request id in the body, which a problem answer carries.
            if (isset($data->request_id) && is_scalar($data->request_id)) {
                $result->bodyrequestid = self::request_id((string) $data->request_id);
            }

            // Keep the fields of a 200 answer, each only when it has the documented shape.
            if ($result->status === 200) {
                $result->sectionid = isset($data->section_id) && is_int($data->section_id) && $data->section_id > 0
                    ? $data->section_id : null;
                $result->student_number = isset($data->student_number) && is_string($data->student_number)
                    && preg_match(self::LEARNER_ID_PATTERN, $data->student_number) ? $data->student_number : null;
                $result->grade = isset($data->grade) && is_string($data->grade)
                    && preg_match('/^([A-D][+-]?|F|Pass|Fail)$/D', $data->grade) ? $data->grade : null;
                $result->completion_date = isset($data->completion_date) && is_string($data->completion_date)
                    && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data->completion_date) ? $data->completion_date : null;
            }
        }

        // Use the body's request id, or else the one that was sent, when the answer had no header id.
        $result->requestid ??= $result->bodyrequestid ?? self::request_id($sentid);

        // Use the body itself, without tags or extra spaces, when no message was found.
        if ($result->detail === '') {
            $result->detail = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
        }

        // Keep the detail as clean text short enough to log and store, and never empty.
        $result->detail = self::clean($result->detail, self::SNIPPET_LENGTH);
        if ($result->detail === '') {
            $result->detail = "HTTP {$result->status}";
        }

        // Return the result.
        return $result;
    }

    /**
     * Returns a request id when it is safe to log and store.
     *
     * @param string $id The request id.
     * @return string|null The id, or null when it is empty or has characters other than letters, digits and dashes.
     */
    private static function request_id(string $id): ?string {

        // Keep only an id of up to 64 letters, digits and dashes.
        $id = trim($id);
        return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id) ? $id : null;
    }

    /**
     * Turns text from outside Moodle, such as an answer's detail or a network error, into safe plain text.
     *
     * Invalid UTF-8 is repaired, since the database refuses it and the grade may already be stored in OCE by then,
     * and control characters are replaced, so the text cannot break a log line or an email.
     *
     * @param string $text The text.
     * @param int $length The most characters to keep.
     * @return string The cleaned text.
     */
    public static function clean(string $text, int $length): string {

        // Repair invalid UTF-8, turn control characters into spaces, and squeeze runs of spaces.
        $text = fix_utf8($text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/ {2,}/', ' ', $text) ?? '');

        // Cut the text to the length its column holds.
        return \core_text::substr($text, 0, $length);
    }

    /**
     * Stops a download once an answer is larger than any answer OCE sends, which curl calls while it receives data.
     *
     * CURLOPT_MAXFILESIZE stops an answer that says how large it is. This also stops one that does not, so a broken or
     * hostile server cannot fill memory.
     *
     * @param mixed $handle The curl handle.
     * @param int $downloadtotal The expected download size, or 0 when unknown.
     * @param int $downloaded The bytes received so far.
     * @param int $uploadtotal The expected upload size.
     * @param int $uploaded The bytes sent so far.
     * @return int 1 to stop the transfer, or 0 to go on.
     */
    public static function limit_body(
        mixed $handle,
        int $downloadtotal,
        int $downloaded,
        int $uploadtotal,
        int $uploaded
    ): int {

        // Stop once more than the largest accepted answer has arrived.
        return $downloaded > self::MAX_BODY_BYTES ? 1 : 0;
    }
}
