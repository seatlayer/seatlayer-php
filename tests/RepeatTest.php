<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SeatLayer\ConnectionException;
use SeatLayer\RateLimitException;
use SeatLayer\Repeat;
use SeatLayer\SeatLayer;
use SeatLayer\SeatLayerException;

/** When a call goes out again while the API is slow or away, and when it must not. */
final class RepeatTest extends TestCase
{
    private const AWAY = [503, ['error' => 'unavailable']];
    private const RUNNING = [409, ['error' => 'idempotency_in_progress'], '1'];
    private const DONE = [200, ['ok' => true]];
    private const HELD = [201, ['ok' => true, 'holdId' => 'h_1']];

    /** curl's number for an answer that never came. */
    private const LOST = CURLE_GOT_NOTHING;
    private const REFUSED = CURLE_COULDNT_CONNECT;

    /** @var list<array{key: ?string, body: mixed, limit: float}> */
    private array $sent = [];

    protected function setUp(): void
    {
        Waits::$seconds = [];
    }

    /**
     * A client whose tries get these answers: a curl error number, or status, body and Retry-After.
     *
     * @param list<int|array{0: int, 1: mixed, 2?: string}> $answers
     */
    private function sdk(array $answers, int $maxRetries = 5, ?float $totalTimeout = null): SeatLayer
    {
        $this->sent = [];
        $transport = function (
            string $method,
            string $url,
            array $headers,
            ?string $payload,
            float $limit,
        ) use (&$answers): array {
            $this->sent[] = [
                'key' => $headers['Idempotency-Key'] ?? null,
                'body' => $payload === null ? null : json_decode($payload, true),
                'limit' => round($limit),
            ];
            $answer = array_shift($answers);
            self::assertNotNull($answer, 'more requests than scripted answers');
            if (is_int($answer)) {
                throw new ConnectionException('no answer', $answer);
            }

            return [
                'status' => $answer[0],
                'body' => (string) json_encode($answer[1]),
                'headers' => isset($answer[2]) ? ['retry-after' => $answer[2]] : [],
            ];
        };

        return new SeatLayer('sk_test_abc', maxRetries: $maxRetries, transport: $transport, totalTimeout: $totalTimeout);
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $class
     * @return T
     */
    private static function thrown(string $class, callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);

            return $error;
        }
        self::fail("expected {$class}");
    }

    public function testAReadOutlastsAShortOutage(): void
    {
        $this->sdk([self::AWAY, self::REFUSED, self::LOST, self::AWAY, self::DONE])->events->list();

        self::assertCount(5, $this->sent);
        foreach ([0.5, 1.0, 2.0, 4.0] as $index => $least) {
            self::assertGreaterThanOrEqual($least, Waits::$seconds[$index]);
            self::assertLessThanOrEqual($least * 1.25, Waits::$seconds[$index]);
        }
    }

    public function testTheLastFailureComesBack(): void
    {
        $sdk = $this->sdk([self::AWAY, self::AWAY, self::AWAY, self::AWAY, [502, []]]);
        $error = self::thrown(SeatLayerException::class, static fn () => $sdk->events->list());

        self::assertSame(502, $error->status);
        self::assertCount(5, $this->sent);
    }

    public function testNoTryStartsWithoutTimeForIt(): void
    {
        $sdk = $this->sdk([self::AWAY], totalTimeout: 1.2);
        self::thrown(SeatLayerException::class, static fn () => $sdk->events->list());

        self::assertCount(1, $this->sent);
        self::assertSame([], Waits::$seconds);
    }

    public function testARateLimitMayPassTheDefaultTotalButNeverAChosenOne(): void
    {
        $this->sdk([[429, [], '60'], self::DONE])->events->list();
        self::assertGreaterThanOrEqual(60.0, Waits::$seconds[0]);

        $sdk = $this->sdk([[429, [], '60']], totalTimeout: 60.0);
        self::thrown(RateLimitException::class, static fn () => $sdk->events->list());
        self::assertCount(1, $this->sent);
    }

    public function testOnlyTheFirstTryOfAReadIsShort(): void
    {
        $this->sdk([self::LOST, self::DONE])->events->list();
        self::assertSame([5.0, 30.0], array_column($this->sent, 'limit'));

        $this->sdk([self::DONE], maxRetries: 1)->events->list();
        self::assertSame([30.0], array_column($this->sent, 'limit'));

        $sdk = $this->sdk([self::DONE, self::DONE]);
        $sdk->events->close('ev_1');
        $sdk->orders->exportEventOrdersCsv('ev_1');
        self::assertSame([30.0, 30.0], array_column($this->sent, 'limit'));
    }

    /** @return iterable<array{int|array{int, mixed}}> */
    public static function uncertainFailures(): iterable
    {
        yield [self::LOST];
        yield [CURLE_OPERATION_TIMEOUTED];
        yield [self::AWAY];
        yield [[500, []]];
        yield [[408, []]];
    }

    /** @param int|array{int, mixed} $answer */
    #[DataProvider('uncertainFailures')]
    public function testAChangeThatCouldHappenTwiceIsSentOnce(int|array $answer): void
    {
        $sdk = $this->sdk([$answer]);
        self::thrown(\RuntimeException::class, static fn () => $sdk->inventory->block('ev_1', ['A-1']));

        self::assertCount(1, $this->sent);
    }

    public function testAnyChangeIsSentAgainWhenTheApiDidNothing(): void
    {
        $this->sdk([self::REFUSED, [429, [], '1'], self::DONE])->inventory->block('ev_1', ['A-1']);

        self::assertCount(3, $this->sent);
    }

    public function testARealSocketThatRefuses(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $address = stream_socket_get_name($server, false);
        fclose($server);
        $sdk = new SeatLayer('sk_test_abc', "http://{$address}", maxRetries: 2);
        $error = self::thrown(ConnectionException::class, static fn () => $sdk->inventory->block('ev_1', ['A-1']));

        self::assertTrue(Repeat::neverSent($error));
        self::assertCount(1, Waits::$seconds);
    }

    public function testARefundWaitsForTheTryThatIsStillRunning(): void
    {
        $answers = [self::LOST, self::RUNNING, self::RUNNING, self::RUNNING, self::RUNNING, self::RUNNING, self::DONE];
        $this->sdk($answers)->orders->refundEventOrder('ev_1', 'ord_1');

        self::assertCount(7, $this->sent);
        self::assertIsString($this->sent[0]['key']);
        self::assertCount(1, array_unique(array_column($this->sent, 'key')));
        foreach (array_slice(Waits::$seconds, 1) as $wait) {
            self::assertGreaterThanOrEqual(1.0, $wait);
        }
    }

    public function testARefundGivesTheServerErrorBackNotTheKeyItLeftOpen(): void
    {
        $sdk = $this->sdk([[500, ['error' => 'internal']], self::RUNNING]);
        $error = self::thrown(SeatLayerException::class, static fn () => $sdk->orders->refundEventOrder('ev_1', 'ord_1'));

        self::assertSame([500, 'internal'], [$error->status, $error->errorCode]);
        self::assertCount(2, $this->sent);
    }

    public function testARefundIsNotSentAgainWhenTheApiSaysSo(): void
    {
        $sdk = $this->sdk([[502, ['error' => 'refund_unknown', 'retryable' => false]]]);
        self::thrown(SeatLayerException::class, static fn () => $sdk->orders->refundEventOrder('ev_1', 'ord_1'));

        self::assertCount(1, $this->sent);
    }

    public function testTheErrorNamesTheKeyOfARefund(): void
    {
        $sdk = $this->sdk([self::AWAY], maxRetries: 1);
        $error = self::thrown(SeatLayerException::class, static fn () => $sdk->orders->refundEventOrder('ev_1', 'ord_1'));
        self::assertIsString($error->idempotencyKey);
        self::assertSame($this->sent[0]['key'], $error->idempotencyKey);

        $sdk = $this->sdk([self::LOST], maxRetries: 1);
        $error = self::thrown(ConnectionException::class, static fn () => $sdk->orders->refundEventOrder('ev_1', 'ord_1'));
        self::assertIsString($error->idempotencyKey);
        self::assertSame($this->sent[0]['key'], $error->idempotencyKey);
    }

    public function testAHoldGoesOutAgainWithAKeyOfItsOwn(): void
    {
        $inventory = $this->sdk([self::LOST, self::HELD, self::HELD, self::AWAY, self::HELD])->inventory;
        self::assertSame('h_1', $inventory->hold('ev_1', labels: ['A-1'])['holdId']);
        $inventory->hold('ev_1', labels: ['A-1'], idempotencyKey: 'order-1');
        $inventory->holdBestAvailable('ev_1', 2);

        $keys = array_column(array_column($this->sent, 'body'), 'idempotencyKey');
        self::assertSame($keys[0], $keys[1]);
        self::assertSame($keys[3], $keys[4]);
        self::assertCount(3, array_unique($keys));
        self::assertSame([null, null, 'order-1', null, null], array_column($this->sent, 'key'));
    }

    public function testAHoldThatReplacesAnotherOneIsSentOnce(): void
    {
        $sdk = $this->sdk([self::LOST]);
        self::thrown(
            ConnectionException::class,
            static fn () => $sdk->inventory->hold('ev_1', labels: ['A-1'], replaceHoldId: 'h_0'),
        );

        self::assertSame([['labels' => ['A-1'], 'replaceHoldId' => 'h_0']], array_column($this->sent, 'body'));
    }

    public function testAReleaseGoesOutAgain(): void
    {
        $this->sdk([self::LOST, self::DONE])->inventory->release('ev_1', ['A-1'], 'h_1');

        self::assertSame($this->sent[0]['body'], $this->sent[1]['body']);
    }

    public function testABookingThatALostTryMadeStillNamesItsObjects(): void
    {
        $repeated = [200, ['ok' => true, 'booked' => [], 'alreadyBooked' => ['A-1']]];
        $inventory = $this->sdk([self::LOST, $repeated, $repeated])->inventory;

        self::assertSame(['A-1'], $inventory->boxOfficeBook('ev_1', ['A-1'], 'order-1')['booked']);
        // Without a lost try the answer is passed on as it is.
        self::assertSame([], $inventory->book('ev_1', labels: ['A-1'], bookingRef: 'order-1')['booked']);
    }

    /** @param \Closure(SeatLayer): array<string, mixed> $call */
    #[DataProvider('callsWithAnActionId')]
    public function testASeasonOrRunBookingGoesOutAgainUnderItsActionId(\Closure $call): void
    {
        $call($this->sdk([self::LOST, [503, ['error' => 'temporarily_unavailable']], self::DONE]));

        self::assertCount(3, $this->sent);
        self::assertSame($this->sent[0]['body'], $this->sent[1]['body']);
        self::assertSame($this->sent[0]['body'], $this->sent[2]['body']);
    }

    /** @return array<string, array{\Closure(SeatLayer): array<string, mixed>}> */
    public static function callsWithAnActionId(): array
    {
        return [
            'season booking' => [static fn (SeatLayer $sdk): array => $sdk->seasons
                ->bookSeasonHold('sea_1', 'sop_1', 'book-1', 'order-1')],
            'season cancel' => [static fn (SeatLayer $sdk): array => $sdk->seasons
                ->cancelSeasonBooking('sea_1', 'book-1', 'cancel-1', 'order-1', 'pa_1', 'release')],
            'renewal' => [static fn (SeatLayer $sdk): array => $sdk->seasons
                ->commitSeasonRenewalOffer('sea_1', 'sro_1', 'commit-1', 'order-1', 'order-1', 'pa_1')],
            'run booking' => [static fn (SeatLayer $sdk): array => $sdk->performanceGroups
                ->bookHold('pg_1', 'pgh_1', 'book-1', 'order-1')],
        ];
    }
}
