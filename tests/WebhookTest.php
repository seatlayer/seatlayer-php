<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SeatLayer\Webhook;
use SeatLayer\WebhookVerificationException;

/** Webhook verification — the piece integrations most often get wrong. */
final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private function sign(string $payload, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $payload, $secret);
    }

    public function testAcceptsCorrectlySignedDelivery(): void
    {
        $payload = (string) json_encode(['type' => 'booking.created', 'occurrenceId' => 'occ_1']);
        $event = Webhook::verify($payload, $this->sign($payload), self::SECRET);
        self::assertSame('booking.created', $event['type']);
    }

    public function testRejectsReserialisedBody(): void
    {
        // The classic integration bug: re-encoding the decoded body reorders keys
        // and the bytes no longer match what was signed.
        $original = '{"a":1,"b":2}';
        $reserialised = json_encode(json_decode('{"b":2,"a":1}', true));

        $this->expectException(WebhookVerificationException::class);
        Webhook::verify((string) $reserialised, $this->sign($original), self::SECRET);
    }

    public function testRejectsWrongSecret(): void
    {
        $payload = '{"ok":true}';
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/did not match/');
        Webhook::verify($payload, $this->sign($payload, 'whsec_other'), self::SECRET);
    }

    public function testRejectsMissingHeader(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/Missing X-SeatLayer-Signature/');
        Webhook::verify('{}', null, self::SECRET);
    }

    public function testRejectsUnknownScheme(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/Unsupported signature format/');
        Webhook::verify('{}', 'md5=abc', self::SECRET);
    }

    public function testRejectsTruncatedSignature(): void
    {
        $payload = '{"ok":true}';
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify($payload, substr($this->sign($payload), 0, 20), self::SECRET);
    }

    public function testRequiresSecret(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/signing secret is required/');
        Webhook::verify('{}', $this->sign('{}'), '');
    }

    public function testReportsVerifiedButUnparseableBodyDistinctly(): void
    {
        $payload = 'not json';
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/not valid JSON/');
        Webhook::verify($payload, $this->sign($payload), self::SECRET);
    }

    private function signTimed(string $payload, int $sentAt, string $secret = self::SECRET): string
    {
        return "t={$sentAt},v1=" . hash_hmac('sha256', "{$sentAt}.{$payload}", $secret);
    }

    public function testTimedAcceptsADeliverySentNow(): void
    {
        $payload = '{"occurrenceId":"occ_1","name":"Zoë"}';
        $header = $this->signTimed($payload, time() - 240);
        self::assertSame('Zoë', Webhook::verifyTimed($payload, $header, self::SECRET)['name']);
        // A signature version added to the header later must not stop today's check.
        self::assertSame('Zoë', Webhook::verifyTimed($payload, $header . ',v2=abc', self::SECRET)['name']);
    }

    public function testTimedAcceptsAnOlderDeliveryInAWiderWindow(): void
    {
        $payload = '{"occurrenceId":"occ_1"}';
        $header = $this->signTimed($payload, time() - 400);
        self::assertSame('occ_1', Webhook::verifyTimed($payload, $header, self::SECRET, 600)['occurrenceId']);
    }

    #[DataProvider('refusedDeliveries')]
    public function testTimedRefuses(int $sentAt, int $claimedAt, string $body, string $secret, string $message): void
    {
        $header = str_replace("t={$sentAt},", "t={$claimedAt},", $this->signTimed('{"ok":true}', $sentAt));
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches($message);
        Webhook::verifyTimed($body, $header, $secret);
    }

    /** @return array<string, array{int, int, string, string, string}> */
    public static function refusedDeliveries(): array
    {
        $now = time();
        $body = '{"ok":true}';

        return [
            'an old delivery sent again' => [$now - 400, $now - 400, $body, self::SECRET, '/more than 300 seconds/'],
            'a time in the future' => [$now + 400, $now + 400, $body, self::SECRET, '/more than 300 seconds/'],
            'a changed time' => [$now - 4000, $now, $body, self::SECRET, '/did not match/'],
            'a changed body' => [$now, $now, $body . ' ', self::SECRET, '/did not match/'],
            'another secret' => [$now, $now, $body, 'whsec_other', '/did not match/'],
        ];
    }

    #[DataProvider('unreadableHeaders')]
    public function testTimedRefusesAMissingOrMalformedHeader(?string $header): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessageMatches('/Missing|Unsupported/');
        Webhook::verifyTimed('{}', $header, self::SECRET);
    }

    /** @return array<string, array{?string}> */
    public static function unreadableHeaders(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'the other header' => ['sha256=abc'],
            'not hex' => ['t=1,v1=xyz'],
            'no time' => ['v1=' . str_repeat('a', 64)],
        ];
    }
}
