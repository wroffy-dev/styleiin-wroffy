<?php

namespace Wroffy\Connector\Http;

/** Minimal JSON-over-HTTPS client: cURL when available, PHP streams otherwise. */
class HttpClient
{
    /** @var int */
    private $timeout;

    /** @var bool */
    private $verifySsl;

    /** @var string */
    private $lastError = '';

    /** Why the last request failed at network level ('' if it reached the server). */
    public function lastError(): string
    {
        return $this->lastError;
    }

    public function __construct(int $timeout = 10, bool $verifySsl = true)
    {
        $this->timeout = $timeout;
        $this->verifySsl = $verifySsl;
    }

    /**
     * @return array{0:int,1:array} [HTTP status (0 = network failure), decoded JSON body]
     */
    public function post(string $url, string $body, array $headers = []): array
    {
        return $this->request('POST', $url, $body, $headers);
    }

    /** @return array{0:int,1:array} */
    public function get(string $url, array $headers = []): array
    {
        return $this->request('GET', $url, null, $headers);
    }

    private function request(string $method, string $url, ?string $body, array $headers): array
    {
        $headers = array_merge([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'WroffyConnector/'.\Wroffy\Connector\Connector::VERSION.' PHP/'.PHP_VERSION,
        ], $headers);

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        return function_exists('curl_init')
            ? $this->viaCurl($method, $url, $body, $lines)
            : $this->viaStream($method, $url, $body, $lines);
    }

    private function viaCurl(string $method, string $url, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        if ($method === 'POST') {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) $body]);
        } else {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastError = $response === false ? curl_error($ch) : '';
        curl_close($ch);

        if ($response === false) {
            return [0, []];
        }

        return [$status, $this->decode((string) $response)];
    }

    private function viaStream(string $method, string $url, ?string $body, array $headers): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => (string) $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => ['verify_peer' => $this->verifySsl, 'verify_peer_name' => $this->verifySsl],
        ]);
        $response = @file_get_contents($url, false, $context);
        $this->lastError = $response === false ? (string) (error_get_last()['message'] ?? 'connection failed') : '';
        if ($response === false) {
            return [0, []];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }

        return [$status, $this->decode($response)];
    }

    private function decode(string $response): array
    {
        $data = json_decode($response, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Stream a file to disk. Returns the HTTP status (0 = network failure).
     */
    public function download(string $url, string $destination, int $timeout = 300): int
    {
        $out = @fopen($destination, 'wb');
        if (! $out) {
            throw new \RuntimeException("Cannot write {$destination}");
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $out,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
                CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
                CURLOPT_USERAGENT => 'WroffyConnector/'.\Wroffy\Connector\Connector::VERSION,
            ]);
            $ok = curl_exec($ch);
            $status = $ok === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($out);

            return $status;
        }

        $context = stream_context_create([
            'http' => ['timeout' => $timeout, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => $this->verifySsl, 'verify_peer_name' => $this->verifySsl],
        ]);
        $in = @fopen($url, 'rb', false, $context);
        if (! $in) {
            fclose($out);

            return 0;
        }
        $status = 0;
        foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        return $status;
    }
}
