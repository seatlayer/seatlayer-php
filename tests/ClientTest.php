<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\TestCase;
use SeatLayer\AuthException;
use SeatLayer\ConflictException;
use SeatLayer\RateLimitException;
use SeatLayer\SeatLayer;
use SeatLayer\SeatLayerException;
use SeatLayer\ValidationException;

/** Client behaviour: auth, idempotency, retry, error mapping. */
final class ClientTest extends TestCase
{
    /** @var list<array{method:string, url:string, headers:array<string,string>, body:?string}> */
    private array $calls = [];

    /**
     * Replay a queue of responses and record every request.
     *
     * @param list<array{status:int, body?:array<string,mixed>, headers?:array<string,string>}> $responses
     */
    private function client(array $responses, int $maxRetries = 3): SeatLayer
    {
        $this->calls = [];
        $queue = $responses;

        $transport = function (
            string $method,
            string $url,
            array $headers,
            ?string $payload,
            float $timeout,
        ) use (&$queue): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $payload];
            if ($queue === []) {
                self::fail('more requests than queued responses');
            }
            $next = array_shift($queue);

            return [
                'status' => $next['status'],
                'body' => (string) json_encode($next['body'] ?? []),
                'headers' => $next['headers'] ?? [],
            ];
        };

        return new SeatLayer('sk_test_abc', 'https://api.seatlayer.io', $maxRetries, 30.0, $transport);
    }

    /** @return array{method:string, url:string, headers:array<string,string>, body:?string} */
    private function call(int $index): array
    {
        self::assertArrayHasKey($index, $this->calls, "No request recorded at index {$index}");

        return $this->calls[$index];
    }

    // ---------- construction ----------

    public function testRejectsPublishableKeyByName(): void
    {
        // The pk_/sk_ mix-up is the most common first-run failure; a 401 three
        // round-trips later teaches nothing.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/publishable key/');
        new SeatLayer('pk_test_abc');
    }

    public function testRejectsNonSecretKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/sk_live_ or sk_test_/');
        new SeatLayer('nonsense');
    }

    public function testReportsKeyMode(): void
    {
        self::assertSame('test', (new SeatLayer('sk_test_abc'))->mode);
        self::assertSame('live', (new SeatLayer('sk_live_abc'))->mode);
    }

    // ---------- requests ----------

    public function testSendsBearerAuthAndParsesBody(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['meta' => ['key' => 'ev_1']]]]);
        $result = $sdk->events->retrieve('ev_1');

        self::assertSame('ev_1', $result['meta']['key']);
        self::assertSame('Bearer sk_test_abc', $this->call(0)['headers']['Authorization']);
        self::assertSame('https://api.seatlayer.io/v1/events/ev_1', $this->call(0)['url']);
    }

    public function testPercentEncodesPathParameters(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => []]]);
        $sdk->events->retrieve('ev/../admin');
        self::assertSame('https://api.seatlayer.io/v1/events/ev%2F..%2Fadmin', $this->call(0)['url']);
    }

    public function testEventConfigurationBindingRoutesAndBodies(): void
    {
        $binding = [
            'configuration' => ['id' => 'ec_touring', 'version' => 3],
            'revision' => 7,
            'changedBy' => 'api-key:key_1',
            'changedAt' => 123,
            'audit' => [[
                'id' => 'eca_1',
                'from' => null,
                'to' => ['id' => 'ec_touring', 'version' => 3],
                'revision' => 7,
                'actor' => 'api-key:key_1',
                'createdAt' => 123,
            ]],
        ];
        $sdk = $this->client([
            ['status' => 200, 'body' => $binding],
            ['status' => 200, 'body' => $binding],
            ['status' => 200, 'body' => [...$binding, 'configuration' => null, 'revision' => 8]],
        ]);

        $retrieved = $sdk->events->retrieveConfigurationBinding('ev / main');
        self::assertSame(['id' => 'ec_touring', 'version' => 3], $retrieved['audit'][0]['to']);
        $sdk->events->updateConfigurationBinding(
            'ev / main',
            6,
            ['id' => 'ec_touring', 'version' => 3],
        );
        $sdk->events->updateConfigurationBinding('ev / main', 7, null);

        $url = 'https://api.seatlayer.io/v1/events/ev%20%2F%20main/event-configuration';
        self::assertSame([$url, $url, $url], array_column($this->calls, 'url'));
        self::assertSame('GET', $this->call(0)['method']);
        self::assertSame([
            'expectedRevision' => 6,
            'configuration' => ['id' => 'ec_touring', 'version' => 3],
        ], json_decode((string) $this->call(1)['body'], true));
        self::assertSame([
            'expectedRevision' => 7,
            'configuration' => null,
        ], json_decode((string) $this->call(2)['body'], true));
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(1)['headers']);
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(2)['headers']);
    }

    public function testTemplateInstantiationUsesAnObjectBodyAndReplaysItsResponse(): void
    {
        $sdk = $this->client([
            ['status' => 429, 'body' => ['error' => 'rate_limited'], 'headers' => ['retry-after' => '0']],
            ['status' => 201, 'body' => ['meta' => ['id' => 'c_1']]],
        ]);
        $sdk->templates->instantiateTemplate('arena/standard');

        self::assertCount(2, $this->calls);
        self::assertSame(
            'https://api.seatlayer.io/v1/templates/arena%2Fstandard/instantiate',
            $this->call(0)['url'],
        );
        self::assertSame('{}', $this->call(0)['body']);
        self::assertSame(
            $this->call(0)['headers']['Idempotency-Key'],
            $this->call(1)['headers']['Idempotency-Key'],
        );
    }

    public function testTicketReleaseRoutesEncodeIdentifiersAndRemainSingleAttempt(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => ['releases' => []]],
            ['status' => 200, 'body' => ['releases' => []]],
            ['status' => 503, 'body' => ['error' => 'unavailable']],
        ]);
        $sdk->events->listTicketReleases('ev/1');
        $sdk->events->updateTicketReleases('ev/1', [[
            'id' => 'rel_1',
            'name' => 'Early',
            'price' => 2500,
            'action' => 'buy',
        ]]);

        try {
            $sdk->events->closeTicketRelease('ev/1', 'rel/1');
            self::fail('expected SeatLayerException');
        } catch (SeatLayerException) {
            self::assertCount(3, $this->calls);
            self::assertSame('GET', $this->call(0)['method']);
            self::assertSame('https://api.seatlayer.io/v1/events/ev%2F1/releases', $this->call(0)['url']);
            self::assertSame(
                ['releases' => [[
                    'id' => 'rel_1',
                    'name' => 'Early',
                    'price' => 2500,
                    'action' => 'buy',
                ]]],
                json_decode((string) $this->call(1)['body'], true),
            );
            self::assertSame(
                'https://api.seatlayer.io/v1/events/ev%2F1/releases/rel%2F1/close',
                $this->call(2)['url'],
            );
            self::assertArrayNotHasKey('Idempotency-Key', $this->call(2)['headers']);
        }
    }

    public function testIdempotencyKeyOnlyOnHeaderReplayMutations(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => []],
            ['status' => 201, 'body' => []],
            ['status' => 200, 'body' => ['holdId' => 'h_1']],
        ]);
        $sdk->events->list();
        $sdk->events->create('c_1');
        $sdk->inventory->hold('ev_1', ['A-1']);

        self::assertArrayNotHasKey('Idempotency-Key', $this->call(0)['headers']);
        self::assertMatchesRegularExpression(
            '/^[A-Za-z0-9._:-]{1,128}$/',
            $this->call(1)['headers']['Idempotency-Key'],
        );
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(2)['headers']);
    }

    public function testHonoursCallerSuppliedIdempotencyKey(): void
    {
        $sdk = $this->client([['status' => 201, 'body' => []]]);
        $sdk->events->create('c_1', idempotencyKey: 'order-42');
        self::assertSame('order-42', $this->call(0)['headers']['Idempotency-Key']);
    }

    public function testRejectsKeyTheApiWouldReject(): void
    {
        $sdk = $this->client([]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Invalid Idempotency-Key/');
        $sdk->events->create('c_1', idempotencyKey: 'has spaces');
    }

    public function testDropsNullQueryParameters(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => []]]);
        $sdk->charts->list(workspaceId: 'ws_1');
        self::assertSame('https://api.seatlayer.io/v1/charts?workspaceId=ws_1', $this->call(0)['url']);
    }

    public function testMapsTheFullPerformanceGroupLifecycle(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => ['performanceGroups' => [], 'nextCursor' => null]],
            ['status' => 201, 'body' => ['performanceGroup' => []]],
            ['status' => 200, 'body' => ['performanceGroup' => []]],
            ['status' => 204, 'body' => []],
            ['status' => 202, 'body' => ['lifecycleOperation' => ['terminal' => false]]],
            ['status' => 200, 'body' => ['lifecycleOperation' => ['terminal' => true]]],
            ['status' => 200, 'body' => ['lifecycleOperation' => []]],
            ['status' => 201, 'body' => ['token' => 'bsg_secret']],
            ['status' => 200, 'body' => ['sessions' => []]],
            ['status' => 200, 'body' => ['ok' => true]],
            ['status' => 200, 'body' => ['hold' => []]],
            ['status' => 202, 'body' => ['booking' => ['state' => 'book_pending']]],
            ['status' => 200, 'body' => ['booking' => ['state' => 'booked']]],
        ]);
        $groupKey = 'pg_a/b';

        $sdk->performanceGroups->list(workspaceId: 'ws_1', state: 'draft');
        $sdk->performanceGroups->create('Weekend run', ['ev_1', 'ev_2'], idempotencyKey: 'weekend-run-1');
        $sdk->performanceGroups->retrieve($groupKey);
        $sdk->performanceGroups->delete($groupKey);
        $sdk->performanceGroups->activate($groupKey, 1);
        $sdk->performanceGroups->close($groupKey, 2);
        $sdk->performanceGroups->retrieveLifecycle($groupKey, 'pga_1');
        $sdk->performanceGroups->createBuyerAccessSession($groupKey, 'https://tickets.example.test', true);
        $sdk->performanceGroups->listBuyerAccessSessions($groupKey, 25);
        $sdk->performanceGroups->revokeBuyerAccessSession($groupKey, 'pgbs_1');
        $sdk->performanceGroups->retrieveHold($groupKey, 'pgh_1');
        $sdk->performanceGroups->bookHold($groupKey, 'pgh_1', 'book_1', 'order_1');
        $sdk->performanceGroups->retrieveBooking($groupKey, 'book_1');

        $base = 'https://api.seatlayer.io/v1/performance-groups/pg_a%2Fb';
        self::assertSame('https://api.seatlayer.io/v1/performance-groups?workspaceId=ws_1&state=draft', $this->call(0)['url']);
        self::assertSame('weekend-run-1', $this->call(1)['headers']['Idempotency-Key']);
        self::assertSame($base, $this->call(2)['url']);
        self::assertSame('DELETE', $this->call(3)['method']);
        self::assertSame($base . '/activate', $this->call(4)['url']);
        self::assertSame($base . '/close', $this->call(5)['url']);
        self::assertSame($base . '/lifecycle/pga_1', $this->call(6)['url']);
        self::assertSame($base . '/buyer-access-sessions', $this->call(7)['url']);
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(7)['headers']);
        self::assertSame($base . '/buyer-access-sessions?limit=25', $this->call(8)['url']);
        self::assertSame($base . '/buyer-access-sessions/pgbs_1', $this->call(9)['url']);
        self::assertSame($base . '/holds/pgh_1', $this->call(10)['url']);
        self::assertSame($base . '/holds/pgh_1/book', $this->call(11)['url']);
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(11)['headers']);
        self::assertSame($base . '/bookings/book_1', $this->call(12)['url']);
    }

    // ---------- errors ----------

    public function testModeMismatchIsSelfExplaining(): void
    {
        $sdk = $this->client([['status' => 403, 'body' => ['error' => 'mode_mismatch']]]);
        try {
            $sdk->events->retrieve('ev_1');
            self::fail('expected AuthException');
        } catch (AuthException $error) {
            self::assertTrue($error->isModeMismatch());
        }
    }

    public function testConflictsAreExposedPerSeat(): void
    {
        $sdk = $this->client([[
            'status' => 409,
            'body' => ['error' => 'conflict', 'conflicts' => [['label' => 'A-1', 'status' => 'booked']]],
        ]]);
        try {
            $sdk->inventory->hold('ev_1', ['A-1']);
            self::fail('expected ConflictException');
        } catch (ConflictException $error) {
            self::assertSame([['label' => 'A-1', 'status' => 'booked']], $error->conflicts());
        }
    }

    public function testSoldOutIsABusinessOutcome(): void
    {
        $sdk = $this->client([['status' => 409, 'body' => ['error' => 'conflict', 'reason' => 'sold_out']]]);
        try {
            $sdk->inventory->holdBestAvailable('ev_1', 4);
            self::fail('expected ConflictException');
        } catch (ConflictException $error) {
            self::assertTrue($error->isSoldOut());
        }
    }

    public function testSurfacesRequestIdForSupport(): void
    {
        $sdk = $this->client(
            [['status' => 500, 'body' => ['error' => 'internal'], 'headers' => ['x-request-id' => 'req_9']]],
            maxRetries: 1,
        );
        try {
            $sdk->events->retrieve('ev_1');
            self::fail('expected exception');
        } catch (\SeatLayer\SeatLayerException $error) {
            self::assertSame('req_9', $error->requestId);
        }
    }

    public function testStableErrorContractPrefersCodeAndPreservesEvidence(): void
    {
        $sdk = $this->client([[
            'status' => 422,
            'body' => [
                'error' => 'validation_failed',
                'code' => 'invalid_expiry',
                'field' => 'expiresAt',
            ],
            'headers' => ['x-request-id' => 'req_contract'],
        ]], maxRetries: 1);

        try {
            $sdk->channels->createAccessLink('ev_1', 'ch_1', expiresAt: 1);
            self::fail('expected ValidationException');
        } catch (ValidationException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('invalid_expiry', $error->errorCode);
            self::assertSame('expiresAt', $error->body['field']);
            self::assertSame('req_contract', $error->requestId);
        }
    }

    public function testNonJsonServerErrorMapsToBaseApiError(): void
    {
        $this->calls = [];
        $transport = function (
            string $method,
            string $url,
            array $headers,
            ?string $payload,
            float $timeout,
        ): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $payload];

            return [
                'status' => 502,
                'body' => '<html>bad gateway</html>',
                'headers' => ['x-request-id' => 'req_proxy'],
            ];
        };
        $sdk = new SeatLayer('sk_test_abc', 'https://api.seatlayer.io', 1, 30.0, $transport);

        try {
            $sdk->events->retrieve('ev_1');
            self::fail('expected SeatLayerException');
        } catch (\SeatLayer\SeatLayerException $error) {
            self::assertSame(502, $error->status);
            self::assertSame('unknown_error', $error->errorCode);
            self::assertSame([], $error->body);
            self::assertSame('req_proxy', $error->requestId);
        }
    }

    // ---------- retry ----------

    public function testRetries429AndReusesIdempotencyKey(): void
    {
        $sdk = $this->client([
            ['status' => 429, 'body' => ['error' => 'rate_limited'], 'headers' => ['retry-after' => '0']],
            ['status' => 201, 'body' => ['ok' => true]],
        ]);
        $sdk->events->create('c_1');

        self::assertCount(2, $this->calls);
        // Same key on the retry, or the server would create two events.
        self::assertSame(
            $this->call(0)['headers']['Idempotency-Key'],
            $this->call(1)['headers']['Idempotency-Key'],
        );
    }

    public function testBulkRefundOfADateRetriesWithOneKey(): void
    {
        $sdk = $this->client([
            ['status' => 429, 'body' => ['error' => 'rate_limited'], 'headers' => ['retry-after' => '0']],
            ['status' => 202, 'body' => ['job' => ['jobId' => 'sbj_1']]],
        ]);
        $result = $sdk->seasons->refundSeasonPerformance('sea_1', 'ev_1', ['amount' => 'per_date']);

        self::assertSame(['job' => ['jobId' => 'sbj_1']], $result);
        self::assertCount(2, $this->calls);
        self::assertSame(
            $this->call(0)['headers']['Idempotency-Key'],
            $this->call(1)['headers']['Idempotency-Key'],
        );
    }

    public function testReadRetriesRemainEnabled(): void
    {
        $sdk = $this->client([
            ['status' => 429, 'body' => ['error' => 'rate_limited'], 'headers' => ['retry-after' => '0']],
            ['status' => 200, 'body' => ['meta' => ['key' => 'ev_1']]],
        ]);
        $sdk->events->retrieve('ev_1');

        self::assertCount(2, $this->calls);
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(0)['headers']);
        self::assertArrayNotHasKey('Idempotency-Key', $this->call(1)['headers']);
    }

    public function testBestAvailableBookingIsSingleAttemptWithoutIdempotencyHeader(): void
    {
        $sdk = $this->client([['status' => 503, 'body' => ['error' => 'unavailable']]]);

        try {
            $sdk->inventory->bookBestAvailable('ev_1', 2, 'order-42');
            self::fail('expected SeatLayerException');
        } catch (SeatLayerException) {
            self::assertCount(1, $this->calls);
            self::assertArrayNotHasKey('Idempotency-Key', $this->call(0)['headers']);
        }
    }

    public function testExplicitKeyOnUnsupportedMutationIsForwardedButDoesNotEnableRetries(): void
    {
        $sdk = $this->client([['status' => 503, 'body' => ['error' => 'unavailable']]]);

        try {
            $sdk->inventory->bookBestAvailable('ev_1', 2, 'order-42', idempotencyKey: 'retry-me');
            self::fail('expected SeatLayerException');
        } catch (SeatLayerException) {
            self::assertCount(1, $this->calls);
            self::assertSame('retry-me', $this->call(0)['headers']['Idempotency-Key']);
        }
    }

    public function testRawMutationIsSingleAttemptAndExplicitKeyDoesNotEnableRetries(): void
    {
        $sdk = $this->client([
            ['status' => 503, 'body' => ['error' => 'unavailable']],
            ['status' => 503, 'body' => ['error' => 'unavailable']],
        ]);

        try {
            $sdk->request('POST', '/v1/future-mutation', body: ['value' => 1]);
            self::fail('expected SeatLayerException');
        } catch (SeatLayerException) {
            self::assertCount(1, $this->calls);
            self::assertArrayNotHasKey('Idempotency-Key', $this->call(0)['headers']);
        }

        try {
            $sdk->request('POST', '/v1/future-mutation', body: ['value' => 1], idempotencyKey: 'retry-me');
            self::fail('expected SeatLayerException');
        } catch (SeatLayerException) {
            self::assertCount(2, $this->calls);
            self::assertSame('retry-me', $this->call(1)['headers']['Idempotency-Key']);
        }
    }

    public function testDoesNotRetryA4xx(): void
    {
        $sdk = $this->client([['status' => 422, 'body' => ['error' => 'invalid_slug']]]);
        try {
            $sdk->events->create('c_1');
            self::fail('expected ValidationException');
        } catch (ValidationException) {
            self::assertCount(1, $this->calls);
        }
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $sdk = $this->client([
            ['status' => 429, 'body' => [], 'headers' => ['retry-after' => '0']],
            ['status' => 429, 'body' => [], 'headers' => ['retry-after' => '0']],
        ], maxRetries: 2);

        try {
            $sdk->events->create('c_1');
            self::fail('expected RateLimitException');
        } catch (RateLimitException) {
            self::assertCount(2, $this->calls);
        }
    }

    public function testPrefersRetryAfterHeaderOverJsonField(): void
    {
        $sdk = $this->client([[
            'status' => 429,
            'body' => ['error' => 'rate_limited', 'retryAfterSeconds' => 99],
            'headers' => ['retry-after' => '0'],
        ]], maxRetries: 1);

        try {
            $sdk->events->retrieve('ev_1');
            self::fail('expected RateLimitException');
        } catch (RateLimitException $error) {
            self::assertSame(0.0, $error->retryAfterSeconds);
        }
    }

    // ---------- pagination ----------

    public function testListAllWalksPagesAndStops(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => ['charts' => [['id' => 'c_1'], ['id' => 'c_2']], 'nextCursor' => 'cur_1']],
            ['status' => 200, 'body' => ['charts' => [['id' => 'c_3']]]],
        ]);

        $seen = [];
        foreach ($sdk->charts->listAll(limit: 2) as $chart) {
            $seen[] = $chart['id'];
        }

        self::assertSame(['c_1', 'c_2', 'c_3'], $seen);
        self::assertCount(2, $this->calls);
        // Absent nextCursor terminates — a caller looping cannot spin forever.
        self::assertStringContainsString('cursor=cur_1', $this->call(1)['url']);
    }

    public function testListAllEventsSkipsPerEventCounts(): void
    {
        // Counts cost a server round-trip PER EVENT, which is exactly the cost
        // pagination was added to avoid.
        $sdk = $this->client([['status' => 200, 'body' => ['events' => []]]]);
        iterator_to_array($sdk->events->listAll());
        self::assertStringContainsString('counts=0', $this->call(0)['url']);
    }

    public function testEventsFilterBySeries(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => ['events' => []]],
            ['status' => 200, 'body' => ['events' => []]],
        ]);
        $sdk->events->list(limit: 10, seriesKey: 'ser a/b');
        iterator_to_array($sdk->events->listAll(seriesKey: 'ser_1'));

        self::assertSame('https://api.seatlayer.io/v1/events?limit=10&seriesKey=ser+a%2Fb', $this->call(0)['url']);
        self::assertSame('https://api.seatlayer.io/v1/events?counts=0&seriesKey=ser_1', $this->call(1)['url']);
    }

    public function testSinglePageKeepsCounts(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['events' => []]]]);
        $sdk->events->list(limit: 10);
        self::assertStringNotContainsString('counts=0', $this->call(0)['url']);
    }

    // ---------- sessions ----------

    public function testRefusesToMintWithoutExplicitCapabilities(): void
    {
        $sdk = $this->client([]);
        // The API defaults omission to view-only, but the SDK requires an explicit
        // grant so browser authority stays reviewable at the call site.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/capabilities is required/');
        $sdk->sessions->createManageSession('ev_1', 'https://box-office.example', []);
    }

    public function testMintsWithGivenCapabilities(): void
    {
        $sdk = $this->client([['status' => 201, 'body' => ['token' => 'mse_x']]]);
        $sdk->sessions->createManageSession('ev_1', 'https://box-office.example', ['event:view']);

        $body = json_decode((string) $this->call(0)['body'], true);
        self::assertSame(['event:view'], $body['capabilities']);
    }

    // ---------- charts / inventory ----------

    public function testChartUpdateSendsExpectedUpdatedAt(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['meta' => []]]]);
        $sdk->charts->update('c_1', ['version' => 1], 1234);

        $body = json_decode((string) $this->call(0)['body'], true);
        self::assertSame(1234, $body['expectedUpdatedAt']);
    }

    public function testExtendHoldPostsHoldId(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['ok' => true, 'expiresAt' => 123]]]);
        $sdk->inventory->extendHold('ev_1', 'h_9', 600000);

        self::assertSame('https://api.seatlayer.io/v1/events/ev_1/extend', $this->call(0)['url']);
        self::assertSame(
            ['holdId' => 'h_9', 'ttlMs' => 600000],
            json_decode((string) $this->call(0)['body'], true),
        );
    }

    public function testHoldCarriesChannelAuthority(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['holdId' => 'h_1']]]);
        $sdk->inventory->hold(
            'ev_1',
            labels: ['A-1'],
            channelIds: ['ch_partner'],
            ignoreChannelRestrictions: false,
            reason: 'partner checkout',
        );

        $body = json_decode((string) $this->call(0)['body'], true);
        self::assertIsArray($body);
        self::assertIsString($body['idempotencyKey']);
        unset($body['idempotencyKey']);
        self::assertSame([
            'labels' => ['A-1'],
            'channelIds' => ['ch_partner'],
            'ignoreChannelRestrictions' => false,
            'reason' => 'partner checkout',
        ], $body);
    }

    public function testExtendedInventoryContractsAreSentExactly(): void
    {
        $sdk = $this->client([
            ['status' => 200, 'body' => ['ok' => true]],
            ['status' => 200, 'body' => ['ok' => true]],
            ['status' => 200, 'body' => ['ok' => true, 'holdTtlMs' => null]],
        ]);

        $sdk->inventory->extendHold(
            'ev_1',
            'h_1',
            channelIds: ['ch_partner'],
            ignoreChannelRestrictions: true,
            reason: 'staff override',
        );
        $sdk->inventory->block('ev_1', ['A-1'], 1_800_000_000_000);
        $sdk->events->updateHoldTtl('ev_1', null);

        self::assertSame([
            'holdId' => 'h_1',
            'channelIds' => ['ch_partner'],
            'ignoreChannelRestrictions' => true,
            'reason' => 'staff override',
        ], json_decode((string) $this->call(0)['body'], true));
        self::assertSame(
            ['labels' => ['A-1'], 'releaseAt' => 1_800_000_000_000],
            json_decode((string) $this->call(1)['body'], true),
        );
        self::assertSame(
            ['holdTtlMs' => null],
            json_decode((string) $this->call(2)['body'], true),
        );
    }

    public function testEventMetadataChartUpdateAndPosterContracts(): void
    {
        $sdk = $this->client([
            ['status' => 201, 'body' => ['meta' => ['key' => 'ev_1']]],
            ['status' => 200, 'body' => ['ok' => true, 'updated' => true, 'meta' => []]],
            ['status' => 200, 'body' => ['meta' => ['key' => 'ev_1']]],
            ['status' => 200, 'body' => ['meta' => ['key' => 'ev_1']]],
        ]);

        $sdk->events->create(
            'c_1',
            description: 'Gala',
            endsAt: 1_800_000_000_000,
            timezone: 'Europe/London',
            locale: 'en-GB',
            posterAssetId: 'asset_1',
            mode: 'test',
            region: \SeatLayer\EventHostingRegion::WESTERN_EUROPE,
        );
        $sdk->events->updateChart('ev_1', true, 'accept allocation drop');
        $sdk->events->updatePoster('ev_1', "\x89PNG\r\n", 'image/png');
        $sdk->events->deletePoster('ev_1');

        $create = json_decode((string) $this->call(0)['body'], true);
        self::assertSame('Gala', $create['description']);
        self::assertSame('Europe/London', $create['timezone']);
        self::assertSame('test', $create['mode']);
        self::assertSame('western-europe', $create['region']);
        self::assertSame([
            'acknowledgeDroppedAssignments' => true,
            'reason' => 'accept allocation drop',
        ], json_decode((string) $this->call(1)['body'], true));
        self::assertSame("\x89PNG\r\n", $this->call(2)['body']);
        self::assertSame('image/png', $this->call(2)['headers']['Content-Type']);
        self::assertSame('DELETE', $this->call(3)['method']);
    }

    public function testHostedLinksSessionsAndDeliveryFiltersMatchPublicContract(): void
    {
        $sdk = $this->client([
            ['status' => 201, 'body' => ['link' => [], 'capability' => 'x']],
            ['status' => 201, 'body' => ['session' => ['id' => 'dse_1']]],
            ['status' => 200, 'body' => ['deliveries' => []]],
            ['status' => 200, 'body' => ['sessions' => []]],
            ['status' => 200, 'body' => ['ok' => true, 'channel' => []]],
        ]);

        $linkResult = $sdk->channels->createAccessLink(
            'ev/1',
            'ch/1',
            label: 'Partner',
            includePublic: false,
            maxRedemptions: 50,
            sessionTtlSeconds: 900,
        );
        $designerResult = $sdk->sessions->createDesignerSession(
            'ws_1',
            'c_1',
            'https://designer.example',
            authority: 'publish',
            mode: 'safe',
            canPublish: true,
            safeModeOptions: ['allowDeletingObjects' => false],
            features: ['tables' => true],
        );
        $sdk->webhooks->listDeliveries('wh_1', 25, 'failed', 1_800_000_000_000);
        $sdk->channels->listBuyerAccessSessions('ev_1', 20);
        $sdk->channels->archive('ev_1', 'ch_1', null, 'return to public');

        self::assertStringContainsString('/events/ev%2F1/channels/ch%2F1/access-links', $this->call(0)['url']);
        self::assertSame(50, json_decode((string) $this->call(0)['body'], true)['maxRedemptions']);
        $designerRequest = json_decode((string) $this->call(1)['body'], true);
        self::assertTrue($designerRequest['canPublish']);
        self::assertSame(['allowDeletingObjects' => false], $designerRequest['safeModeOptions']);
        self::assertSame('x', $linkResult['capability']);
        self::assertSame('dse_1', $designerResult['session']['id']);
        self::assertStringContainsString('limit=25', $this->call(2)['url']);
        self::assertStringContainsString('status=failed', $this->call(2)['url']);
        self::assertSame(
            'https://api.seatlayer.io/v1/events/ev_1/buyer-access-sessions?limit=20',
            $this->call(3)['url'],
        );
        self::assertSame(
            ['reason' => 'return to public', 'destination' => null],
            json_decode((string) $this->call(4)['body'], true),
        );
    }

    public function testCreatesOriginBoundBuyerAccessSession(): void
    {
        $sdk = $this->client([['status' => 201, 'body' => ['token' => 'bas_x']]]);
        $sdk->channels->createBuyerAccessSession(
            'ev/1',
            includePublic: false,
            allowedOrigin: 'https://partner.example',
            channelIds: ['ch_1'],
            maxQuantity: 4,
            idempotencyKey: 'partner-order-42',
        );

        self::assertSame(
            'https://api.seatlayer.io/v1/events/ev%2F1/buyer-access-sessions',
            $this->call(0)['url'],
        );
        self::assertSame('partner-order-42', $this->call(0)['headers']['Idempotency-Key']);
        self::assertSame([
            'channelIds' => ['ch_1'],
            'includePublic' => false,
            'allowedOrigin' => 'https://partner.example',
            'maxQuantity' => 4,
        ], json_decode((string) $this->call(0)['body'], true));
    }

    public function testReadsBookingByTrimmedEncodedReference(): void
    {
        $sdk = $this->client([['status' => 200, 'body' => ['bookingRef' => 'order / 42']]]);
        $sdk->inventory->retrieveBooking('ev_1', '  order / 42  ');

        self::assertSame(
            'https://api.seatlayer.io/v1/events/ev_1/bookings/order%20%2F%2042',
            $this->call(0)['url'],
        );
    }

    public function testRejectsBlankBookingReferenceBeforeRequest(): void
    {
        $sdk = $this->client([]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/bookingRef is required/');
        $sdk->inventory->unbook('ev_1', ['A-1'], '   ');
    }

    public function testSpentHoldIsAConflict(): void
    {
        $sdk = $this->client([['status' => 409, 'body' => ['error' => 'cannot_extend', 'reason' => 'expired']]]);
        try {
            $sdk->inventory->extendHold('ev_1', 'h_9');
            self::fail('expected ConflictException');
        } catch (ConflictException $error) {
            self::assertSame('cannot_extend', $error->errorCode);
        }
    }

    public function testDesignerSessionByYourOwnIds(): void
    {
        $sdk = $this->client([['status' => 201, 'body' => ['session' => ['id' => 'dse_1']]]]);
        $sdk->sessions->createDesignerSession(
            allowedOrigin: 'https://designer.example',
            workspace: ['externalRef' => 'club_42', 'name' => 'City Rovers'],
            chart: ['externalRef' => 'main-ground'],
            person: ['externalRef' => 'user_42'],
        );

        self::assertEquals([
            'allowedOrigin' => 'https://designer.example',
            'workspace' => ['externalRef' => 'club_42', 'name' => 'City Rovers'],
            'chart' => ['externalRef' => 'main-ground'],
            'person' => ['externalRef' => 'user_42'],
        ], json_decode((string) $this->call(0)['body'], true));

        $this->expectException(\InvalidArgumentException::class);
        $sdk->sessions->createDesignerSession('ws_1', 'c_1');
    }
}
