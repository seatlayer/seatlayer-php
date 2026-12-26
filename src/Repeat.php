<?php

declare(strict_types=1);

namespace SeatLayer;

/**
 * When a call goes out again, and how long it waits first.
 *
 * Kept apart from the transport so the rules can be read in one place. Every
 * SeatLayer server SDK follows the same ones. The cases say what sending a call
 * again can do.
 *
 * @internal
 */
enum Repeat
{
    /** Nothing. A read changes nothing. */
    case Read;

    /** Nothing. The API answers a known `Idempotency-Key` with the first answer. */
    case Replay;

    /**
     * Nothing. The request itself names what it did: a `bookingRef`, a hold's own
     * key, the hold to release.
     */
    case Safe;

    /** It could happen twice, so it is sent again only when the API certainly did not act on it. */
    case Once;

    /**
     * The first try of a read gets this long, then a second one goes out with the
     * full time limit. A server that is just starting can keep one request waiting
     * for many seconds while it answers the next one at once.
     */
    public const FIRST_READ_TIMEOUT = 5.0;

    /** A try with less time than this left is not worth starting. */
    public const SHORTEST_TRY = 1.0;

    /** The wait before the second try, in seconds. It doubles with every further try. */
    private const FIRST_WAIT = 0.5;
    private const LONGEST_BACKOFF = 8.0;

    /** A rate limit that names no wait. */
    private const RATE_LIMIT_WAIT = 1.0;

    /**
     * The longest Retry-After the client sleeps through on its own, in seconds. A
     * rate-limit window rolls over within a minute. A longer wait goes back to the
     * caller as the error, which carries the number, instead of blocking a request
     * handler for it.
     */
    private const MAX_RATE_LIMIT_WAIT = 60.0;
    private const MAX_UNAVAILABLE_WAIT = 10.0;

    /**
     * 429 and 5xx are transient by definition. A 4xx is the API saying the request
     * itself is wrong, and sending it again only delays the error the caller needs
     * to see.
     */
    public static function isWorthwhile(int $status): bool
    {
        return $status === 429 || $status === 408 || ($status >= 500 && $status < 600);
    }

    /** The wait after this many tries that got no usable answer. */
    public static function failureWait(int $failures): float
    {
        return self::withJitter(self::backoff($failures));
    }

    /**
     * The wait after an answer that may be tried again, or null when the API asked
     * for more than the client waits.
     */
    public static function answerWait(int $status, int $failures, ?float $retryAfter): ?float
    {
        $own = self::backoff($failures);
        if ($retryAfter === null) {
            return self::withJitter($status === 429 ? max(self::RATE_LIMIT_WAIT, $own) : $own);
        }
        if ($retryAfter > ($status === 429 ? self::MAX_RATE_LIMIT_WAIT : self::MAX_UNAVAILABLE_WAIT)) {
            return null;
        }

        return self::withJitter(max($retryAfter, $own));
    }

    /**
     * True only when the request certainly never went out. An unknown failure is not
     * that. The code is the curl error number.
     */
    public static function neverSent(ConnectionException $failure): bool
    {
        return in_array($failure->getCode(), [
            CURLE_COULDNT_RESOLVE_PROXY,
            CURLE_COULDNT_RESOLVE_HOST,
            CURLE_COULDNT_CONNECT,
            CURLE_SSL_CONNECT_ERROR,
        ], true);
    }

    private static function backoff(int $failures): float
    {
        return min(self::LONGEST_BACKOFF, self::FIRST_WAIT * 2 ** ($failures - 1));
    }

    /**
     * Up to a quarter longer, at most a second, so clients that failed at the same
     * moment do not come back at the same moment.
     */
    private static function withJitter(float $seconds): float
    {
        return $seconds + (mt_rand() / mt_getrandmax()) * min($seconds / 4, 1.0);
    }
}
