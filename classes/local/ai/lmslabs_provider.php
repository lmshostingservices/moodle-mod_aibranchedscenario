<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_aibranchedscenario\local\ai;

use curl;
use mod_aibranchedscenario\local\content_standard;
use mod_aibranchedscenario\local\schema;
use mod_aibranchedscenario\local\source_normaliser;

/**
 * LMS Labs implementation of the generation provider.
 *
 * Every call is one authenticated request to a single LMS Labs route that owns the
 * AI provider credentials, the prompt contract and the credit ledger. This plugin
 * sends a request identifier with each call so that a retry after a timeout cannot
 * be charged twice.
 *
 * @package    mod_aibranchedscenario
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lmslabs_provider implements provider {
    /**
     * Build a Moodle cURL client.
     *
     * The curl class lives in lib/filelib.php, which Moodle's bootstrap only loads
     * conditionally. A web request has usually pulled it in by some other route, but a
     * scheduled or ad-hoc task running under CLI cron has not, and generation runs as
     * an ad-hoc task. Requiring it here means the first generation job on a site does
     * not die with "Class curl not found".
     *
     * @return \curl
     */
    protected static function make_curl(): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        return new curl();
    }

    /** @var string Default API host. */
    const DEFAULT_HOST = 'https://lms-labs.com';

    /** @var string Route prefix for this plugin's operations. */
    const ROUTE_PREFIX = '/api/aibranchedscenario';

    /** @var int Fewest characters of source content the generate route accepts. */
    const MIN_GENERATE_CHARS = 50;

    /** @var int Most characters of source content the generate route accepts. */
    const MAX_GENERATE_CHARS = 60000;

    /** @var string[] Rules the standard could not state on the last request, if any. */
    protected static $lastdropped = [];

    /** @var int Fewest characters of source content the populate route accepts. */
    const MIN_POPULATE_CHARS = 20;

    /** @var int Most characters of source content the suggest route accepts. */
    const MAX_SUGGEST_CHARS = 15000;

    /** @var int Most entries the suggest route accepts in its context object. */
    const MAX_CONTEXT_KEYS = 20;

    /** @var int Most characters in any one context value. */
    const MAX_CONTEXT_VALUE = 3000;

    /** @var int Most characters of narration text the speech route accepts. */
    const MAX_SPEECH_CHARS = 4500;

    /** @var array Metadata from the last successful call. */
    protected $lastmeta = [];

    /** @var array|null Cached resolved credentials. */
    protected $creds = null;

    /**
     * Resolve credentials once per instance.
     *
     * @return array
     */
    protected function creds(): array {
        if ($this->creds === null) {
            $this->creds = credentials::resolve();
        }
        return $this->creds;
    }

    /**
     * The configured API host, without a trailing slash.
     *
     * @return string
     */
    protected function host(): string {
        return self::site_host();
    }

    /**
     * The configured service host, validated, with no trailing slash.
     *
     * Static because the pages a teacher is pointed at - the documentation, the published
     * prices, the voice samples - live on the same host as the API and are needed where
     * there is no provider instance to hand.
     *
     * @return string
     */
    public static function site_host(): string {
        $host = trim((string)get_config('mod_aibranchedscenario', 'apihost'));
        if ($host === '') {
            $host = self::DEFAULT_HOST;
        }
        $host = rtrim($host, '/');
        if (!preg_match('#^https://[a-z0-9.\-]+(:\d+)?$#i', $host)) {
            $host = self::DEFAULT_HOST;
        }
        return $host;
    }

    /**
     * A link to one of the service's public pages.
     *
     * @param string $path Path beginning with a slash.
     * @return string
     */
    public static function public_link(string $path): string {
        return self::site_host() . '/' . ltrim($path, '/');
    }

    /**
     * How many times one piece of work is asked for before giving up.
     */
    protected const RETRY_ATTEMPTS = 4;

    /**
     * First backoff, in seconds. Doubles each attempt.
     */
    protected const RETRY_BASE_WAIT = 2;

    /**
     * The longest this will ever wait between attempts, in seconds.
     */
    protected const RETRY_MAX_WAIT = 30;

    /**
     * Seconds the service asked us to wait, read from its last answer.
     *
     * @var int
     */
    protected int $retryafter = 0;

    /**
     * Read Retry-After from a 429, whether the service sends it as a header or in the body.
     *
     * @param mixed $response Raw response.
     * @param mixed $decoded Decoded body, where it was JSON.
     * @return int Seconds, or 0 when the service named none.
     */
    protected static function retry_after_seconds($response, $decoded): int {
        if (is_array($decoded)) {
            foreach (['retryAfter', 'retry_after', 'retryAfterSeconds'] as $key) {
                if (isset($decoded[$key]) && is_numeric($decoded[$key])) {
                    return max(0, (int)$decoded[$key]);
                }
            }
        }
        if (is_string($response) && preg_match('/retry-after:\s*(\d+)/i', $response, $m)) {
            return max(0, (int)$m[1]);
        }
        return 0;
    }

    /**
     * Request timeout in seconds.
     *
     * @return int
     */
    protected function timeout(): int {
        $value = (int)get_config('mod_aibranchedscenario', 'requesttimeout');
        return max(15, min(600, $value ?: 180));
    }

    /**
     * Whether the provider has usable credentials.
     *
     * @return bool
     */
    public function is_configured(): bool {
        return credentials::are_configured() || byok::any();
    }

    /**
     * Human readable provider name for the settings page and logs.
     *
     * @return string
     */
    public function get_name(): string {
        return 'LMS Labs';
    }

    /**
     * Non-secret metadata about the most recent call.
     *
     * @return array Keys: model, provider, durationms, creditsused, creditsremaining, unlimited.
     */
    public function get_last_meta(): array {
        $meta = $this->lastmeta;
        // Rules the standard could not fit travel with the job that they affected, so the
        // record of what a scenario was asked to be is complete. Stored, not displayed: a
        // teacher cannot act on it, and a site owner reading the job record can.
        //
        // Joined into a string rather than left as a list: sanitise_meta() keeps only
        // scalars and nulls anything else, so a list here would have been stored as null -
        // which is the same silent loss, one layer further down.
        if (self::$lastdropped) {
            $meta['standardnotstated'] = implode(', ', array_values(self::$lastdropped));
        }
        return $meta;
    }

    /** @var array The most recent request and response, redacted, for diagnostics. */
    protected $lastexchange = [];

    /** @var string The authoring run every request in this process belongs to, or empty. */
    protected $bundleid = '';

    /** @var string What that run ordered - one of PACKAGES - or empty. */
    protected $package = '';

    /** The orders a bundle can be. The service holds the price of each; the plugin never sends one. */
    const PACKAGES = ['text', 'text_images', 'text_narration', 'text_images_narration'];

    /** Routes that may ever carry a bundle id. Populate and suggest are charged on their own. */
    const BUNDLE_ROUTES = ['generate', 'image', 'speech'];

    /**
     * The most recent exchange with the service, safe to store and display.
     *
     * The credentials are replaced with their shape rather than their value, and long
     * text is truncated, so this can be written to the job record and shown to an
     * administrator without leaking either the API key or learner content.
     *
     * @return array
     */
    public function get_last_exchange(): array {
        return $this->lastexchange;
    }

    /**
     * Replace credentials with a description of their shape, and shorten long values.
     *
     * The shape matters because the service validates the key's format before it
     * authenticates, so "68 characters, aigr_ prefix" is exactly the fact needed to
     * tell a malformed key from a rejected payload. The value itself never is.
     *
     * @param array $payload Request payload.
     * @return array Safe to store.
     */
    protected static function redact(array $payload): array {
        $out = [];
        foreach ($payload as $key => $value) {
            if ($key === 'apiKey') {
                $out[$key] = is_string($value)
                    ? '[' . \core_text::strlen($value) . ' chars, prefix ' . \core_text::substr($value, 0, 5) . ']'
                    : '[not a string]';
                continue;
            }
            if (is_string($value)) {
                $out[$key] = \core_text::strlen($value) > 120
                    ? '[' . \core_text::strlen($value) . ' chars] ' . \core_text::substr($value, 0, 120)
                    : $value;
            } else if (is_array($value)) {
                $out[$key] = '[array of ' . count($value) . ']';
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Build the credential envelope sent with every request.
     *
     * The LMS Labs routes validate their bodies with a strict schema, so any key the
     * schema does not name causes the whole request to be rejected before it is even
     * authenticated. Only siteId and apiKey belong in the body; the request
     * identifier travels in the X-Request-Id header, where it is not schema checked.
     *
     * @return array
     */
    protected function envelope(): array {
        $creds = $this->creds();
        return [
            'siteId' => $creds['siteid'],
            'apiKey' => $creds['apikey'],
        ];
    }

    /**
     * Generate an idempotency handle for one logical operation.
     *
     * @param string $operation Operation name.
     * @param string $fingerprint Stable fingerprint of the request payload.
     * @return string
     */
    public static function request_id(string $operation, string $fingerprint): string {
        return $operation . '_' . sha1($operation . '|' . $fingerprint);
    }

    /**
     * Name the authoring run the following requests belong to.
     *
     * One run of one scenario - its generation and every picture and clip made for the
     * definition it produced - is one package on the service's ledger. The id is what lets
     * the service group them.
     *
     * @param string $bundleid A bundle id from generator::bundle_id(), or empty for none.
     * @param string $package What the run ordered, one of PACKAGES. Never a price.
     * @return void
     */
    public function set_bundle(string $bundleid, string $package = ''): void {
        $this->bundleid = preg_match('/^bundle_[0-9a-f]{40}$/', $bundleid) ? $bundleid : '';
        $this->package = ($this->bundleid !== '' && in_array($package, self::PACKAGES, true)) ? $package : '';
    }

    /**
     * Whether package charging is on: every bundle route advertised, all at once.
     *
     * A run is either wholly bundled or wholly not. Half - a generation charged per request
     * and its pictures then sent as a bundle - is how one run could be charged twice.
     *
     * @return bool
     */
    public static function bundle_mode(): bool {
        // A run partly on the site's own AI is never a bundle: the package price covers the whole run, and the
        // first credit request would otherwise be charged for work the site's own AI does.
        if (byok::any()) {
            return false;
        }
        foreach (self::BUNDLE_ROUTES as $route) {
            if (!self::bundle_accepted($route)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Make sure what the service accepts has been asked recently, before a run decides.
     *
     * @return void
     */
    public function ensure_capabilities(): void {
        $this->refresh_capabilities();
    }

    /**
     * Whether the service has said this route accepts a bundle id.
     *
     * @param string $route Route name: generate, image or speech.
     * @return bool
     */
    public static function bundle_accepted(string $route): bool {
        if (!in_array($route, self::BUNDLE_ROUTES, true)) {
            return false;
        }
        $routes = json_decode((string)get_config('mod_aibranchedscenario', 'bundleroutes'), true);
        return is_array($routes) && !empty($routes[$route]);
    }

    /**
     * Perform an authenticated POST and return the decoded envelope.
     *
     * @param string $path Route path below the host.
     * @param array $payload Request payload merged into the credential envelope.
     * @param string $requestid Idempotency handle.
     * @return array Decoded response.
     * @throws generation_exception
     */
    /**
     * One request, retried while the service says "not now".
     *
     * A scenario of the usual size is ninety-odd requests, fired one after another as fast
     * as they will go. The service rate-limits some of them, and until now a 429 or a
     * timeout ended that piece for good: the run finished 28 pictures of 30, the two that
     * were refused were never asked for again, and because publishing is gated on the
     * media being complete the teacher was blocked for ever on a page that said the work
     * was "usually finished within a few minutes".
     *
     * Only the transient answers are retried - rate limits, timeouts and the service's own
     * 5xx. A refusal that will not change on a second asking (no credentials, no credit, a
     * tariff mismatch, a malformed request) is raised immediately, because repeating it
     * wastes the teacher's time and the service's.
     *
     * The request id is deliberately NOT regenerated between attempts: the service matches
     * a repeated handle against the body it already saw, so a retry after a timeout cannot
     * produce - or charge for - a second picture.
     *
     * @param string $path Route.
     * @param array $payload Request body.
     * @param string $requestid Stable handle for this piece of work.
     * @return array Decoded response.
     */
    protected function call(string $path, array $payload, string $requestid): array {
        $transient = ['error:serviceratelimited', 'error:servicetimeout', 'error:serviceunavailable'];
        $attempts = max(1, (int)get_config('mod_aibranchedscenario', 'mediaretries') ?: self::RETRY_ATTEMPTS);

        for ($attempt = 1;; $attempt++) {
            try {
                return $this->attempt($path, $payload, $requestid);
            } catch (generation_exception $e) {
                if ($attempt >= $attempts || !in_array($e->errorcode, $transient, true)) {
                    throw $e;
                }
                // Backing off rather than hammering: the service said it was busy, and
                // asking again immediately is what made it busy. Doubling, with a cap, and
                // honouring Retry-After when the service names one.
                $wait = $this->retryafter > 0
                    ? min($this->retryafter, self::RETRY_MAX_WAIT)
                    : min(self::RETRY_BASE_WAIT * (2 ** ($attempt - 1)), self::RETRY_MAX_WAIT);
                $this->retryafter = 0;
                mtrace('LMS Labs ' . basename($path) . ': ' . $e->errorcode
                    . ', retrying in ' . $wait . 's (attempt ' . $attempt . ' of ' . $attempts . ')');
                sleep($wait);
            }
        }
    }

    /**
     * One attempt at one request.
     *
     * @param string $path Route.
     * @param array $payload Request body.
     * @param string $requestid Stable handle.
     * @return array Decoded response.
     */
    protected function attempt(string $path, array $payload, string $requestid): array {
        if (byok::handles($path)) {
            return $this->own_ai($path, $payload);
        }
        if (!credentials::are_configured()) {
            throw new generation_exception('error:nocredentials');
        }

        $creds = $this->creds();
        // The bundle id rides in the envelope beside the credentials, and only on a route
        // the service has said accepts it. The route schema refuses unknown keys whole,
        // before authentication, so sending it early would fail every request on every site.
        $route = basename($path);
        if ($this->bundleid !== '' && self::bundle_accepted($route)) {
            // The order travels with the id on every request, so the FIRST request of a run -
            // which for an imported scenario is a picture or a clip - already declares the
            // whole order, including the media still to come. That is what lets the service
            // debit once, up front, at the right one of the four prices.
            $payload = ['bundleId' => $this->bundleid]
                + ($this->package !== '' ? ['selectedPackage' => $this->package] : [])
                + $payload;
        }
        $body = json_encode(
            array_merge($this->envelope(), $payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($body === false) {
            throw new generation_exception('error:requestencode');
        }

        // Keep a redacted copy of what was actually sent. When the service rejects a
        // request it says only that the request was invalid, naming no field, so
        // without this the only way to find out what went over the wire is to guess.
        $this->lastexchange = [
            'route'   => $path,
            'request' => self::redact(json_decode($body, true) ?: []),
        ];

        $started = microtime(true);
        $curl = self::make_curl();
        $curl->setHeader([
            'Content-Type: application/json',
            'Accept: application/json',
            'X-API-Key: ' . $creds['apikey'],
            'X-Request-Id: ' . $requestid,
        ]);
        $response = $curl->post($this->host() . $path, $body, [
            'CURLOPT_TIMEOUT'        => $this->timeout(),
            'CURLOPT_CONNECTTIMEOUT' => 20,
            'CURLOPT_FOLLOWLOCATION' => 0,
        ]);
        $durationms = (int)round((microtime(true) - $started) * 1000);

        if ($curl->get_errno()) {
            throw new generation_exception('error:servicetimeout');
        }

        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);
        $decoded = json_decode((string)$response, true);

        $this->lastexchange['status'] = $status;
        $this->lastexchange['durationms'] = $durationms;
        // Only the envelope of the response is kept. Generated narrative is stored as
        // the scenario itself; repeating it here would duplicate learner-facing content
        // into a diagnostic column for no benefit.
        $this->lastexchange['response'] = is_array($decoded)
            ? array_intersect_key($decoded, array_flip([
                'ok', 'success', 'error', 'message', 'creditsUsed', 'creditsRemaining', 'isUnlimited',
            ]))
            : ['raw' => \core_text::substr((string)$response, 0, 300)];

        if ($status === 401 || $status === 403) {
            throw new generation_exception('error:serviceunauthorised');
        }
        if ($status === 402 || (is_array($decoded) && ($decoded['error'] ?? '') === 'INSUFFICIENT_CREDITS')) {
            throw new generation_exception('error:insufficientcredits');
        }
        if ($status === 429) {
            // The service often names how long to wait. Guessing when it has told us is
            // how a backoff ends up either too eager or far too slow.
            $this->retryafter = self::retry_after_seconds($response, $decoded);
            throw new generation_exception('error:serviceratelimited');
        }
        // The service's own failures are worth asking again about; the request was fine.
        if ($status >= 500 && $status <= 599) {
            throw new generation_exception('error:serviceunavailable');
        }
        $code = is_array($decoded) ? (string)($decoded['error'] ?? '') : '';

        // NOT EVERY 409 IS A REPLAY.
        //
        // The service answers a handle it has seen before, carrying a different body, with
        // 409 IDEMPOTENCY_CONFLICT. It neither generates nor charges, and a teacher should
        // be told to generate again rather than shown a conflict they had no part in.
        //
        // It answers 409 TARIFF_MISMATCH as well, and that is a completely different
        // sentence: the price this plugin quoted and the price the service charges do not
        // agree, which is a configuration fault between two systems and not something
        // pressing the button again will ever fix. Reading both as "try again" would have
        // sent every teacher on the site around the same loop forever.
        //
        // Branching on the CODE rather than on the status is the service's own instruction,
        // and it is what makes the two separable at all.
        if ($code === 'TARIFF_MISMATCH') {
            throw new generation_exception('error:tariffmismatch');
        }
        if ($status === 409 || $code === 'IDEMPOTENCY_CONFLICT') {
            throw new generation_exception('error:generationconflict');
        }
        if (!is_array($decoded)) {
            throw new generation_exception('error:serviceunreadable');
        }

        // A FAILURE IS NOT A REFUND UNLESS THE SERVICE SAYS SO.
        //
        // Every failure used to come back as error:servicefailed, and the daily allowance
        // excludes that prefix on the reasoning that the service refunds what it could not
        // deliver. That reasoning holds for an ordinary failure and does not hold for these
        // two: CREDIT_REFUND_FAILED says the debit stands and somebody has to put it right
        // by hand, and CREDIT_DEBIT_UNCERTAIN says nobody knows yet. Treating either as
        // refunded spends a teacher's credits and then hands them the allowance back as
        // though nothing had happened, which is the one direction of this error that costs
        // real money and cannot be noticed from the screen.
        //
        // A separate code, deliberately NOT under the servicefailed prefix, so the
        // allowance counts it. Uncertainty is preserved rather than resolved in our favour.
        if ($code === 'CREDIT_REFUND_FAILED' || $code === 'CREDIT_DEBIT_UNCERTAIN') {
            throw new generation_exception('error:servicecharged', self::failure_detail($decoded, $status));
        }
        if ($status < 200 || $status >= 300 || empty($decoded['ok'])) {
            throw new generation_exception('error:servicefailed', self::failure_detail($decoded, $status));
        }

        $this->lastmeta = [
            'model'            => isset($decoded['model']) && is_string($decoded['model'])
                ? clean_param($decoded['model'], PARAM_TEXT) : '',
            'provider'         => 'lmslabs',
            'durationms'       => $durationms,
            'creditsused'      => (int)($decoded['creditsUsed'] ?? 0),
            // The remaining balance is null on an unlimited plan, and isUnlimited is
            // the authoritative flag for that case.
            'creditsremaining' => isset($decoded['creditsRemaining']) && $decoded['creditsRemaining'] !== null
                ? (int)$decoded['creditsRemaining'] : 0,
            'unlimited'        => !empty($decoded['isUnlimited']),
            // WHAT THE SERVICE SAYS ABOUT WHAT IT WROTE.
            //
            // The response's data block is the scenario; this sits beside it and says how
            // many of the decisions branch and whether the service had to repair the graph
            // to get there. Only the scenario was ever read, so this would have been
            // discarded. Two integers and a flag: no prose, nothing that can carry content.
            'branchingdecisions' => isset($decoded['quality']['branchingDecisions'])
                ? max(0, (int)$decoded['quality']['branchingDecisions']) : null,
            'branchingrepaired'  => isset($decoded['quality']['repaired'])
                ? !empty($decoded['quality']['repaired']) : null,
        ];

        // Client Portal (when installed) bills the client for what the service says it charged.
        if ($this->lastmeta['creditsused'] > 0 && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
            global $USER;
            \local_clientportal\api::record_lmslabs_call(
                (int)$USER->id,
                (int)\context_system::instance()->id,
                'mod_aibranchedscenario',
                $decoded,
                0,
                'Branched scenario'
            );
        }

        if (!isset($decoded['data']) || !is_array($decoded['data'])) {
            throw new generation_exception('error:serviceunreadable');
        }
        return $decoded['data'];
    }

    /**
     * Answer a route on the site's own AI (Bring your own AI) instead of the LMS Labs service.
     *
     * Same request body, same data block back, so everything after this is unchanged. No LMS Labs
     * credentials are needed and no credits are used; nothing is recorded in Client Portal.
     *
     * @param string $path Route.
     * @param array $payload Request body.
     * @return array The data block.
     */
    protected function own_ai(string $path, array $payload): array {
        $this->lastexchange = ['route' => $path, 'request' => self::redact($payload)];
        $started = microtime(true);
        $result = byok::call($path, $payload);
        $durationms = (int)round((microtime(true) - $started) * 1000);
        $this->lastexchange += ['status' => 200, 'durationms' => $durationms, 'response' => ['ok' => true, 'byok' => true]];
        $this->lastmeta = [
            'model'              => '',
            'provider'           => 'byok',
            'durationms'         => $durationms,
            'creditsused'        => 0,
            'creditsremaining'   => 0,
            'unlimited'          => false,
            'branchingdecisions' => isset($result['quality']['branchingDecisions'])
                ? max(0, (int)$result['quality']['branchingDecisions']) : null,
            'branchingrepaired'  => isset($result['quality']['repaired']) ? !empty($result['quality']['repaired']) : null,
        ];
        return $result['data'];
    }

    /**
     * Turn a refused response into one safe line naming what the service objected to.
     *
     * The routes answer a rejected request with a code, a readable message, and - since
     * the field-level detail was added - an `issues` array of `{field, code, message}`.
     * The fields are what a site owner actually needs: "INVALID_REQUEST" alone sent us
     * guessing for two days.
     *
     * Only the field paths and issue codes are used, never the messages and never any
     * submitted value. The service states that it echoes neither, but this is the seam
     * where a teacher's screen meets a remote system, so the guarantee is enforced here
     * rather than relied upon: both are reduced to a strict character set, capped, and
     * joined into a single line. When no issues are present the readable message is
     * used as before.
     *
     * @param array $decoded Decoded response body.
     * @param int $status HTTP status.
     * @return string One line, safe to store and to show.
     */
    protected static function failure_detail(array $decoded, int $status): string {
        $code = isset($decoded['error']) && is_string($decoded['error'])
            ? clean_param($decoded['error'], PARAM_ALPHANUMEXT) : (string)$status;

        $fields = [];
        foreach ((array)($decoded['issues'] ?? []) as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $field = trim((string)($issue['field'] ?? ''));
            if ($field === '' || !preg_match('/^[A-Za-z0-9_.\[\]]{1,80}$/', $field)) {
                continue;
            }
            $reason = trim((string)($issue['code'] ?? ''));
            $fields[] = preg_match('/^[a-z_]{1,40}$/', $reason)
                ? $field . ' (' . $reason . ')' : $field;
            if (count($fields) >= 6) {
                break;
            }
        }
        if ($fields) {
            return \core_text::substr($code . ': ' . implode(', ', $fields), 0, 200);
        }

        if (isset($decoded['message']) && is_string($decoded['message'])) {
            $message = trim(preg_replace('/\s+/u', ' ', clean_param($decoded['message'], PARAM_TEXT)));
            if ($message !== '') {
                return \core_text::substr($code . ': ' . $message, 0, 200);
            }
        }

        return $code;
    }

    /**
     * Connection and balance status for the settings page.
     *
     * @return array Keys: connected, credits, unlimited, siteid, source, component, message, buyurl.
     */
    public function get_status(): array {
        $creds = $this->creds();
        $blank = [
            'connected' => false,
            'credits'   => 0,
            'unlimited' => false,
            'siteid'    => $creds['siteid'],
            'source'    => $creds['source'],
            'component' => $creds['component'],
            'message'   => '',
            'buyurl'    => '',
        ];
        if (!credentials::are_configured()) {
            if (byok::any()) {
                return ['connected' => true, 'byok' => true, 'standardlimit' => self::standard_budget('generate'),
                    'message' => get_string('status:byok', 'mod_aibranchedscenario')] + $blank;
            }
            $blank['message'] = get_string('status:nocredentials', 'mod_aibranchedscenario');
            return $blank;
        }

        $curl = self::make_curl();
        $curl->setHeader([
            'Accept: application/json',
            'X-API-Key: ' . $creds['apikey'],
        ]);
        $url = $this->host() . '/api/credits?siteId=' . rawurlencode($creds['siteid']);
        $response = $curl->get($url, [], [
            'CURLOPT_TIMEOUT'        => 20,
            'CURLOPT_CONNECTTIMEOUT' => 10,
            'CURLOPT_FOLLOWLOCATION' => 0,
        ]);

        if ($curl->get_errno()) {
            $blank['message'] = get_string('status:unreachable', 'mod_aibranchedscenario');
            return $blank;
        }
        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);
        $decoded = json_decode((string)$response, true);

        if ($status === 401 || $status === 403) {
            $blank['message'] = get_string('status:unauthorised', 'mod_aibranchedscenario');
            return $blank;
        }
        if (!is_array($decoded) || $status < 200 || $status >= 300) {
            $blank['message'] = get_string('status:unexpected', 'mod_aibranchedscenario');
            return $blank;
        }

        // The creditsRaw and isUnlimited fields are authoritative; the display value is not.
        $unlimited = !empty($decoded['isUnlimited']);
        $raw = array_key_exists('creditsRaw', $decoded) ? (int)$decoded['creditsRaw'] : (int)($decoded['credits'] ?? 0);
        if ($raw === -1) {
            $unlimited = true;
        }
        // What this service will accept, recorded as it answers rather than asked for
        // again later. A plugin that sends a field the route does not know is refused with
        // 400 INVALID_REQUEST before it is even authenticated, so the standard travels only
        // where the service says it is welcome.
        self::remember_capabilities($decoded);

        return [
            'connected' => true,
            'byok'      => byok::any(),
            'standardlimit' => self::standard_budget('generate'),
            'credits'   => $unlimited ? 0 : max(0, $raw),
            'unlimited' => $unlimited,
            'siteid'    => isset($decoded['siteId']) && is_string($decoded['siteId'])
                ? clean_param($decoded['siteId'], PARAM_TEXT) : $creds['siteid'],
            'source'    => $creds['source'],
            'component' => $creds['component'],
            'message'   => '',
            'buyurl'    => isset($decoded['buyUrl']) && is_string($decoded['buyUrl'])
                ? clean_param($decoded['buyUrl'], PARAM_URL) : '',
        ];
    }

    /**
     * Fill the authoring wizard from a free-text brief and optional source content.
     *
     * @param array $request Keys: brief, sourcecontent, language.
     * @return array Wizard field values, unvalidated.
     */
    public function populate(array $request): array {
        $source = trim((string)($request['sourcecontent'] ?? ''));
        if (\core_text::strlen($source) < self::MIN_POPULATE_CHARS) {
            throw new generation_exception('error:sourcetooshort', self::MIN_POPULATE_CHARS);
        }

        // Sending what the teacher has already written stops the service overwriting
        // considered answers with generic ones. The route caps that at 30 keys of 5000
        // characters, so only the short scalar fields go.
        $payload = ['sourceContent' => \core_text::substr($source, 0, self::MAX_GENERATE_CHARS)];
        $current = self::current_values($request);
        if ($current) {
            $payload['currentValues'] = $current;
        }

        // Filling the wizard from pasted content carried no guidance at all - only the source
        // and whatever the teacher had already typed - and the fields it fills are the first
        // thing anyone sees of the product. It gets the same standard as everything else,
        // but only where this route has said so itself: the shared character limit is not
        // evidence that populate takes the field, and a field the route does not know fails
        // the request outright.
        $this->refresh_capabilities();
        $budget = self::standard_budget('populate');
        if ($budget > 0) {
            $standard = content_standard::full_text($budget);
            if ($standard !== '') {
                $payload['contentStandard'] = $standard;
            }
        }

        $requestid = self::request_id(self::OP_POPULATE, json_encode($payload));
        $data = $this->call(self::ROUTE_PREFIX . '/populate', $payload, $requestid);
        return scenario_mapper::fields_from_wire(is_array($data) ? $data : []);
    }

    /**
     * Reduce the wizard's current values to the short scalar subset the route accepts.
     *
     * @param array $request Wizard values.
     * @return array At most 30 keys, each a string of at most 5000 characters.
     */
    protected static function current_values(array $request): array {
        $out = [];
        $names = [
            'title', 'audience', 'setting', 'participantrole', 'openingsituation',
            'centralproblem', 'tone', 'complexity', 'industry', 'brief',
        ];
        // A picker rendered with a schema default already selected sends that default
        // with every request. Passing it on as a current value told the service the
        // teacher had chosen a training room in a neutral tone, whatever the source
        // content was about, and the service reasonably wrote to it.
        $blank = source_normaliser::blank();
        foreach ($names as $name) {
            $value = $request[$name] ?? '';
            if (!is_scalar($value) || trim((string)$value) === '') {
                continue;
            }
            if (array_key_exists($name, $blank) && $value === $blank[$name]) {
                continue;
            }
            $out[$name] = \core_text::substr(trim((string)$value), 0, 5000);
        }

        // Choosing "other" is not an answer. Where the teacher said what they meant,
        // what they said is what goes to the service in place of the option key.
        foreach (['industry', 'setting'] as $name) {
            $detail = trim((string)($request[$name . 'other'] ?? ''));
            if (($out[$name] ?? '') === 'other' && $detail !== '') {
                $out[$name] = \core_text::substr($detail, 0, 500);
            }
        }

        return $out;
    }

    /**
     * Suggest a value for one wizard field given the rest of the wizard context.
     *
     * @param string $field Field name being suggested.
     * @param array $context Current wizard values.
     * @return array Keys: suggestion, values.
     */
    public function suggest(string $field, array $context): array {
        $payload = ['field' => \core_text::substr($field, 0, 100)];

        $current = $context[$field] ?? '';
        if (is_scalar($current) && trim((string)$current) !== '') {
            $payload['currentValue'] = \core_text::substr(trim((string)$current), 0, 5000);
        }

        $source = trim((string)($context['sourcecontent'] ?? ''));
        if ($source !== '') {
            // This route accepts less source content than the others.
            $payload['sourceContent'] = \core_text::substr($source, 0, self::MAX_SUGGEST_CHARS);
        }

        // The route accepts at most twenty entries in `context`, each a string of at
        // most three thousand characters, and rejects the whole request otherwise. Room
        // is reserved here for the three the plugin adds below, so the wizard's own
        // values can never crowd them out or push the object over the limit.
        $rest = self::current_values($context);
        unset($rest[$field]);
        $rest = array_map(function ($value) {
            return \core_text::substr($value, 0, self::MAX_CONTEXT_VALUE);
        }, array_slice($rest, 0, self::MAX_CONTEXT_KEYS - 3, true));

        // The route is told the name of the field and nothing about what the field is
        // for, which is why a request for an opening situation came back as a summary of
        // the source. The specification travels in the context record, whose keys are
        // already free-form, so this needs nothing new from the service.
        $brief = field_brief::for_field($field);
        if ($brief !== '') {
            $rest['whatThisFieldNeeds'] = $brief;
            $rest['howToAnswer'] = field_brief::common();
        }

        // Asking for a second person without saying who the first one is gets the first
        // one again. Names and roles only: an appearance is of no use in deciding who is
        // missing from the scene, and this payload has a ceiling.
        $already = [];
        foreach ((array)($context['characters'] ?? []) as $character) {
            $name = trim((string)($character['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $role = trim((string)($character['role'] ?? ''));
            $already[] = $role === '' ? $name : $name . ' (' . $role . ')';
        }
        if ($already) {
            $rest['peopleAlreadyInTheScenario'] = \core_text::substr(
                implode('; ', array_slice($already, 0, 4)),
                0,
                self::MAX_CONTEXT_VALUE
            );
        }

        if ($rest) {
            $payload['context'] = $rest;
        }

        $requestid = self::request_id(self::OP_SUGGEST, json_encode($payload));
        $data = $this->call(self::ROUTE_PREFIX . '/suggest', $payload, $requestid);
        // The route answers a picker with option keys in `values` and a text field with
        // `suggestion`. This returned an empty list whatever came back, so a suggestion
        // for a picker was thrown away and the teacher saw nothing happen.
        $values = [];
        foreach ((array)($data['values'] ?? []) as $value) {
            if (is_scalar($value) && (string)$value !== '') {
                $values[] = \core_text::substr((string)$value, 0, 100);
            }
        }

        return [
            'suggestion' => is_string($data['suggestion'] ?? null) ? $data['suggestion'] : '',
            'values'     => array_values(array_unique($values)),
        ];
    }

    /**
     * Build a complete branching scenario.
     *
     * @param array $request Normalised wizard inputs plus language and contract version.
     * @return array Keys: scenario, meta.
     */
    public function generate_scenario(array $request): array {
        // A retry replays the body stored with the job rather than rebuilding it, because
        // the service matches a repeated handle against the body it saw first and an
        // upgraded plugin would otherwise build a different one under the same handle.
        $payload = is_array($request['replaypayload'] ?? null) && $request['replaypayload'] !== []
            ? $request['replaypayload']
            : $this->generate_payload($request);
        // The handle is the job, not the words.
        //
        // It used to be a hash of the payload, which is stable for the wrong reason: two
        // deliberate presses of Generate on unchanged wizard inputs produce byte-identical
        // payloads, so they produced the same handle. Now that the service reuses a saved
        // result rather than charging twice for a repeated handle, that teacher would be
        // handed the scenario they had just rejected, with nothing on screen to say so.
        //
        // One logical generation has exactly one job row - queue_scenario() refuses to open
        // a second while one is queued or running for the activity - and a retried adhoc
        // task re-runs against that same row. So the job id is stable across every retry of
        // one generation and different for every new one, which is the distinction the
        // service is actually trying to draw. Falls back to the payload hash when no job is
        // in play, so a caller without one still sends a well-formed handle.
        $jobid = (int)($request['idempotencykey'] ?? 0);
        $requestid = $jobid > 0
            ? self::request_id(self::OP_SCENARIO, 'job' . $jobid)
            : self::request_id(self::OP_SCENARIO, json_encode($payload));
        $data = $this->call(self::ROUTE_PREFIX . '/generate', $payload, $requestid);
        if (!is_array($data)) {
            throw new generation_exception('error:servicenoscenario');
        }

        return [
            'scenario' => scenario_mapper::from_wire($data),
            'meta'     => $this->lastmeta,
        ];
    }

    /**
     * Build the body of a generate request.
     *
     * Kept separate from the call so that the shape and the limits can be exercised
     * without a network round trip. Every value is cut to the ceiling the service's
     * schema sets for it: the schema is strict and length checked, so one oversized
     * value rejects the whole request with a generic error that names no field.
     *
     * @param array $request Normalised wizard inputs.
     * @return array Request body, carrying only keys the schema names.
     * @throws generation_exception When there is too little source content to send.
     */
    public function generate_payload(array $request): array {
        $source = trim((string)($request['sourcecontent'] ?? ''));
        if (\core_text::strlen($source) < self::MIN_GENERATE_CHARS) {
            throw new generation_exception('error:sourcetooshort', self::MIN_GENERATE_CHARS);
        }

        // Every other ceiling is enforced here, at the boundary that knows the route's
        // limits, and this one was not: it was left to the caller's own clamp. A
        // request one character over is rejected whole, naming no field.
        $payload = ['sourceContent' => \core_text::substr($source, 0, self::MAX_GENERATE_CHARS)];

        // As for the other routes, a setting of "other" is replaced by what the teacher
        // typed, so the generator is told a place rather than the word "other".
        $setting = (string)($request['setting'] ?? '');
        $settingother = trim((string)($request['settingother'] ?? ''));
        if ($setting === 'other' && $settingother !== '') {
            $setting = $settingother;
        }

        $optional = [
            'title'      => [$request['title'] ?? '', 300],
            'audience'   => [$request['audience'] ?? '', 500],
            'role'       => [$request['participantrole'] ?? '', 1000],
            'setting'    => [$setting, 300],
            'language'   => [$request['language'] ?? '', 20],
            'tone'       => [$request['tone'] ?? '', 40],
            'complexity' => [$request['complexity'] ?? '', 40],
        ];
        foreach ($optional as $name => $spec) {
            [$value, $max] = $spec;
            if (is_scalar($value) && trim((string)$value) !== '') {
                $payload[$name] = \core_text::substr(trim((string)$value), 0, $max);
            }
        }

        // The fixed length, always, whatever the request happens to carry. It used to be
        // sent only when it fell inside three-to-eight, so a request that omitted it got a
        // scenario of whatever length the service chose - and the validator now refuses
        // any length but this one.
        $payload['decisions'] = schema::DECISIONS;
        // One node per decision, plus the beats between them and three outcomes.
        $payload['maxNodes'] = max(3, min(schema::MAX_NODES, (schema::DECISIONS * 2) + 3));
        // NO choicesPerDecision KEY. It was added here for one run and the route-schema
        // check refused it: the service rejects a request carrying any key its schema does
        // not name, whole. So a well-meant "ask for three options" would have broken every
        // generation - the same fault as the required outcomenote, committed while fixing
        // the required outcomenote, and caught only because a check for it already existed.
        //
        // The option count is asked for in the PROMPT, which is ours, and handled on the
        // way back in: four is trimmed to three, two is refused. Until the route schema
        // names a field for it, that is the whole of what this plugin can do about it.

        $objectives = [];
        foreach ((array)($request['principles'] ?? []) as $principle) {
            $title = is_array($principle) ? ($principle['title'] ?? '') : $principle;
            if (is_scalar($title) && trim((string)$title) !== '') {
                $objectives[] = \core_text::substr(trim((string)$title), 0, 500);
            }
        }
        if ($objectives) {
            $payload['learningObjectives'] = array_slice($objectives, 0, 12);
        }

        // Every character object must carry both name and role as strings. An empty
        // role is accepted; an absent one, a null or a non-string is not, and rejects
        // the whole request naming no field. So a character the teacher named but gave
        // no job to is still sent - the name alone is worth something to the generator,
        // and dropping it would quietly lose a person they asked for.
        $characters = [];
        foreach ((array)($request['characters'] ?? []) as $character) {
            if (!is_array($character)) {
                continue;
            }
            $name = trim((string)($character['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $characters[] = [
                'name' => \core_text::substr($name, 0, 120),
                'role' => \core_text::substr(trim((string)($character['role'] ?? '')), 0, 200),
            ];
        }
        if ($characters) {
            $payload['characters'] = array_slice($characters, 0, 6);
        }

        $instructions = self::instructions($request);
        if ($instructions !== '') {
            $payload['instructions'] = $instructions;
        }

        // The standard travels in its own field where the service has said it accepts one,
        // and nowhere else. A field the route does not know is refused with 400
        // INVALID_REQUEST before the request is even authenticated, so an unverified guess
        // here would fail every generation on the site rather than degrade quietly.
        $this->refresh_capabilities();
        $budget = self::standard_budget('generate');
        if ($budget > 0) {
            $standard = content_standard::full_text($budget);
            if ($standard !== '') {
                $payload['contentStandard'] = $standard;
            }
        }

        return $payload;
    }

    /**
     * Assemble the free-text steer sent as the instructions field.
     *
     * The route caps this at 2000 characters, so the wizard's narrative inputs are
     * folded into one brief rather than each being given a field of its own.
     *
     * @param array $request Wizard values.
     * @return string
     */
    protected static function instructions(array $request): string {
        // The standard and the teacher's own words share one 2000-character field, so the
        // standard is given what is left once the teacher has their floor. Rules are dropped
        // from the bottom of the priority list, never from the middle of a sentence.
        $parts = [];
        $prefixes = [
            'brief'            => '',
            'centralproblem'   => 'The central problem is',
            'openingsituation' => 'The scenario opens with',
        ];
        foreach ($prefixes as $name => $prefix) {
            $value = trim((string)($request[$name] ?? ''));
            if ($value !== '') {
                $parts[] = trim($prefix . ' ' . $value);
            }
        }
        // These two are pickers, so what is stored is a schema key. They were being sent as
        // the key - "timepressure; conflictingpriorities" - which is not English, is not what
        // the teacher chose from, and reads to a model as a tag rather than as a description
        // of the situation. The words the teacher saw are the words that go.
        foreach (['whyhard' => 'What makes this hard', 'stakes' => 'What is at stake'] as $name => $label) {
            $items = [];
            foreach ((array)($request[$name] ?? []) as $key) {
                $key = trim((string)$key);
                if ($key === '') {
                    continue;
                }
                $stringid = $name . ':' . $key;
                $items[] = get_string_manager()->string_exists($stringid, 'mod_aibranchedscenario')
                    ? \core_text::strtolower(get_string($stringid, 'mod_aibranchedscenario'))
                    : $key;
            }
            if ($items) {
                $parts[] = $label . ': ' . implode('; ', $items);
            }
        }
        if (!empty($request['atmosphere'])) {
            $parts[] = 'Atmosphere: ' . (string)$request['atmosphere'];
        }

        // The cast, in full, in the one field on this route that takes free text.
        //
        // The characters array on the wire carries a name and a role and nothing else, and
        // the teacher has typed three more things into the wizard that the plugin was
        // dropping: how the person behaves under pressure, what they look like, and their
        // gender. The last of those is not a detail - it chooses the voice their spoken line
        // is read in and it is what keeps their face the same from one scene image to the
        // next, so dropping it meant every generated scenario fell back to the narrator and
        // gave the illustrator nothing to hold to.
        //
        // Adding keys to the characters array would be the tidier home for this, but the
        // route validates that array strictly and a rejected request fails the whole
        // generation. This says the same thing in a field that is already free text and
        // already accepted, which is a change that can ship without a contract negotiation.
        $cast = [];
        foreach ((array)($request['characters'] ?? []) as $character) {
            if (!is_array($character)) {
                continue;
            }
            $name = trim((string)($character['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $detail = array_filter([
                trim((string)($character['role'] ?? '')),
                trim((string)($character['trait'] ?? '')),
                trim((string)($character['appearance'] ?? '')),
                trim((string)($character['gender'] ?? '')),
            ], static function ($value) {
                return $value !== '';
            });
            $cast[] = $detail ? $name . ' - ' . implode('; ', $detail) : $name;
        }
        $castline = $cast
            ? 'Cast, each as name - role; behaviour under pressure; appearance; gender. '
                . 'Carry every one of these into the scenario, and give every person you '
                . 'invent the same four: ' . implode(' | ', array_slice($cast, 0, 6))
            : '';
        // The route caps this field at 2000 characters and three things want it: the standard
        // every scenario is written to, who is in it, and what it is about.
        //
        // The first version of this measured the teacher's words first and gave the standard
        // whatever was left, which read as generous and was backwards. A teacher with a full
        // brief took 1500 of the 2000, the standard was squeezed into 500, and nine of the
        // twelve rules fell off the bottom - on exactly the route that had no standard at all
        // until this week. The cast, appended last, was cut off entirely.
        //
        // They are filled in the order they matter. The standard first, in full, because it
        // is what the writing is judged against and it is the same on both routes or the two
        // routes are not the same product. The cast next, because it is compact and it is
        // what decides whose voice a line is read in and whose face is in the picture. The
        // teacher's own prose last, with whatever remains, because it is the one part that
        // degrades gracefully - a shorter brief is still a brief.
        //
        // Where the service takes a field of its own for the standard, none of that applies:
        // the standard goes there in full and this field is the teacher's words and the
        // cast, which is what it was always meant to hold.
        // WHAT COULD NOT BE SAID IS RECORDED, because until now it was not.
        //
        // short_text() takes a by-reference list of the rules it had to drop, and its own
        // docblock says the point of that list is so "the caller can say which rules this
        // request relied on the service's own prompt for rather than stating itself". No
        // caller ever passed the argument. So on the narrow path the standard quietly
        // stated a subset and nothing anywhere recorded which subset - the same shape as
        // every other fault this plugin has had this week: a mechanism that reports into
        // nothing.
        //
        // It matters more now than it did. The standard has grown to nineteen rules and
        // this field holds about twelve of them, so on a site where the service advertises
        // no field of its own, seven rules are not being stated and a site owner had no way
        // to know which.
        $ceiling = 2000;
        $dropped = [];
        $standard = self::standard_budget('generate') > 0
            ? ''
            : content_standard::short_text($ceiling - content_standard::TEACHER_FLOOR, $dropped);
        self::$lastdropped = $dropped;
        $blocks = $standard === '' ? [] : [$standard];
        foreach ([$castline, trim(implode("\n\n", $parts))] as $block) {
            if ($block === '') {
                continue;
            }
            $used = \core_text::strlen(implode("\n\n", $blocks));
            $room = $ceiling - $used - ($blocks ? 2 : 0);
            if ($room <= 0) {
                break;
            }
            $blocks[] = \core_text::substr($block, 0, $room);
        }
        return trim(implode("\n\n", $blocks));
    }

    /**
     * Generate one scene image.
     *
     * @param string $prompt Scene description.
     * @param string $style One of the plugin's image styles.
     * @param string $scenetitle
     * @return array Keys: data, mimetype.
     */
    public function generate_image(string $prompt, string $style, string $scenetitle = ''): array {
        $prompt = trim($prompt);
        if (\core_text::strlen($prompt) < image_prompt::MIN_PROMPT) {
            throw new generation_exception('error:servicenoimage');
        }

        // The aspect ratio field is optional and the route accepts only one value, so
        // it is left out: sending a field that can only ever hold its own default is
        // one more thing to get wrong, and a strict schema rejects the whole request.
        $payload = ['prompt' => \core_text::substr($prompt, 0, image_prompt::MAX_PROMPT)];
        $style = trim($style);
        if ($style !== '') {
            $payload['style'] = \core_text::substr($style, 0, image_prompt::MAX_STYLE);
        }
        $scenetitle = trim($scenetitle);
        if ($scenetitle !== '') {
            $payload['sceneTitle'] = \core_text::substr($scenetitle, 0, image_prompt::MAX_TITLE);
        }

        $requestid = self::request_id(self::OP_IMAGE, json_encode($payload));
        $data = $this->call(self::ROUTE_PREFIX . '/image', $payload, $requestid);
        $image = $this->decode_binary($data, ['image/png', 'image/jpeg', 'image/webp'], 'error:servicenoimage');
        // Which model drew it, and whether the service fell back to a second one. Optional:
        // a service that does not send them yet still returns a usable image. Kept to a
        // short identifier so nothing the service sends can reach a log as free text.
        $model = (string)($data['model'] ?? '');
        $image['model'] = preg_match('/^[A-Za-z0-9._:-]{1,60}$/', $model) ? $model : '';
        $image['fallback'] = !empty($data['fallback']);
        return $image;
    }

    /**
     * Generate one narration clip.
     *
     * @param string $text Text to speak.
     * @param string $voice Voice identifier.
     * @param string $language BCP-47 language code.
     * @return array Keys: data, mimetype.
     */
    public function generate_speech(string $text, string $voice, string $language): array {
        $text = trim($text);
        if ($text === '') {
            throw new generation_exception('error:servicenoaudio');
        }

        // The route validates both of these with a regular expression, and rejects the
        // whole request when either fails, so anything that does not match is dropped
        // in favour of the service's own default rather than sent and refused.
        $payload = ['text' => \core_text::substr($text, 0, self::MAX_SPEECH_CHARS)];
        if (preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language)) {
            $payload['language'] = $language;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9-]{0,49}$/', $voice)) {
            $payload['voice'] = $voice;
        }

        $requestid = self::request_id(self::OP_SPEECH, json_encode($payload));
        $data = $this->call(self::ROUTE_PREFIX . '/speech', $payload, $requestid);
        return $this->decode_binary($data, ['audio/mpeg', 'audio/mp3', 'audio/wav'], 'error:servicenoaudio');
    }

    /**
     * Decode a base64 binary payload and check its declared type.
     *
     * @param array $data Response data block.
     * @param string[] $allowedmimes Acceptable MIME types.
     * @param string $errorkey Language key used when the payload is unusable.
     * @return array Keys: data, mimetype.
     * @throws generation_exception
     */
    protected function decode_binary(array $data, array $allowedmimes, string $errorkey): array {
        $encoded = $data['base64'] ?? '';
        $mimetype = strtolower((string)($data['mimeType'] ?? ''));
        if (!is_string($encoded) || $encoded === '' || !in_array($mimetype, $allowedmimes, true)) {
            throw new generation_exception($errorkey);
        }
        $binary = base64_decode($encoded, true);
        if ($binary === false || strlen($binary) < 128) {
            throw new generation_exception($errorkey);
        }
        $maxbytes = 12 * 1024 * 1024;
        if (strlen($binary) > $maxbytes) {
            throw new generation_exception($errorkey);
        }
        return ['data' => $binary, 'mimetype' => $mimetype];
    }

    /**
     * The canonical option lists sent with every request so the service can constrain
     * the model to values this plugin will accept.
     *
     * @return array
     */
    public static function option_lists(): array {
        return [
            'themes'       => schema::theme_ids(),
            'industries'   => schema::industries(),
            'settings'     => schema::settings_list(),
            'atmospheres'  => schema::atmospheres(),
            'whyHard'      => schema::whyhard(),
            'stakes'       => schema::stakes(),
            'tones'        => schema::tones(),
            'complexities' => schema::complexities(),
            'imageStyles'  => schema::imagestyles(),
            'languages'    => schema::languages(),
            'signals'      => schema::signals(),
            'choiceTags'   => schema::choicetags(),
            'skills'       => schema::skills(),
            'metrics'      => schema::metrics(),
            'nodeTypes'    => schema::nodetypes(),
            'outcomes'     => schema::outcomes(),
        ];
    }


    /** @var int How long a recorded capability answer is trusted before it is asked again. */
    const CAPABILITY_TTL = DAYSECS;

    /**
     * Ask the service what it accepts, if nobody has asked recently.
     *
     * The answer arrives on the status route, and the only thing that called it was the
     * plugin settings page. So on a site where no administrator happened to open that page
     * after upgrading, nothing was ever recorded, the budget stayed at zero, and the
     * standard silently never went - the feature would have shipped and done nothing.
     *
     * Asked here instead, at most once a day, on a path that is already about to make a
     * far larger request. A failure is not an error: the recorded answer, or the absence of
     * one, simply stands, and an absent answer means the field is omitted - which is the
     * safe direction.
     *
     * @return void
     */
    protected function refresh_capabilities(): void {
        if (byok::uses('text')) {
            // The text routes answer here, and take the standard on both routes.
            return;
        }
        $seen = (int)get_config('mod_aibranchedscenario', 'standardseen');
        if ($seen > 0 && $seen > time() - self::CAPABILITY_TTL) {
            return;
        }
        if (!$this->is_configured()) {
            return;
        }
        try {
            $this->get_status();
        } catch (\Throwable $e) {
            $e = null;
        }
        // Stamped whatever happened, including when the service was unreachable and
        // recorded nothing. An unanswered probe is the generation's problem to report, not
        // this lookup's, and retrying it on every generation would add a failing request to
        // each one. The recorded answer, or the absence of one, stands until tomorrow.
        set_config('standardseen', time(), 'mod_aibranchedscenario');
    }

    /**
     * Record what the service says it accepts, from whatever answer carried it.
     *
     * Two shapes mean the same thing. `limits.contentStandardCharacters` is the older
     * signal and speaks only for the generate route. `capabilities.contentStandard` names
     * the routes explicitly and is authoritative where present - a shared limit is not
     * evidence that populate takes the field.
     *
     * @param array $decoded A decoded status response.
     * @return void
     */
    protected static function remember_capabilities(array $decoded): void {
        $limit = (int)(($decoded['limits']['contentStandardCharacters'] ?? 0));
        $caps = $decoded['capabilities']['contentStandard'] ?? null;
        $routes = [
            // No explicit capability block: a positive limit is the legacy way of saying
            // generate takes the field, and says nothing at all about populate.
            'generate' => is_array($caps) ? !empty($caps['generate']) : $limit > 0,
            'populate' => is_array($caps) ? !empty($caps['populate']) : false,
        ];
        // Package charging, advertised under capabilities.bundlePackage - NOT bundleId. Plugin
        // 3.0.5 and 3.0.6 listen for bundleId and would send a bundle id with no package; a
        // service that only ever advertises the new name leaves those versions on per-request
        // charging forever, which is the safe direction. Absent means off.
        $bundle = $decoded['capabilities']['bundlePackage'] ?? null;
        $bundleroutes = [];
        foreach (self::BUNDLE_ROUTES as $bundleroute) {
            $bundleroutes[$bundleroute] = is_array($bundle) && !empty($bundle[$bundleroute]);
        }
        set_config('bundleroutes', json_encode($bundleroutes), 'mod_aibranchedscenario');
        set_config('standardlimit', max(0, $limit), 'mod_aibranchedscenario');
        set_config('standardroutes', json_encode($routes), 'mod_aibranchedscenario');
        set_config('standardseen', time(), 'mod_aibranchedscenario');
    }

    /**
     * How much of the content standard this service will accept on a route.
     *
     * Zero means send nothing. That is the answer when the service has never been asked,
     * when it was asked and did not advertise the field, and when the route is not one of
     * the routes it named - all three of which have to behave the same way, because the
     * cost of guessing wrong is every generation on the site failing validation before it
     * is authenticated.
     *
     * @param string $route Route name, 'generate' or 'populate'.
     * @return int Characters accepted, or 0 if the field must be omitted.
     */
    public static function standard_budget(string $route): int {
        if (in_array($route, ['generate', 'populate'], true) && byok::uses('text')) {
            // What scenario_engine accepts, as the service advertises it.
            return 20000;
        }
        $limit = (int)get_config('mod_aibranchedscenario', 'standardlimit');
        if ($limit <= 0) {
            return 0;
        }
        $routes = json_decode((string)get_config('mod_aibranchedscenario', 'standardroutes'), true);
        return is_array($routes) && !empty($routes[$route]) ? $limit : 0;
    }
}
