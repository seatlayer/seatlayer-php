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
 *
 * @internal Not part of the public API: use {@see SeatLayer}, and its `request()` for a route this
 *     SDK does not wrap.
 */
final class HttpClient
{
    /** This package's version, sent in the User-Agent. A test keeps it equal to the changelog. */
    public const VERSION = '1.0.0';

    public const DEFAULT_BASE_URL = 'https://api.seatlayer.io';

    /** The most times one call is sent, the first included. */
    public const DEFAULT_MAX_RETRIES = 5;

    /** The time limit of one try, in seconds. The first try of a read gets at most 5. */
    public const DEFAULT_TIMEOUT = 30.0;

    /** The time limit of the whole call, with every try and wait, in seconds. */
    public const DEFAULT_TOTAL_TIMEOUT = 60.0;

    /** Opening a connection takes well under a second; one that takes this long will not open. */
    private const CONNECT_TIMEOUT = 10.0;

    /** The API's own charset for Idempotency-Key. */
    private const IDEMPOTENCY_KEY_PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    public readonly string $baseUrl;

    /** `live`, `test`, or `unknown`, derived from the key prefix. */
    public readonly string $mode;

    /** @var null|callable(string, string, array<string, string>, ?string, float): array{status:int, body:string, headers:array<string,string>} */
    private $transport;

    /** Kept between requests, because it holds the open connection. */
    private ?\CurlHandle $curl = null;

    private int $curlProcess = 0;

    private readonly float $totalTimeout;

    /** A rate-limit wait adds to the default total time limit, never to one the caller chose. */
    private readonly bool $waitsOutRateLimits;

    /**
     * @param int $maxRetries The most times one call is sent, the first included; 1 turns repeats off.
     * @param float $timeout The time limit of one try, in seconds. The first try of a read gets at most 5.
     * @param null|float $totalTimeout The time limit of the whole call, with every try and wait: 60 seconds,
     *     or `$timeout` when that is longer. Only the wait a 429 asks for may go past that default; a limit
     *     you set is never passed.
     * @param null|callable(string, string, array<string, string>, ?string, float): array{status:int, body:string, headers:array<string,string>} $transport
     */
    public function __construct(
        private readonly string $secretKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
        ?callable $transport = null,
        ?float $totalTimeout = null,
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
        $this->totalTimeout = $totalTimeout ?? max(self::DEFAULT_TOTAL_TIMEOUT, $timeout);
        $this->waitsOutRateLimits = $totalTimeout === null;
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
     * Send a raw request.
     *
     * A read is sent again when it fails. A change is sent once, because the SDK
     * cannot know that an unknown operation is safe to repeat.
     *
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
        $repeat = in_array(strtoupper($method), ['GET', 'HEAD'], true) ? Repeat::Read : Repeat::Once;

        return $this->performRequest($method, $path, $query, $body, $repeat, $idempotencyKey);
    }

    /**
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|object|string|null $body
     * @param null|bool $repeated set to whether the request was sent more than once
     */
    private function performRequest(
        string $method,
        string $path,
        ?array $query,
        array|object|string|null $body,
        Repeat $repeat,
        ?string $idempotencyKey,
        ?string $contentType = null,
        bool $rawText = false,
        ?bool &$repeated = null,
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

        $replayKey = null;
        if ($repeat === Repeat::Replay || ($repeat !== Repeat::Read && $idempotencyKey !== null)) {
            $key = $idempotencyKey ?? self::uuidV4();
            self::assertValidIdempotencyKey($key);
            // Set once before the loop, so every try carries one key.
            $headers['Idempotency-Key'] = $key;
            $replayKey = $repeat === Repeat::Replay ? $key : null;
        }

        $totalTries = max(1, $this->maxRetries);
        $deadline = self::now() + $this->totalTimeout;
        // Tries that got no usable answer. An answer that the first try is still running
        // is not one.
        $failures = 0;
        $stillRunning = 0;
        $crashed = null;
        for ($sent = 1; ; $sent++) {
            $repeated = $sent > 1;
            $lastTry = $failures >= $totalTries - 1;
            $limit = min($this->timeout, max(0.001, $deadline - self::now()));
            // A long download is not cut short: it is being answered.
            if ($repeat === Repeat::Read && $sent === 1 && !$lastTry && !$rawText) {
                $limit = min($limit, Repeat::FIRST_READ_TIMEOUT);
            }

            $rateLimited = false;
            try {
                $response = $this->send($method, $url, $headers, $payload, $limit, $repeat !== Repeat::Once);
            } catch (ConnectionException $error) {
                $response = $error;
            }
            if ($response instanceof ConnectionException) {
                $failure = $response;
                $failures++;
                $again = !$lastTry && ($repeat !== Repeat::Once || Repeat::neverSent($failure));
                $wait = $again ? Repeat::failureWait($failures) : null;
            } else {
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
                        $failure = new ConnectionException(
                            sprintf('%s %s answered %d with a body that is not JSON.', $method, $path, $status),
                            0,
                            $error,
                        );
                        $failure->idempotencyKey = $replayKey;
                        throw $failure;
                    }
                }

                $decoded = json_decode($response['body'], true);
                /** @var array<string, mixed> $errorBody */
                $errorBody = is_array($decoded) ? $decoded : [];
                $retryAfter = self::parseRetryAfter($response['headers'], $errorBody);
                $failure = SeatLayerException::fromResponse(
                    $status,
                    $errorBody,
                    $response['headers']['x-request-id'] ?? null,
                    $retryAfter ?? 1.0,
                );

                if (
                    $repeat === Repeat::Replay
                    && $status === 409
                    && $failure->errorCode === 'idempotency_in_progress'
                ) {
                    // An earlier try is still running, and its answer will be this call's
                    // answer. After a 500 nothing is running any more: the 500 is the news.
                    if ($crashed !== null) {
                        throw $crashed;
                    }
                    $wait = Repeat::answerWait($status, min(++$stillRunning, 4), $retryAfter);
                } else {
                    $failures++;
                    if ($status === 500) {
                        $crashed = $failure;
                    }
                    $rateLimited = $status === 429;
                    $again = !$lastTry && Repeat::isWorthwhile($status)
                        // A refused call did nothing. After any other failure a call that
                        // could happen twice is not repeated.
                        && ($repeat !== Repeat::Once || $rateLimited)
                        // The API knows when even the same key must not be sent again.
                        && !($repeat === Repeat::Replay && ($errorBody['retryable'] ?? null) === false);
                    $wait = $again ? Repeat::answerWait($status, $failures, $retryAfter) : null;
                }
            }
            $failure->idempotencyKey = $replayKey;

            if ($wait === null) {
                throw $failure;
            }
            if ($rateLimited && $this->waitsOutRateLimits) {
                $deadline += $wait;
            } elseif ($deadline - self::now() - $wait < Repeat::SHORTEST_TRY) {
                throw $failure;
            }
            usleep((int) round($wait * 1_000_000));
        }
    }

    /** Seconds on a clock that never jumps. */
    private static function now(): float
    {
        return hrtime(true) / 1e9;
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
        $body = $this->performRequest('GET', $path, $query, null, Repeat::Read, null, null, true);

        return is_string($body) ? $body : '';
    }

    /** @param array<string, mixed>|null $body */
    public function post(string $path, ?array $body = null, ?string $idempotencyKey = null): mixed
    {
        return $this->performRequest('POST', $path, null, $body, Repeat::Once, $idempotencyKey);
    }

    /**
     * POST a JSON object without automatic retries, including `{}` when empty.
     *
     * @param array<string, mixed> $body
     */
    public function postObject(string $path, array $body = [], ?string $idempotencyKey = null): mixed
    {
        return $this->performRequest('POST', $path, null, (object) $body, Repeat::Once, $idempotencyKey);
    }

    /** @param array<string, mixed>|null $body */
    public function postWithHeaderReplay(
        string $path,
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): mixed {
        return $this->performRequest('POST', $path, null, $body, Repeat::Replay, $idempotencyKey);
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
        return $this->performRequest('POST', $path, null, (object) $body, Repeat::Replay, $idempotencyKey);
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
        return $this->performRequest($method, $path, $query, $body, Repeat::Replay, $idempotencyKey);
    }

    /**
     * POST a mutation whose body names what it does, so the API does it once however
     * often it arrives. `$repeated` is set to whether it was sent more than once: the
     * answer may then be about the earlier try.
     *
     * @internal
     *
     * @param array<string, mixed> $body
     */
    public function postSafeToRepeat(
        string $path,
        array $body,
        ?string $idempotencyKey = null,
        ?bool &$repeated = null,
    ): mixed {
        return $this->performRequest(
            'POST',
            $path,
            null,
            $body,
            Repeat::Safe,
            $idempotencyKey,
            repeated: $repeated,
        );
    }

    /** @param array<string, mixed> $body */
    public function put(string $path, array $body): mixed
    {
        return $this->performRequest('PUT', $path, null, $body, Repeat::Once, null);
    }

    /**
     * PUT a JSON object without automatic retries, including `{}` when empty.
     *
     * @param array<string, mixed> $body
     */
    public function putObject(string $path, array $body = []): mixed
    {
        return $this->performRequest('PUT', $path, null, (object) $body, Repeat::Once, null);
    }

    /** Upload raw poster bytes without JSON/base64 transformation. */
    public function putBinary(string $path, string $bytes, string $contentType): mixed
    {
        $allowed = ['image/png', 'image/jpeg', 'image/webp', 'application/octet-stream'];
        if (!in_array($contentType, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported poster content type: ' . $contentType);
        }

        return $this->performRequest('PUT', $path, null, $bytes, Repeat::Once, null, $contentType);
    }

    /** @param array<string, mixed> $body */
    public function patch(string $path, array $body): mixed
    {
        return $this->performRequest('PATCH', $path, null, $body, Repeat::Once, null);
    }

    /**
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $body
     */
    public function delete(string $path, ?array $query = null, ?array $body = null): mixed
    {
        return $this->performRequest('DELETE', $path, $query, $body, Repeat::Once, null);
    }

    /** Percent-encode a path segment, including slashes. */
    public static function encode(string $segment): string
    {
        return rawurlencode($segment);
    }

    /**
     * @param array<string, string> $headers
     * @param float $limit the time limit of this try, in seconds
     * @param bool $resendable whether the request is safe to send twice
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private function send(
        string $method,
        string $url,
        array $headers,
        ?string $payload,
        float $limit,
        bool $resendable,
    ): array {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $payload, $limit);
        }

        $handle = $this->curlHandle();
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ceil($limit * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) (self::CONNECT_TIMEOUT * 1000),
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
            $error = curl_errno($handle);
            // A time-out before the connection stood is a failed connection.
            if ($error === CURLE_OPERATION_TIMEOUTED && curl_getinfo($handle, CURLINFO_PRETRANSFER_TIME) <= 0) {
                $error = CURLE_COULDNT_CONNECT;
            }
            // A kept connection can die without a word, and curl would go on using it: over
            // HTTP/2 a time-out ends only the request. The next one starts on a new connection.
            $this->curl = null;
            throw new ConnectionException(
                sprintf('Request to %s %s failed: %s', $method, $url, curl_error($handle)),
                $error,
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

    /** @internal */
    public static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
