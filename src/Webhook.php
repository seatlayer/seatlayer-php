<?php

declare(strict_types=1);

namespace SeatLayer;

/**
 * Webhook signature verification.
 *
 * The most security-sensitive thing an integrator writes by hand, and the two
 * classic mistakes are both easy to make and silent:
 *
 *   1. verifying against a re-serialised body (json_encode of the decoded array),
 *      which changes bytes and fails — or worse, gets "fixed" by skipping
 *      verification entirely;
 *   2. comparing signatures with ==, which leaks the expected value through timing.
 *
 * So the SDK does it, takes the RAW body, and compares in constant time.
 */
final class Webhook
{
    /** Anything after `v1` is ignored, so a later signature version can be added to the header. */
    private const TIMED_SIGNATURE = '/\At=([0-9]{1,12}),v1=([0-9a-f]{64})(?:,|\z)/';

    /**
     * Verify a delivery and return its decoded payload.
     *
     * $payload must be the raw request body — in most frameworks that is
     * file_get_contents('php://input'), $request->getContent() in Symfony, or
     * $request->getContent() in Laravel. Never a decoded array re-encoded.
     *
     * NOTE ON REPLAY: this signature covers the body only, so a captured delivery
     * stays valid. verifyTimed() refuses an old one. With either, record each event's
     * `occurrenceId` and ignore repeats: SeatLayer sends an event again when your
     * endpoint did not answer.
     *
     * @return array<string, mixed>
     * @throws WebhookVerificationException when the delivery is not from SeatLayer
     */
    public static function verify(string $payload, ?string $signature, string $secret): array
    {
        if ($secret === '') {
            throw new WebhookVerificationException('A webhook signing secret is required.');
        }
        if ($signature === null || $signature === '') {
            throw new WebhookVerificationException('Missing X-SeatLayer-Signature header.');
        }

        $parts = explode('=', $signature, 2);
        if (count($parts) !== 2 || $parts[0] !== 'sha256' || $parts[1] === '') {
            throw new WebhookVerificationException(sprintf(
                'Unsupported signature format "%s"; expected "sha256=<hex>".',
                $signature,
            ));
        }

        return self::verified($payload, $payload, $parts[1], $secret);
    }

    /**
     * Verify a delivery by its timed signature, and refuse one sent too long ago.
     *
     * $timedSignature is the `X-SeatLayer-Timed-Signature` header, which every delivery
     * carries: $_SERVER['HTTP_X_SEATLAYER_TIMED_SIGNATURE'] ?? null. Call this instead of
     * verify(). A delivery more than $toleranceSeconds from your server's clock is refused, so
     * someone who captured one cannot send it again later. A retry by SeatLayer is signed anew,
     * so it passes.
     *
     * @return array<string, mixed>
     * @throws WebhookVerificationException when the delivery is not from SeatLayer, or is old
     */
    public static function verifyTimed(
        string $payload,
        ?string $timedSignature,
        string $secret,
        int $toleranceSeconds = 300,
    ): array {
        if ($secret === '') {
            throw new WebhookVerificationException('A webhook signing secret is required.');
        }
        if ($timedSignature === null || $timedSignature === '') {
            throw new WebhookVerificationException('Missing X-SeatLayer-Timed-Signature header.');
        }
        if (preg_match(self::TIMED_SIGNATURE, $timedSignature, $match) !== 1) {
            throw new WebhookVerificationException(sprintf(
                'Unsupported signature format "%s"; expected "t=<unix seconds>,v1=<hex>".',
                $timedSignature,
            ));
        }

        $event = self::verified($payload, $match[1] . '.' . $payload, $match[2], $secret);
        if (abs(time() - (int) $match[1]) > $toleranceSeconds) {
            throw new WebhookVerificationException(sprintf(
                "The delivery was sent more than %d seconds from this server's clock.",
                $toleranceSeconds,
            ));
        }

        return $event;
    }

    /**
     * The decoded payload, once $provided is the HMAC of $signed.
     *
     * @return array<string, mixed>
     */
    private static function verified(string $payload, string $signed, string $provided, string $secret): array
    {
        $expected = hash_hmac('sha256', $signed, $secret);
        // hash_equals is constant time and handles a length mismatch without
        // leaking which of the two failures occurred.
        if (!hash_equals($expected, $provided)) {
            throw new WebhookVerificationException('Webhook signature did not match.');
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new WebhookVerificationException(
                'Signature verified but the body is not valid JSON: ' . $error->getMessage(),
            );
        }

        if (!is_array($decoded)) {
            throw new WebhookVerificationException('Signature verified but the body is not a JSON object.');
        }

        /** @var array<string, mixed> */
        return $decoded;
    }
}
