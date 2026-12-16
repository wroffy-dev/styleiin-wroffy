<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\ErrorHandler;
use InvalidArgumentException;
use Throwable;

/**
 * Deskzo CRM: sends every website lead to Deskzo's Lead Capture API.
 *
 *   - Only this server talks to Deskzo; the browser never sees the Secret.
 *   - The Secret is stored encrypted in the "deskzo" settings group.
 *   - Every lead carries external_id "wroffy-lead-<id>", so a retry can never
 *     create a second lead in Deskzo.
 *
 * A new lead is sent right after the visitor has their response
 * (LeadCapture's deferred work). Network errors, 429 and 5xx are retried after
 * 10 s and then after 60 s; a later retry the request cannot wait for is
 * picked up by the cron job. A rejected lead (400, 401, 403, 413 …) is never
 * retried automatically.
 */
final class Deskzo
{
    public const API_PATH = '/api/v1/leads';
    public const MAX_ATTEMPTS = 3;
    /** Seconds to wait before the 2nd and the 3rd attempt. */
    public const RETRY_DELAYS = [10, 60];
    public const RETRY_AFTER_CAP = 300;
    public const TIMEOUT = 10;

    /**
     * Replaceable for tests: fn(string $method, string $url, array $headers, ?string $body): array{status:int, body:string, headers:array<string,string>}.
     * Throw a RuntimeException for a network error.
     *
     * @var null|callable
     */
    public static $transport = null;

    /** Replaceable for tests: fn(int $seconds): void. @var null|callable */
    public static $sleeper = null;

    /** Normalised field name => Deskzo key, for the form's extra fields. */
    private const ALIASES = [
        'city' => 'city', 'town' => 'city',
        'state' => 'state', 'region' => 'state',
        'pincode' => 'pincode', 'pin' => 'pincode', 'zip' => 'pincode', 'zipcode' => 'pincode', 'postcode' => 'pincode', 'postalcode' => 'pincode',
        'quantity' => 'quantity', 'qty' => 'quantity', 'licenses' => 'quantity', 'licences' => 'quantity', 'seats' => 'quantity',
        'noofusers' => 'quantity', 'numberofusers' => 'quantity', 'users' => 'quantity',
        'budget' => 'budget',
    ];

    /** Fields that are sent on their own (or never sent), so they are not repeated in the message. */
    private const NOT_IN_MESSAGE = [
        'name', 'fullname', 'firstname', 'lastname', 'yourname', 'email', 'emailaddress', 'businessemail', 'workemail',
        'phone', 'phonenumber', 'mobile', 'mobilenumber', 'telephone', 'company', 'companyname', 'organisation', 'organization',
        'designation', 'jobtitle', 'title', 'message', 'comments', 'notes', 'consent', 'terms', 'captcha', 'captchaanswer',
        'websiteurl', 'token',
    ];

    private const MAX = [
        'name' => 200, 'email' => 254, 'phone' => 40, 'company' => 200, 'designation' => 200, 'city' => 100, 'state' => 100,
        'pincode' => 20, 'country' => 100, 'message' => 5000, 'product_interest' => 200, 'budget' => 100, 'page_url' => 2000,
        'utm_source' => 200, 'utm_medium' => 200, 'utm_campaign' => 200,
    ];

    // ───────────────────────── settings ─────────────────────────

    /** @return array{is_enabled:bool, base_url:string, key_id:string, has_secret:bool, last_test_at:string, last_test_ok:bool, last_test_message:string} */
    public static function settings(): array
    {
        $s = Settings::group('deskzo');
        return [
            'is_enabled' => (bool) $s['is_enabled'],
            'base_url' => (string) $s['base_url'],
            'key_id' => (string) $s['key_id'],
            'has_secret' => Settings::secret('deskzo', 'secret') !== '',
            'last_test_at' => (string) $s['last_test_at'],
            'last_test_ok' => (bool) $s['last_test_ok'],
            'last_test_message' => (string) $s['last_test_message'],
        ];
    }

    public static function isEnabled(): bool
    {
        try {
            $s = Settings::group('deskzo');
            return $s['is_enabled'] && $s['base_url'] !== '' && $s['key_id'] !== '';
        } catch (Throwable) {
            return false;
        }
    }

    // ───────────────────────── address ─────────────────────────

    /**
     * What the admin typed → the base address (no trailing slash, no /api/v1/leads).
     * https only (http for localhost / 127.0.0.1); no user:password@.
     *
     * @throws InvalidArgumentException with a message for the admin
     */
    public static function normaliseBase(string $typed): string
    {
        $url = trim($typed);
        $url = rtrim($url, '/');
        if (strtolower(substr($url, -strlen(self::API_PATH))) === self::API_PATH) {
            $url = rtrim(substr($url, 0, -strlen(self::API_PATH)), '/');
        }
        if ($url === '') {
            throw new InvalidArgumentException('Enter your Deskzo address, e.g. https://crm.example.com.');
        }
        if (preg_match('/[\s<>"\'`\\\\]/', $url)) {
            throw new InvalidArgumentException('That is not a valid web address.');
        }
        $p = parse_url($url);
        if ($p === false || empty($p['scheme']) || empty($p['host'])) {
            throw new InvalidArgumentException('Enter the full address, starting with https://');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new InvalidArgumentException('The address must not contain a username or password.');
        }
        if (isset($p['query']) || isset($p['fragment'])) {
            throw new InvalidArgumentException('The address must not contain ? or #.');
        }
        $scheme = strtolower($p['scheme']);
        $host = strtolower($p['host']);
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            throw new InvalidArgumentException('The address must start with https://');
        }
        if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
            throw new InvalidArgumentException('That is not a valid web address.');
        }
        return $scheme . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : '') . rtrim($p['path'] ?? '', '/');
    }

    public static function endpoint(string $typed): string
    {
        return self::normaliseBase($typed) . self::API_PATH;
    }

    // ───────────────────────── payload ─────────────────────────

    /**
     * The JSON body for one lead. Empty keys are left out; nothing is null.
     *
     * @param array<string, mixed> $lead a leads row (id, name, email, phone, company, job_title, message, landing_url, utm_*)
     * @param list<array{name:string, label:string, type?:string, value:mixed}> $fields the submitted form fields
     * @return array<string, string|int>
     */
    public static function payload(array $lead, array $fields = [], ?string $productName = null, ?string $formName = null, ?string $country = null): array
    {
        $message = str_replace("\r\n", "\n", (string) ($lead['message'] ?? ''));
        $extra = ['city' => '', 'state' => '', 'pincode' => '', 'budget' => ''];
        $quantity = null;
        $append = [];

        foreach ($fields as $f) {
            $rawName = (string) ($f['name'] ?? '');
            $label = trim((string) ($f['label'] ?? '')) ?: $rawName;
            $type = strtoupper((string) ($f['type'] ?? ''));
            $value = self::display($f['value'] ?? '');
            if ($rawName === '' || str_starts_with($rawName, '_') || $value === '') {
                continue;
            }
            $key = preg_replace('/[^a-z0-9]/', '', strtolower($rawName)) ?? '';
            $line = $label . ': ' . $value;
            $target = self::ALIASES[$key] ?? null;
            if ($target !== null) {
                $message = self::withoutLine($message, $line);
                if ($target === 'quantity') {
                    $q = self::quantity($value);
                    if ($q !== null) {
                        $quantity ??= $q;
                    } else {
                        $append[] = 'Quantity: ' . $value;
                    }
                } elseif ($extra[$target] === '') {
                    $extra[$target] = $value;
                }
                continue;
            }
            if (in_array($key, self::NOT_IN_MESSAGE, true) || in_array($type, ['NAME', 'EMAIL', 'PHONE', 'COMPANY', 'CONSENT', 'CAPTCHA'], true)) {
                continue;
            }
            $append[] = $line;
        }
        foreach ($append as $line) {
            if (!self::hasLine($message, $line)) {
                $message = trim($message . "\n" . $line);
            }
        }

        $pageUrl = trim((string) ($lead['landing_url'] ?? ''));
        if ($pageUrl !== '' && !preg_match('#^https?://#i', $pageUrl)) {
            $pageUrl = str_starts_with($pageUrl, '/') ? absolute_url($pageUrl) : '';
        }
        $query = [];
        if ($pageUrl !== '') {
            parse_str((string) parse_url($pageUrl, PHP_URL_QUERY), $query);
        }
        $utm = static function (string $k) use ($lead, $query): string {
            $v = trim((string) ($lead[$k] ?? ''));
            return $v !== '' ? $v : (is_string($query[$k] ?? null) ? trim($query[$k]) : '');
        };

        $product = trim((string) $productName);
        if ($product === '') {
            $product = trim((string) preg_replace('/^Site design:\s*/i', '', (string) $formName));
        }

        $email = trim((string) ($lead['email'] ?? ''));
        $out = [
            'name' => trim((string) ($lead['name'] ?? '')) ?: $email,
            'email' => $email,
            'phone' => trim((string) ($lead['phone'] ?? '')),
            'company' => trim((string) ($lead['company'] ?? '')),
            'designation' => trim((string) ($lead['job_title'] ?? '')),
            'city' => $extra['city'],
            'state' => $extra['state'],
            'pincode' => $extra['pincode'],
            'country' => trim((string) $country),
            'message' => trim($message),
            'product_interest' => $product,
            'quantity' => $quantity,
            'budget' => $extra['budget'],
            'source' => 'website',
            'page_url' => $pageUrl,
            'utm_source' => $utm('utm_source'),
            'utm_medium' => $utm('utm_medium'),
            'utm_campaign' => $utm('utm_campaign'),
            'external_id' => 'wroffy-lead-' . (int) $lead['id'],
        ];
        $clean = [];
        foreach ($out as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $clean[$k] = is_string($v) && isset(self::MAX[$k]) ? mb_substr($v, 0, self::MAX[$k]) : $v;
        }
        return $clean;
    }

    /** A positive whole number from "25", "1,000" or " 7 " — otherwise null. */
    public static function quantity(string $value): ?int
    {
        $v = str_replace([',', ' '], '', trim($value));
        if (!preg_match('/^\d{1,9}$/', $v)) {
            return null;
        }
        $n = (int) $v;
        return $n > 0 ? $n : null;
    }

    private static function display(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(static fn ($v) => self::display($v), $value), static fn ($v) => $v !== ''));
        }
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function hasLine(string $message, string $line): bool
    {
        return in_array(trim($line), array_map('trim', explode("\n", $message)), true);
    }

    private static function withoutLine(string $message, string $line): string
    {
        $lines = array_filter(explode("\n", $message), static fn ($l) => trim($l) !== trim($line));
        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    // ───────────────────────── responses ─────────────────────────

    /**
     * What Deskzo's answer means.
     *
     * @param array<string, mixed>|null $body decoded JSON (null when not JSON)
     * @return array{outcome:'sent'|'retry'|'rejected', message:string, reference:?string, retry_after:?int}
     */
    public static function interpret(int $status, ?array $body, ?string $retryAfter = null): array
    {
        $body ??= [];
        $ref = null;
        foreach ([$body['reference'] ?? null, $body['lead']['reference'] ?? null, $body['lead']['id'] ?? null] as $r) {
            if ((is_string($r) && trim($r) !== '') || is_int($r)) {
                $ref = mb_substr(trim((string) $r), 0, 200);
                break;
            }
        }
        $result = static fn (string $outcome, string $message, ?int $after = null) => ['outcome' => $outcome, 'message' => $message, 'reference' => $outcome === 'sent' ? $ref : null, 'retry_after' => $after];

        if ($status === 201) {
            return $result('sent', 'Lead created in Deskzo');
        }
        if ($status === 200) {
            return $result('sent', 'Already in Deskzo (duplicate)');
        }
        if ($status === 202) {
            $routed = $body['routed_to'] ?? $body['routedTo'] ?? $body['routed'] ?? null;
            $routed = is_string($routed) ? trim($routed) : '';
            return $result('sent', 'Accepted by Deskzo without a new lead' . ($routed !== '' ? ', routed to ' . mb_substr($routed, 0, 200) : ''));
        }
        if ($status === 429 || ($status >= 500 && $status <= 599)) {
            $label = $status === 429 ? 'Deskzo is busy (429)' : "Deskzo had a server error ($status)";
            return $result('retry', $label, self::retryAfter($retryAfter));
        }
        if ($status === 400) {
            $msg = is_string($body['error'] ?? null) && trim($body['error']) !== '' ? trim($body['error']) : 'Deskzo rejected the lead (400).';
            $problems = [];
            if (is_array($body['fields'] ?? null)) {
                foreach ($body['fields'] as $field => $problem) {
                    $problem = is_array($problem) ? implode(', ', array_map('strval', array_filter($problem, 'is_scalar'))) : (is_scalar($problem) ? (string) $problem : '');
                    if ($problem !== '') {
                        $problems[] = (is_int($field) ? '' : $field . ': ') . $problem;
                    }
                }
            }
            return $result('rejected', $msg . ($problems ? ' — ' . implode('; ', $problems) : ''));
        }
        if ($status === 401 || $status === 403) {
            return $result('rejected', 'Deskzo refused the Key ID or Secret. Check Settings → Deskzo CRM.');
        }
        if ($status === 413) {
            return $result('rejected', 'The lead was too large for Deskzo (over 64 KB).');
        }
        return $result('rejected', "Deskzo answered with status $status.");
    }

    /** Retry-After in seconds (delta or HTTP date), capped at 5 minutes; null when absent. */
    public static function retryAfter(?string $header): ?int
    {
        $header = trim((string) $header);
        if ($header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            $s = (int) $header;
        } elseif (($t = strtotime($header)) !== false) {
            $s = $t - time();
        } else {
            return null;
        }
        return max(0, min(self::RETRY_AFTER_CAP, $s));
    }

    // ───────────────────────── HTTP ─────────────────────────

    /**
     * @return array{status:int, body:string, headers:array<string,string>}
     * @throws \RuntimeException on a network error
     */
    private static function request(string $method, string $url, string $keyId, string $secret, ?array $json = null): array
    {
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($keyId . ':' . $secret),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'User-Agent' => 'Website-Deskzo/1.0',
        ];
        $body = $json === null ? null : (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (self::$transport) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The PHP curl extension is not enabled on this server.');
        }
        $ch = curl_init($url);
        $received = [];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'https,http');
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS | CURLPROTO_HTTP);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        unset($ch);
        if ($response === false || $status === 0) {
            throw new \RuntimeException('Could not reach Deskzo' . ($error !== '' ? ': ' . $error : '.'));
        }
        return ['status' => $status, 'body' => (string) $response, 'headers' => $received];
    }

    private static function decode(string $body): ?array
    {
        $d = json_decode($body, true);
        return is_array($d) ? $d : null;
    }

    // ───────────────────────── test connection ─────────────────────────

    /** @return array{ok:bool, message:string} */
    public static function test(string $baseUrl, string $keyId, string $secret): array
    {
        try {
            $url = self::endpoint($baseUrl);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        if (trim($keyId) === '' || $secret === '') {
            return ['ok' => false, 'message' => 'Enter the Key ID and the Secret.'];
        }
        try {
            $r = self::request('GET', $url, trim($keyId), $secret);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
        return self::interpretTest($r['status'], self::decode($r['body']));
    }

    /** @return array{ok:bool, message:string} */
    public static function interpretTest(int $status, ?array $body): array
    {
        if ($status === 200 && ($body['ok'] ?? false) === true) {
            $name = is_string($body['key']['name'] ?? null) ? trim($body['key']['name']) : '';
            return ['ok' => true, 'message' => 'Connected to Deskzo' . ($name !== '' ? ' (key "' . mb_substr($name, 0, 100) . '")' : '') . '.'];
        }
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'message' => 'Deskzo refused the Key ID or Secret.'];
        }
        if ($status === 404) {
            return ['ok' => false, 'message' => 'No Lead Capture API at that address (404). Check the Deskzo address.'];
        }
        if ($status >= 300 && $status < 400) {
            return ['ok' => false, 'message' => "Deskzo redirected the request ($status). Check the Deskzo address (https, exact host)."];
        }
        return ['ok' => false, 'message' => "Unexpected answer from Deskzo (status $status)."];
    }

    // ───────────────────────── sending ─────────────────────────

    /**
     * One attempt for one lead. Updates the lead's Deskzo columns.
     *
     * @return array{outcome:'sent'|'retry'|'rejected'|'off'|'missing', message:string, reference?:?string, retry_after?:?int}
     */
    public static function attempt(int $leadId): array
    {
        if (!self::isEnabled()) {
            return ['outcome' => 'off', 'message' => 'Deskzo is off.'];
        }
        $lead = DB::first(
            'SELECT l.*, p.name AS product_name, f.name AS form_name, c.name AS country_name
               FROM leads l LEFT JOIN products p ON p.id = l.product_id LEFT JOIN forms f ON f.id = l.form_id LEFT JOIN countries c ON c.id = l.country_id
              WHERE l.id = ? AND l.deleted_at IS NULL',
            [$leadId]
        );
        if (!$lead) {
            return ['outcome' => 'missing', 'message' => 'The lead no longer exists.'];
        }
        DB::query("UPDATE leads SET deskzo_status = 'PENDING', deskzo_attempts = deskzo_attempts + 1, deskzo_retry_at = NULL WHERE id = ?", [$leadId]);

        try {
            $s = Settings::group('deskzo');
            $url = self::endpoint((string) $s['base_url']);
            $secret = Settings::secret('deskzo', 'secret');
            if ($secret === '') {
                throw new InvalidArgumentException('No Deskzo Secret is stored.');
            }
            $payload = self::payload($lead, self::submittedFields($lead), $lead['product_name'] ?? null, $lead['form_name'] ?? null, $lead['country_name'] ?? null);
            $r = self::request('POST', $url, (string) $s['key_id'], $secret, $payload);
            $result = self::interpret($r['status'], self::decode($r['body']), $r['headers']['retry-after'] ?? null);
        } catch (InvalidArgumentException $e) {
            $result = ['outcome' => 'rejected', 'message' => $e->getMessage(), 'reference' => null, 'retry_after' => null];
        } catch (Throwable $e) {
            $result = ['outcome' => 'retry', 'message' => mb_substr($e->getMessage(), 0, 500), 'reference' => null, 'retry_after' => null];
        }

        if ($result['outcome'] === 'sent') {
            DB::update('leads', [
                'deskzo_status' => 'SENT', 'deskzo_reference' => $result['reference'], 'deskzo_error' => null,
                'deskzo_synced_at' => date('Y-m-d H:i:s'), 'deskzo_retry_at' => null,
            ], ['id' => $leadId]);
            Leads::activity($leadId, 'CRM_SYNC', $result['reference'] ? 'Sent to Deskzo as ' . $result['reference'] : 'Sent to Deskzo (' . $result['message'] . ')');
        } else {
            DB::update('leads', ['deskzo_status' => 'FAILED', 'deskzo_error' => mb_substr($result['message'], 0, 2000)], ['id' => $leadId]);
        }
        return $result;
    }

    /**
     * Send a new lead with automatic retries. Waits in this process only when
     * the visitor already has their response; otherwise the cron job retries.
     */
    public static function deliver(int $leadId, bool $mayWait = false): void
    {
        if (!self::isEnabled()) {
            return;
        }
        try {
            while (true) {
                $r = self::attempt($leadId);
                if (in_array($r['outcome'], ['sent', 'off', 'missing'], true)) {
                    return;
                }
                $attempts = (int) DB::value('SELECT deskzo_attempts FROM leads WHERE id = ?', [$leadId]);
                if ($r['outcome'] === 'rejected' || $attempts >= self::MAX_ATTEMPTS) {
                    self::giveUp($leadId, $r['message']);
                    return;
                }
                $wait = $r['retry_after'] ?? self::RETRY_DELAYS[min($attempts - 1, count(self::RETRY_DELAYS) - 1)];
                $wait = max($wait, self::RETRY_DELAYS[min($attempts - 1, count(self::RETRY_DELAYS) - 1)]);
                if ($mayWait && $wait <= 60) {
                    DB::update('leads', ['deskzo_error' => mb_substr($r['message'] . " — retrying in {$wait} s.", 0, 2000)], ['id' => $leadId]);
                    @set_time_limit($wait + self::TIMEOUT * 2 + 30);
                    self::sleep($wait);
                    continue;
                }
                DB::update('leads', ['deskzo_retry_at' => date('Y-m-d H:i:s', time() + $wait), 'deskzo_error' => mb_substr($r['message'] . ' — will retry automatically.', 0, 2000)], ['id' => $leadId]);
                return;
            }
        } catch (Throwable $e) {
            ErrorHandler::report($e);
        }
    }

    /** Cron: retries that are due. @return string log line */
    public static function retryDue(): string
    {
        if (!self::isEnabled()) {
            return 'Deskzo is off';
        }
        // Due retries, plus any lead left "Sending" by a request that was killed mid-attempt.
        $ids = DB::column(
            "SELECT id FROM leads WHERE deleted_at IS NULL AND (
                 (deskzo_status = 'FAILED' AND deskzo_retry_at IS NOT NULL AND deskzo_retry_at <= NOW())
              OR (deskzo_status = 'PENDING' AND updated_at < NOW() - INTERVAL 10 MINUTE AND deskzo_attempts < ?)
             ) ORDER BY id LIMIT 25",
            [self::MAX_ATTEMPTS]
        );
        foreach ($ids as $i => $id) {
            if ($i > 0) {
                self::sleep(1.1);
            }
            self::deliver((int) $id, false);
        }
        return count($ids) . ' lead(s) retried';
    }

    /**
     * "Send to Deskzo" on one lead, or a resend: a single attempt, no automatic retries.
     *
     * @return array{outcome:string, message:string, reference?:?string}
     */
    public static function sendNow(int $leadId): array
    {
        $r = self::attempt($leadId);
        if (!in_array($r['outcome'], ['sent', 'off', 'missing'], true)) {
            self::giveUp($leadId, $r['message']);
        }
        return $r;
    }

    /** Resend the oldest 25 failed leads, about one every 1.1 s (Deskzo allows 60 a minute per key). @return array{sent:int, failed:int} */
    public static function resendFailed(int $limit = 25): array
    {
        $ids = DB::column("SELECT id FROM leads WHERE deskzo_status = 'FAILED' AND deleted_at IS NULL ORDER BY created_at, id LIMIT " . max(1, min(100, $limit)));
        $sent = 0;
        $failed = 0;
        foreach ($ids as $i => $id) {
            if ($i > 0) {
                self::sleep(1.1);
            }
            $r = self::sendNow((int) $id);
            $r['outcome'] === 'sent' ? $sent++ : $failed++;
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    /** @return array{SENT:int, FAILED:int, PENDING:int} */
    public static function counts(): array
    {
        $out = ['SENT' => 0, 'FAILED' => 0, 'PENDING' => 0];
        foreach (DB::all('SELECT deskzo_status AS s, COUNT(*) AS n FROM leads WHERE deskzo_status IS NOT NULL AND deleted_at IS NULL GROUP BY deskzo_status') as $row) {
            $out[$row['s']] = (int) $row['n'];
        }
        return $out;
    }

    private static function giveUp(int $leadId, string $message): void
    {
        DB::update('leads', ['deskzo_status' => 'FAILED', 'deskzo_error' => mb_substr($message, 0, 2000), 'deskzo_retry_at' => null], ['id' => $leadId]);
        Leads::activity($leadId, 'CRM_SYNC', 'Could not send to Deskzo: ' . mb_substr($message, 0, 1900));
    }

    private static function sleep(float $seconds): void
    {
        if (self::$sleeper) {
            (self::$sleeper)($seconds);
            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }

    /**
     * The submitted fields of the lead's latest form submission, with labels and types.
     *
     * @return list<array{name:string, label:string, type:string, value:mixed}>
     */
    private static function submittedFields(array $lead): array
    {
        $sub = DB::first('SELECT data, field_labels, form_id FROM form_submissions WHERE lead_id = ? ORDER BY id DESC LIMIT 1', [(int) $lead['id']]);
        if (!$sub) {
            return [];
        }
        $data = is_string($sub['data']) ? json_decode($sub['data'], true) : $sub['data'];
        $labels = is_string($sub['field_labels']) ? json_decode((string) $sub['field_labels'], true) : $sub['field_labels'];
        if (!is_array($data)) {
            return [];
        }
        $types = [];
        $form = $sub['form_id'] ? Forms::byId((int) $sub['form_id']) : null;
        foreach ($form['fields'] ?? [] as $f) {
            $types[$f['name']] = $f['type'];
        }
        $out = [];
        foreach ($data as $name => $value) {
            $out[] = ['name' => (string) $name, 'label' => (string) ($labels[$name] ?? $name), 'type' => (string) ($types[$name] ?? ''), 'value' => $value];
        }
        return $out;
    }
}
