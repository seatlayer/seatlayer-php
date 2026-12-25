<?php

declare(strict_types=1);

namespace SeatLayer;

/**
 * The transport: auth, idempotency, retry, and error mapping.
 *
 * Built on ext-curl rather than Guzzle. A server SDK that drags in a dependency
 * tree becomes a supply-chain surface for every customer who installs it, and
 * this client needs nothing curl cannot do. Callers who want their own PSR-18
 * client can pass a `$transport` callable.
 */
final class HttpClient
{
    /** This package's version, sent in the User-Agent. A test keeps it equal to the changelog. */
    public const VERSION = '0.12.0';

    public const DEFAULT_BASE_URL = 'https://api.seatlayer.io';
    public const DEFAULT_MAX_RETRIES = 3;
    public const DEFAULT_TIMEOUT = 30.0;

    /** The API's own charset for Idempotency-Key. */
    private const IDEMPOTENCY_KEY_PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    /**
     * The longest Retry-After the client sleeps through on its own, in seconds. A
     * rate-limit window rolls over within a minute. A longer wait goes back to the
     * caller as the error, which carries the number, instead of blocking a request
     * handler for it.
     */
    private const MAX_RATE_LIMIT_WAIT = 60.0;
    private const MAX_UNAVAILABLE_WAIT = 10.0;

    public readonly string $baseUrl;

    /** `live`, `test`, or `unknown`, derived from the key prefix. */
    public readonly string $mode;

    /** @var null|callable(string, string, array<string, string>, ?string, float): array{status:int, body:string, headers:array<string,string>} */
    private $transport;

    /** Kept between requests, because it holds the open connection. */
    private ?\CurlHandle $curl = null;

    private int $curlProcess = 0;

    /**
     * @param null|callable(string, string, array<string, string>, ?string, float): array{status:int, body:string, headers:array<string,string>} $transport
     */
    public function __construct(
        private readonly string $secretKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
        ?callable $transport = null,
    ) {
        if ($secretKey === '') {
            throw new \InvalidArgumentException('A SeatLayer secret key is required.');
        }
        // Caught here rather than as a 401 three round-trips later. The pk_ case
        // gets its own message: it is the one people paste by mistake.
        if (str_starts_with($secretKey, 'pk_')) {
            throw new \InvalidArgumentException(
                'That is a publishable key. The server SDK needs a secret key (sk_live_… or sk_test_…).'
            );
        }
        if (!str_starts_with($secretKey, 'sk_')) {
            throw new \InvalidArgumentException('A SeatLayer secret key starts with sk_live_ or sk_test_.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport;
        $this->mode = match (true) {
            str_starts_with($secretKey, 'sk_test_') => 'test',
            str_starts_with($secretKey, 'sk_live_') => 'live',
            default => 'unknown',
        };
    }

    public static function assertValidIdempotencyKey(string $key): void
    {
        if (preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid Idempotency-Key "%s": allowed characters are A-Z a-z 0-9 . _ : - and the length must be 1-128.',
                $key,
            ));
        }
    }

    /**
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $body
     */
    public function request(
        string $method,
        string $path,
        ?array $query = null,
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): mixed {
        return $this->performRequest($method, $path, $query, $body, false, $idempotencyKey);
    }

    /**
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|object|string|null $body
     */
    private function performRequest(
        string $method,
        string $path,
        ?array $query,
        array|object|string|null $body,
        bool $headerReplay,
        ?string $idempotencyKey,
        ?string $contentType = null,
        bool $rawText = false,
    ): mixed {
        $url = $this->baseUrl . $path;
        if ($query !== null) {
            $filtered = array_filter($query, static fn (mixed $v): bool => $v !== null);
            if ($filtered !== []) {
                $url .= '?' . http_build_query($filtered);
            }
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->secretKey,
            // Errors are JSON even on a text route, so a text read accepts both.
            'Accept' => $rawText ? 'text/csv, application/json' : 'application/json',
            'User-Agent' => 'seatlayer-php/' . self::VERSION,
        ];

        $payload = null;
        if ($body !== null) {
            $payload = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = $contentType ?? 'application/json';
        }

        $read = in_array(strtoupper($method), ['GET', 'HEAD'], true);
        if (!$read && ($headerReplay || $idempotencyKey !== null)) {
            $key = $idempotencyKey ?? self::uuidV4();
            self::assertValidIdempotencyKey($key);
            $headers['Idempotency-Key'] = $key;
        }

        $attemptLimit = $read || $headerReplay ? $this->maxRetries : 1;
        $lastError = null;
        for ($attempt = 0; $attempt < $attemptLimit; $attempt++) {
            try {
                $response = $this->send($method, $url, $headers, $payload, $read || $headerReplay);
            } catch (ConnectionException $error) {
                $lastError = $error;
                if ($attempt < $attemptLimit - 1) {
                    self::sleepSeconds(self::jitterSeconds($attempt));
                    continue;
                }
                throw $error;
            }

            $status = $response['status'];
            if ($status >= 200 && $status < 300) {
                if ($rawText) {
                    return $response['body'];
                }
                if ($status === 204 || $response['body'] === '') {
                    return null;
                }

                try {
                    return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $error) {
                    throw new ConnectionException(
                        sprintf('%s %s answered %d with a body that is not JSON.', $method, $path, $status),
                        0,
                        $error,
                    );
                }
            }

            $decoded = json_decode($response['body'], true);
            /** @var array<string, mixed> $errorBody */
            $errorBody = is_array($decoded) ? $decoded : [];
            $retryAfter = self::parseRetryAfter($response['headers'], $errorBody);

            if (self::isRetryableStatus($status) && $attempt < $attemptLimit - 1) {
                $delay = self::retryDelay($status, $attempt, $retryAfter);
                if ($delay !== null) {
                    self::sleepSeconds($delay);
                    continue;
                }
            }

            throw SeatLayerException::fromResponse(
                $status,
                $errorBody,
                $response['headers']['x-request-id'] ?? null,
                $retryAfter ?? 1.0,
            );
        }

        throw $lastError ?? new ConnectionException('Request failed with no attempts made.');
    }

    /** @param array<string, mixed>|null $query */
    public function get(string $path, ?array $query = null): mixed
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * GET a text body, such as a CSV export, and return it as sent, without JSON decoding.
     *
     * @param array<string, mixed>|null $query
     */
    public function getText(string $path, ?array $query = null): string
    {
        $body = $this->performRequest('GET', $path, $query, null, false, null, null, true);

        return is_string($body) ? $body : '';
    }

    /** @param array<string, mixed>|null $body */
    public function post(string $path, ?array $body = null, ?string $idempotencyKey = null): mixed
    {
        return $this->performRequest('POST', $path, null, $body, false, $idempotencyKey);
    }

    /**
     * POST a JSON object without automatic retries, including `{}` when empty.
     *
     * @param array<string, mixed> $body
     */
    public function postObject(string $path, array $body = [], ?string $idempotencyKey = null): mixed
    {
        return $this->performRequest('POST', $path, null, (object) $body, false, $idempotencyKey);
    }

    /** @param array<string, mixed>|null $body */
    public function postWithHeaderReplay(
        string $path,
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): mixed {
        return $this->performRequest('POST', $path, null, $body, true, $idempotencyKey);
    }

    /**
     * POST a JSON object with exact response replay, including `{}` when empty.
     *
     * @param array<string, mixed> $body
     */
    public function postObjectWithHeaderReplay(
        string $path,
        array $body = [],
        ?string $idempotencyKey = null,
    ): mixed {
        return $this->performRequest('POST', $path, null, (object) $body, true, $idempotencyKey);
    }

    /**
     * Execute a non-POST mutation backed by the API's exact response replay.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed>|null $query
     */
    public function mutationWithHeaderReplay(
        string $method,
        string $path,
        ?array $body = null,
        ?string $idempotencyKey = null,
        ?array $query = null,
    ): mixed {
        return $this->performRequest($method, $path, $query, $body, true, $idempotencyKey);
    }

    /** @param array<string, mixed> $body */
    public function put(string $path, array $body): mixed
    {
        return $this->performRequest('PUT', $path, null, $body, false, null);
    }

    /**
     * PUT a JSON object without automatic retries, including `{}` when empty.
     *
     * @param array<string, mixed> $body
     */
    public function putObject(string $path, array $body = []): mixed
    {
        return $this->performRequest('PUT', $path, null, (object) $body, false, null);
    }

    /** Upload raw poster bytes without JSON/base64 transformation. */
    public function putBinary(string $path, string $bytes, string $contentType): mixed
    {
        $allowed = ['image/png', 'image/jpeg', 'image/webp', 'application/octet-stream'];
        if (!in_array($contentType, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported poster content type: ' . $contentType);
        }

        return $this->performRequest('PUT', $path, null, $bytes, false, null, $contentType);
    }

    /** @param array<string, mixed> $body */
    public function patch(string $path, array $body): mixed
    {
        return $this->performRequest('PATCH', $path, null, $body, false, null);
    }

    /**
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $body
     */
    public function delete(string $path, ?array $query = null, ?array $body = null): mixed
    {
        return $this->performRequest('DELETE', $path, $query, $body, false, null);
    }

    /** Percent-encode a path segment, including slashes. */
    public static function encode(string $segment): string
    {
        return rawurlencode($segment);
    }

    /**
     * @param array<string, string> $headers
     * @param bool $resendable whether the request is safe to send twice
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private function send(string $method, string $url, array $headers, ?string $payload, bool $resendable): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $payload, $this->timeout);
        }

        $handle = $this->curlHandle();
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int) ceil($this->timeout),
            // Every encoding this curl can read, so long lists travel compressed.
            CURLOPT_ENCODING => '',
            // curl sends a request again on its own when a kept connection turns out to
            // be closed. Only one that is safe to send twice may use a kept connection.
            CURLOPT_FRESH_CONNECT => !$resendable,
            CURLOPT_HTTPHEADER => array_map(
                static fn (string $name, string $value): string => $name . ': ' . $value,
                array_keys($headers),
                array_values($headers),
            ),
            CURLOPT_HEADERFUNCTION => static function ($_handle, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        // A cut error answer still has its status, which says more than the cut does.
        $cutError = curl_errno($handle) === CURLE_PARTIAL_FILE && $status >= 400;
        if ($body === false && !$cutError) {
            throw new ConnectionException(
                sprintf('Request to %s %s failed: %s', $method, $url, curl_error($handle)),
            );
        }

        return ['status' => $status, 'body' => is_string($body) ? $body : '', 'headers' => $responseHeaders];
    }

    /** One handle for the client's life: opening a TLS connection costs more than most reads. */
    private function curlHandle(): \CurlHandle
    {
        // A forked worker must not write to its parent's connection.
        if ($this->curl !== null && $this->curlProcess === getmypid()) {
            curl_reset($this->curl);

            return $this->curl;
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new ConnectionException('Could not initialise a curl handle.');
        }
        $this->curl = $handle;
        $this->curlProcess = (int) getmypid();

        return $handle;
    }

    /**
     * Retry only what is safe to retry. 429 and 5xx are transient by definition;
     * a 4xx is the API saying the request itself is wrong, and retrying it only
     * burns rate-limit budget and delays the error the caller needs to see.
     */
    private static function isRetryableStatus(int $status): bool
    {
        return $status === 429 || $status === 408 || ($status >= 500 && $status < 600);
    }

    /**
     * Exponential with full jitter, so a fleet of workers limited at the same moment
     * does not retry in lockstep and re-limit itself.
     */
    private static function jitterSeconds(int $attempt): float
    {
        return (mt_rand() / mt_getrandmax()) * min(8.0, 0.25 * (2 ** $attempt));
    }

    /**
     * How long to wait before the next attempt, or null when the server asked for more
     * than the client waits: an earlier attempt could not succeed.
     */
    private static function retryDelay(int $status, int $attempt, ?float $retryAfter): ?float
    {
        if ($retryAfter === null) {
            return $status === 429 ? 1.0 : self::jitterSeconds($attempt);
        }
        $longest = $status === 429 ? self::MAX_RATE_LIMIT_WAIT : self::MAX_UNAVAILABLE_WAIT;

        return $retryAfter <= $longest ? $retryAfter : null;
    }

    private static function sleepSeconds(float $seconds): void
    {
        usleep((int) round($seconds * 1_000_000));
    }

    /**
     * Seconds the server asked for, or null when it did not say.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    private static function parseRetryAfter(array $headers, array $body): ?float
    {
        $header = $headers['retry-after'] ?? null;
        if ($header !== null && is_numeric($header) && (float) $header >= 0) {
            return (float) $header;
        }
        // Fall back to the JSON field for routes that predate the headers.
        $field = $body['retryAfterSeconds'] ?? null;

        return (is_int($field) || is_float($field)) && $field >= 0 ? (float) $field : null;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
