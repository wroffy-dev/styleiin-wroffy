<?php

namespace Wroffy\Connector;

use Wroffy\Connector\Http\HttpClient;
use Wroffy\Connector\Storage\FileStorage;
use Wroffy\Connector\Storage\StorageInterface;

/**
 * Links one install of the Wroffy script to the central portal.
 *
 *   $wroffy = new Connector([
 *       'portal_url'  => 'https://portal.wroffy.online',
 *       'license_key' => 'WRF-XXXX-XXXX-XXXX-XXXX',
 *       'app_version' => '1.3.0',
 *       'storage'     => __DIR__.'/storage/wroffy-connector.json',
 *   ]);
 *   $wroffy->maybeHeartbeat();   // on page load: registers on first run, then pings every few hours
 *
 * Works the same on our hosting and on a client's own hosting: the first request
 * from any domain registers it, and it then shows up in the portal automatically.
 */
class Connector
{
    public const VERSION = '1.1.0';

    /** Errors that mean our stored credentials are no longer valid: re-register. */
    private const REREGISTER_ERRORS = ['unknown_site', 'bad_signature', 'domain_mismatch'];

    /** @var array */
    private $config;

    /** @var StorageInterface */
    private $storage;

    /** @var HttpClient */
    private $http;

    public function __construct(array $config, ?StorageInterface $storage = null, ?HttpClient $http = null)
    {
        // license_key may be empty: the install then registers under "Unassigned installs".
        foreach (['portal_url', 'app_version'] as $required) {
            if (empty($config[$required])) {
                throw new \InvalidArgumentException("Wroffy connector: '{$required}' is required.");
            }
        }
        if ($storage === null && empty($config['storage'])) {
            throw new \InvalidArgumentException("Wroffy connector: set 'storage' to a writable file path outside the web root.");
        }

        $this->config = $config + [
            'license_key' => '',
            'domain' => null,           // auto-detected from the request when null
            'url' => null,
            'product' => null,          // product slug, used when registering without a license key
            'framework' => null,        // e.g. "laravel 11", "core-php"
            'plugins' => null,          // array or callable returning [['slug'=>..,'version'=>..,'active'=>bool], ...]
            'meta' => null,             // array or callable with any extra info to show in the portal
            'usage' => null,            // Usage\UsageMeter, array or callable: storage + traffic for the portal
            'timeout' => 8,
            'verify_ssl' => true,
        ];
        $this->storage = $storage ?: new FileStorage($config['storage']);
        $this->http = $http ?: new HttpClient((int) $this->config['timeout'], (bool) $this->config['verify_ssl']);
    }

    /** Register this domain with the portal (idempotent; rotates the token). */
    public function register(): array
    {
        $install = $this->storage->get('install_id') ?: $this->uuid();

        $payload = array_filter([
            'license_key' => $this->config['license_key'] ?: null,
            'product' => $this->config['product'],
            'domain' => $this->domain(),
            'url' => $this->url(),
            'install_id' => $install,
        ], function ($v) {
            return $v !== null;
        }) + $this->environment();

        [$status, $body] = $this->http->post($this->endpoint('register'), $this->json($payload));
        $this->assertOk($status, $body);

        $this->storage->set([
            'install_id' => $install,
            'site_id' => $body['site_id'],
            'token' => $body['token'],
            'domain' => $body['domain'],
            'license' => $body['license'] ?? null,
            'heartbeat_interval' => $body['heartbeat_interval'] ?? 21600,
            'last_heartbeat_at' => time(),
            'last_error' => null,
        ]);

        return $body;
    }

    /**
     * Send a heartbeat now. Registers first if needed, and re-registers once
     * if the portal no longer recognises our credentials.
     */
    public function heartbeat(): array
    {
        if (! $this->isRegistered()) {
            return $this->register();
        }

        try {
            return $this->signedHeartbeat();
        } catch (ConnectorException $e) {
            if (! in_array($e->getErrorCode(), self::REREGISTER_ERRORS, true)) {
                throw $e;
            }
            $this->storage->forget(['site_id', 'token']);
            $this->register();

            return $this->signedHeartbeat();
        }
    }

    /**
     * Signed call to any connector endpoint, re-registering once if our
     * credentials are stale. Returns the decoded body; throws on errors.
     */
    public function call(string $path, array $payload = []): array
    {
        if (! $this->isRegistered()) {
            $this->register();
        }
        [$status, $body] = $this->signedPost($path, $payload);
        if (in_array($body['error'] ?? '', self::REREGISTER_ERRORS, true)) {
            $this->storage->forget(['site_id', 'token']);
            $this->register();
            [$status, $body] = $this->signedPost($path, $payload);
        }
        $this->assertOk($status, $body);

        return $body;
    }

    public function storage(): StorageInterface
    {
        return $this->storage;
    }

    public function http(): HttpClient
    {
        return $this->http;
    }

    public function config(string $key, $default = null)
    {
        return $this->config[$key] ?? $default;
    }

    /** Latest update offered by the portal (from the last heartbeat / check), or null. */
    public function availableUpdate(): ?array
    {
        $update = $this->storage->get('update');

        return is_array($update) && version_compare($update['version'] ?? '0', (string) $this->config['app_version'], '>')
            ? $update : null;
    }

    /**
     * Cheap call for every page load: only talks to the portal when a heartbeat
     * is due, and never throws (errors are stored and available via lastError()).
     */
    public function maybeHeartbeat(): ?array
    {
        $interval = (int) $this->storage->get('heartbeat_interval', 21600);
        $last = (int) $this->storage->get('last_heartbeat_at', 0);
        $lastAttempt = (int) $this->storage->get('last_attempt_at', 0);

        $due = ! $this->isRegistered() || time() - $last >= $interval;
        // After a failure, wait 15 minutes before retrying so a dead portal never slows the site.
        if (! $due || time() - $lastAttempt < 900) {
            return null;
        }

        $this->storage->set(['last_attempt_at' => time()]);
        try {
            return $this->heartbeat();
        } catch (\Throwable $e) {
            $this->storage->set([
                'last_error' => $e instanceof ConnectorException ? $e->getErrorCode() : 'exception: '.$e->getMessage(),
            ]);

            return null;
        }
    }

    /** Tell the portal this install is gone (frees the domain slot on the license). */
    public function deactivate(): void
    {
        if ($this->isRegistered()) {
            [$status, $body] = $this->signedPost('deactivate', []);
            $this->assertOk($status, $body);
        }
        $this->storage->forget(['site_id', 'token', 'license', 'last_heartbeat_at']);
    }

    public function isRegistered(): bool
    {
        return (bool) $this->storage->get('site_id') && (bool) $this->storage->get('token');
    }

    /**
     * Last known license state, for showing a banner in the client's dashboard:
     * ['status' => 'active'|'suspended'|'revoked'|'expired', 'expires_at' => ..., 'channel' => ...]
     */
    public function license(): ?array
    {
        return $this->storage->get('license');
    }

    public function licenseIsActive(): bool
    {
        $license = $this->license();

        // Unknown (portal never reached) is treated as active so a network problem never locks a client out.
        return $license === null || ($license['status'] ?? 'active') === 'active';
    }

    public function lastError(): ?string
    {
        return $this->storage->get('last_error');
    }

    private function signedHeartbeat(): array
    {
        $payload = ['domain' => $this->storedOrDetectedDomain(), 'url' => $this->url()] + $this->environment();
        if (($usage = $this->usage()) !== null) {
            $payload['usage'] = $usage;
        }
        [$status, $body] = $this->signedPost('heartbeat', $payload);

        // A license problem is still a successful round-trip: remember the state, then report it.
        if (isset($body['error']) && $body['error'] === 'site_blocked') {
            $this->storage->set(['license' => ['status' => 'blocked'] + (array) $this->license(), 'last_error' => 'site_blocked']);
        }
        $this->assertOk($status, $body);

        $this->storage->set([
            'license' => $body['license'] ?? null,
            'update' => $body['update'] ?? null,
            'heartbeat_interval' => $body['heartbeat_interval'] ?? 21600,
            // Portal-controlled settings (e.g. Wroffy Guard: branding link, on/off)
            // and one-shot commands (e.g. remove a plugin) for the host to act on.
            'guard' => array_key_exists('guard', $body) ? $body['guard'] : $this->storage->get('guard'),
            'commands' => isset($body['commands']) && is_array($body['commands']) ? array_values($body['commands']) : [],
            'last_heartbeat_at' => time(),
            'last_error' => null,
        ]);

        return $body;
    }

    private function signedPost(string $path, array $payload): array
    {
        $body = $this->json($payload);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, (string) $this->storage->get('token'));

        return $this->http->post($this->endpoint($path), $body, [
            'X-Wroffy-Site' => (string) $this->storage->get('site_id'),
            'X-Wroffy-Timestamp' => $timestamp,
            'X-Wroffy-Signature' => $signature,
        ]);
    }

    private function assertOk(int $status, array $body): void
    {
        if ($status >= 200 && $status < 300 && ! empty($body['ok'])) {
            return;
        }
        if ($status === 0) {
            $why = $this->http->lastError();
            throw new ConnectorException('network_error', 'Could not reach the Wroffy portal'.($why ? " ({$why})" : '').'.');
        }
        if ($body === []) {
            // An HTML page instead of JSON: usually the hosting firewall / bot protection
            // ("One moment, please…") answering for the portal.
            throw new ConnectorException('bad_response', "The portal address answered HTTP {$status} with a web page instead of the API. "
                .'A firewall or bot protection on the portal hosting is probably blocking server-to-server requests: allow /api/v1/ there.', $status);
        }

        throw new ConnectorException($body['error'] ?? 'http_'.$status, $body['message'] ?? '', $status);
    }

    private function environment(): array
    {
        $env = [
            'app_version' => (string) $this->config['app_version'],
            'php_version' => PHP_VERSION,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? (PHP_SAPI === 'cli' ? 'cli' : null),
            'framework' => $this->config['framework'],
            'plugins' => is_array($plugins = $this->resolve($this->config['plugins'])) ? array_values($plugins) : null,
            'meta' => $this->resolve($this->config['meta']),
        ];

        return array_filter($env, function ($v) {
            return $v !== null;
        });
    }

    /** Storage and traffic numbers; a failure here never blocks the heartbeat. */
    private function usage(): ?array
    {
        $usage = $this->config['usage'];
        if ($usage instanceof Usage\UsageMeter) {
            try {
                return $usage->collect();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return $this->resolve($usage);
    }

    private function resolve($value)
    {
        if (is_callable($value)) {
            try {
                $value = $value();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return is_array($value) ? $value : null;
    }

    private function domain(): string
    {
        $domain = $this->config['domain'] ?: ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? null);
        if (! $domain) {
            $domain = $this->storage->get('domain');
        }
        if (! $domain) {
            throw new ConnectorException('no_domain', "Wroffy connector: cannot detect the domain (running from CLI?). Set the 'domain' option.");
        }

        return strtolower(preg_replace('/:\d+$/', '', (string) $domain));
    }

    /** CLI cron runs keep reporting the domain we registered with. */
    private function storedOrDetectedDomain(): string
    {
        if (! $this->config['domain'] && PHP_SAPI === 'cli' && $this->storage->get('domain')) {
            return (string) $this->storage->get('domain');
        }

        return $this->domain();
    }

    private function url(): ?string
    {
        if ($this->config['url']) {
            return (string) $this->config['url'];
        }
        if (! empty($_SERVER['HTTP_HOST'])) {
            $https = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

            return ($https ? 'https' : 'http').'://'.$_SERVER['HTTP_HOST'];
        }

        return null;
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) $this->config['portal_url'], '/').'/api/v1/'.$path;
    }

    private function json(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
