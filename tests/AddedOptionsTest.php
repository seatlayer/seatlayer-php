<?php

declare(strict_types=1);

namespace SeatLayer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SeatLayer\SeatLayer;

/** Options added to existing calls in 0.11.0: each is sent as its contract describes. */
final class AddedOptionsTest extends TestCase
{
    /** @var list<array{method:string, url:string, headers:array<string,string>, body:?string}> */
    private array $sent = [];

    private function client(): SeatLayer
    {
        $this->sent = [];

        return new SeatLayer('sk_test_abc', transport: function (
            string $method,
            string $url,
            array $headers,
            ?string $body,
            float $timeout,
        ): array {
            /** @var array<string, string> $headers */
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            return ['status' => 200, 'body' => '{}', 'headers' => []];
        });
    }

    /** @return array<string, array{callable(SeatLayer): mixed, string, string, ?array<string, mixed>, ?string}> */
    public static function operations(): array
    {
        return [
            'createEvent' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->create(
                    'c_1',
                    salesCloseAt: '2027-03-01T18:00:00+01:00',
                    autoEndAt: 1798848000000,
                    whoCanBook: 'guests',
                    bookingMode: 'free',
                    buyerCheckout: 'seatlayer',
                    idempotencyKey: 'event-1',
                ),
                'POST',
                '/v1/events',
                [
                    'chartId' => 'c_1',
                    'salesCloseAt' => '2027-03-01T18:00:00+01:00',
                    'autoEndAt' => 1798848000000,
                    'whoCanBook' => 'guests',
                    'bookingMode' => 'free',
                    'buyerCheckout' => 'seatlayer',
                ],
                'event-1',
            ],
            'replaceEventBookingFee' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->replaceEventBookingFee(
                    'ev_1',
                    100,
                    [
                        'percentBp' => 500,
                        'lowestMinor' => 150,
                        'types' => [
                            [
                                'categoryKey' => 'stalls',
                                'tierId' => 'child',
                                'fixedMinor' => 0,
                                'percentBp' => 0,
                            ],
                        ],
                    ],
                ),
                'PUT',
                '/v1/events/ev_1/booking-fee',
                [
                    'bookingFeeMinor' => 100,
                    'bookingFeeRule' => [
                        'percentBp' => 500,
                        'lowestMinor' => 150,
                        'types' => [
                            [
                                'categoryKey' => 'stalls',
                                'tierId' => 'child',
                                'fixedMinor' => 0,
                                'percentBp' => 0,
                            ],
                        ],
                    ],
                ],
                null,
            ],
            'createEventDiscountCode' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->createEventDiscountCode(
                    'ev_1',
                    [
                        'code' => 'EARLY',
                        'kind' => 'percent',
                        'percent' => 10,
                        'ticketTypes' => [['categoryKey' => 'stalls', 'tierId' => 'adult']],
                        'minTickets' => 4,
                        'oncePerCustomer' => true,
                    ],
                ),
                'POST',
                '/v1/events/ev_1/discount-codes',
                [
                    'code' => 'EARLY',
                    'kind' => 'percent',
                    'percent' => 10,
                    'ticketTypes' => [['categoryKey' => 'stalls', 'tierId' => 'adult']],
                    'minTickets' => 4,
                    'oncePerCustomer' => true,
                ],
                null,
            ],
            'updateEventDiscountCode' => [
                static fn (SeatLayer $sdk): mixed => $sdk->events->updateEventDiscountCode(
                    'ev_1',
                    'code_1',
                    ['ticketTypes' => null, 'minTickets' => null, 'oncePerCustomer' => false],
                ),
                'PATCH',
                '/v1/events/ev_1/discount-codes/code_1',
                ['ticketTypes' => null, 'minTickets' => null, 'oncePerCustomer' => false],
                null,
            ],
            'holdBestAvailable' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->holdBestAvailable(
                    'ev_1',
                    2,
                    nearLabels: ['A-1'],
                    preferAisle: true,
                    accessibility: ['wheelchair'],
                    idempotencyKey: 'hold-1',
                ),
                'POST',
                '/v1/events/ev_1/best-available',
                ['qty' => 2, 'nearLabels' => ['A-1'], 'preferAisle' => true, 'accessibility' => ['wheelchair']],
                'hold-1',
            ],
            'bookBestAvailable' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->bookBestAvailable(
                    'ev_1',
                    2,
                    'order-1',
                    nearLabels: ['A-1'],
                    preferAisle: true,
                    accessibility: ['wheelchair'],
                    idempotencyKey: 'book-1',
                ),
                'POST',
                '/v1/events/ev_1/best-available-book',
                ['qty' => 2, 'bookingRef' => 'order-1', 'nearLabels' => ['A-1'], 'preferAisle' => true, 'accessibility' => ['wheelchair']],
                'book-1',
            ],
            'bookObjects' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->book(
                    'ev_1',
                    labels: ['A-1', 'A-2'],
                    bookingRef: 'order-1',
                    blockRef: 'offer-1',
                    idempotencyKey: 'book-2',
                ),
                'POST',
                '/v1/events/ev_1/book',
                ['labels' => ['A-1', 'A-2'], 'bookingRef' => 'order-1', 'blockRef' => 'offer-1'],
                'book-2',
            ],
            'blockObjects' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->block(
                    'ev_1',
                    ['A-1'],
                    reason: 'House seats',
                ),
                'POST',
                '/v1/events/ev_1/block',
                ['labels' => ['A-1'], 'reason' => 'House seats'],
                null,
            ],
            'listInventoryBookings' => [
                static fn (SeatLayer $sdk): mixed => $sdk->inventory->listBookings(
                    'ev_1',
                    channel: 'public',
                    from: 1798848000000,
                    to: 1798848000001,
                ),
                'GET',
                '/v1/events/ev_1/bookings?channel=public&from=1798848000000&to=1798848000001',
                null,
                null,
            ],
            'updateChannel' => [
                static fn (SeatLayer $sdk): mixed => $sdk->channels->updateChannel(
                    'ev_1',
                    'ch_1',
                    priceOverrides: [['categoryKey' => 'stalls', 'tierId' => null, 'price' => 25]],
                    expectedPricingVersion: 3,
                    clearSalesEndAt: true,
                ),
                'PATCH',
                '/v1/events/ev_1/channels/ch_1',
                [
                    'priceOverrides' => [['categoryKey' => 'stalls', 'tierId' => null, 'price' => 25]],
                    'expectedPricingVersion' => 3,
                    'salesEndAt' => null,
                ],
                null,
            ],
            'createDesignerSession' => [
                static fn (SeatLayer $sdk): mixed => $sdk->sessions->createDesignerSession(
                    'ws_1',
                    'c_1',
                    'https://app.example',
                    locale: 'de',
                ),
                'POST',
                '/v1/designer/sessions',
                [
                    'workspaceId' => 'ws_1',
                    'chartId' => 'c_1',
                    'allowedOrigin' => 'https://app.example',
                    'locale' => 'de',
                ],
                null,
            ],
            'verifyWebhook' => [
                static fn (SeatLayer $sdk): mixed => $sdk->webhooks->sendTest('wh/1'),
                'POST',
                '/v1/webhooks/wh%2F1/verify',
                null,
                null,
            ],
            'createPerformanceGroup' => [
                static fn (SeatLayer $sdk): mixed => $sdk->performanceGroups->create(
                    'Run',
                    ['ev_1', 'ev_2'],
                    inclusionMode: 'flexible_dates',
                    selectionMode: 'per_performance',
                    audience: 'public',
                    checkoutMode: 'seatlayer',
                    idempotencyKey: 'run-1',
                ),
                'POST',
                '/v1/performance-groups',
                [
                    'name' => 'Run',
                    'eventKeys' => ['ev_1', 'ev_2'],
                    'inclusionMode' => 'flexible_dates',
                    'selectionMode' => 'per_performance',
                    'audience' => 'public',
                    'checkoutMode' => 'seatlayer',
                ],
                'run-1',
            ],
            'validateSeason' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->validateSeason(
                    ['eventKeys' => ['ev_1', 'ev_2'], 'workspaceId' => 'ws_1'],
                ),
                'POST',
                '/v1/seasons/validate',
                ['eventKeys' => ['ev_1', 'ev_2'], 'workspaceId' => 'ws_1'],
                null,
            ],
            'createSeason' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->createSeason(
                    ['name' => '2027', 'eventKeys' => ['ev_1', 'ev_2'], 'workspaceId' => 'ws_1'],
                    idempotencyKey: 'season-1',
                ),
                'POST',
                '/v1/seasons',
                ['name' => '2027', 'eventKeys' => ['ev_1', 'ev_2'], 'workspaceId' => 'ws_1'],
                'season-1',
            ],
            'updateSeason' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->updateSeason(
                    'se_1',
                    ['expectedRevision' => 2, 'singleTicketsAt' => '2027-03-01T18:00:00+01:00'],
                    idempotencyKey: 'season-2',
                ),
                'PATCH',
                '/v1/seasons/se_1',
                ['expectedRevision' => 2, 'singleTicketsAt' => '2027-03-01T18:00:00+01:00'],
                'season-2',
            ],
            'createSeasonBuyerAccessSession' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->createSeasonBuyerAccessSession(
                    'se_1',
                    [
                        'allowedOrigin' => 'https://app.example',
                        'includePublic' => true,
                        'planActivationId' => 'pa_1',
                        'purpose' => 'rehearsal',
                        'buyerEmail' => 'sarah@example.com',
                        'buyerName' => null,
                        'channelIds' => ['chn_1'],
                    ],
                ),
                'POST',
                '/v1/seasons/se_1/buyer-access-sessions',
                [
                    'allowedOrigin' => 'https://app.example',
                    'includePublic' => true,
                    'planActivationId' => 'pa_1',
                    'purpose' => 'rehearsal',
                    'buyerEmail' => 'sarah@example.com',
                    'buyerName' => null,
                    'channelIds' => ['chn_1'],
                ],
                null,
            ],
            'createSeasonAmendment' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->createSeasonAmendment(
                    'se_1',
                    [
                        'eventKey' => 'ev_1',
                        'kind' => 'reschedule',
                        'startsAt' => 1798848000000,
                        'planActivationId' => 'pa_1',
                        'notifyCustomers' => true,
                    ],
                    idempotencyKey: 'amend-1',
                ),
                'POST',
                '/v1/seasons/se_1/amendments',
                [
                    'eventKey' => 'ev_1',
                    'kind' => 'reschedule',
                    'startsAt' => 1798848000000,
                    'planActivationId' => 'pa_1',
                    'notifyCustomers' => true,
                ],
                'amend-1',
            ],
            'createSeasonHolderImportFromSeason' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->createSeasonHolderImportFromSeason(
                    'se_1',
                    [
                        'sourceSeasonId' => 'se_0',
                        'successorPlanActivationId' => 'pa_1',
                        'packageMap' => ['pa_0' => 'pa_1'],
                    ],
                    idempotencyKey: 'import-1',
                ),
                'POST',
                '/v1/seasons/se_1/imports/from-season',
                [
                    'sourceSeasonId' => 'se_0',
                    'successorPlanActivationId' => 'pa_1',
                    'packageMap' => ['pa_0' => 'pa_1'],
                ],
                'import-1',
            ],
            'createSeasonPerformances' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->createSeasonPerformances(
                    'se_1',
                    [
                        'titlePattern' => 'Match {n}',
                        'timezone' => 'Europe/London',
                        'repeat' => 'dates',
                        'dates' => [1798848000000],
                        'attachToPlanKeys' => ['plan_1'],
                        'notifyCustomers' => true,
                    ],
                    idempotencyKey: 'dates-1',
                ),
                'POST',
                '/v1/seasons/se_1/performances',
                [
                    'titlePattern' => 'Match {n}',
                    'timezone' => 'Europe/London',
                    'repeat' => 'dates',
                    'dates' => [1798848000000],
                    'attachToPlanKeys' => ['plan_1'],
                    'notifyCustomers' => true,
                ],
                'dates-1',
            ],
            'attachSeasonPlanPerformance' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->attachSeasonPlanPerformance(
                    'se_1',
                    'plan_1',
                    'ev_1',
                    notifyCustomers: true,
                    idempotencyKey: 'attach-1',
                ),
                'POST',
                '/v1/seasons/se_1/plans/plan_1/performances',
                ['eventKey' => 'ev_1', 'notifyCustomers' => true],
                'attach-1',
            ],
            'deleteSeasonPlanPerformance' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->deleteSeasonPlanPerformance(
                    'se_1',
                    'plan_1',
                    'ev_1',
                    notifyCustomers: true,
                    idempotencyKey: 'detach-1',
                ),
                'DELETE',
                '/v1/seasons/se_1/plans/plan_1/performances/ev_1?notifyCustomers=true',
                null,
                'detach-1',
            ],
            'listSeasonOccurrences' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->listSeasonOccurrences('se_1', 'pa_1'),
                'GET',
                '/v1/seasons/se_1/occurrences?planActivationId=pa_1',
                null,
                null,
            ],
            'listSeasonOutbox' => [
                static fn (SeatLayer $sdk): mixed => $sdk->seasons->listSeasonOutbox('se_1', 'undelivered', 'c1'),
                'GET',
                '/v1/seasons/se_1/outbox?state=undelivered&cursor=c1',
                null,
                null,
            ],
            'listOrders' => [
                static fn (SeatLayer $sdk): mixed => $sdk->orders->listOrders(
                    email: 'sarah@example.com',
                    number: '78541876',
                ),
                'GET',
                '/v1/orders?email=sarah%40example.com&number=78541876',
                null,
                null,
            ],
            'updateEventSeries' => [
                static fn (SeatLayer $sdk): mixed => $sdk->eventSeries->updateEventSeries(
                    'ev_1',
                    ['salesOpenAt' => '2027-03-01T18:00:00+01:00', 'website' => 'on'],
                    idempotencyKey: 'series-1',
                ),
                'PATCH',
                '/v1/event-series/ev_1',
                ['salesOpenAt' => '2027-03-01T18:00:00+01:00', 'website' => 'on'],
                'series-1',
            ],
            'getReadiness' => [
                static fn (SeatLayer $sdk): mixed => $sdk->ready(deep: true),
                'GET',
                '/health/ready?deep=1',
                null,
                null,
            ],
        ];
    }

    /**
     * @param callable(SeatLayer): mixed $call
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('operations')]
    public function testSendsTheOptionsItsContractDescribes(
        callable $call,
        string $method,
        string $path,
        ?array $body,
        ?string $key,
    ): void {
        $call($this->client());

        self::assertCount(1, $this->sent);
        self::assertSame($method, $this->sent[0]['method']);
        self::assertSame('https://api.seatlayer.io' . $path, $this->sent[0]['url']);
        $sent = $this->sentBody(0);
        if (str_ends_with($path, '/best-available')) {
            self::assertIsArray($sent);
            self::assertIsString($sent['idempotencyKey'], 'a hold carries a key made for that call');
            unset($sent['idempotencyKey']);
        }
        self::assertEquals($body, $sent);
        if ($key !== null) {
            self::assertSame($key, $this->sent[0]['headers']['Idempotency-Key'] ?? null);
        }
    }

    public function testSendsNothingForAnOptionLeftOut(): void
    {
        $sdk = $this->client();
        $sdk->events->create('c_1');
        $sdk->events->replaceEventBookingFee('ev_1', null);
        $sdk->events->replaceEventBookingFee('ev_1', 150, clearRule: true);
        $sdk->inventory->block('ev_1', ['A-1']);
        $sdk->channels->updateChannel('ev_1', 'ch_1', name: 'Members');
        $sdk->seasons->deleteSeasonPlanPerformance('se_1', 'plan_1', 'ev_1');
        $sdk->seasons->listSeasonOutbox('se_1');

        self::assertSame(
            [
                ['chartId' => 'c_1'],
                ['bookingFeeMinor' => null],
                ['bookingFeeMinor' => 150, 'bookingFeeRule' => null],
                ['labels' => ['A-1']],
                ['name' => 'Members'],
            ],
            array_map($this->sentBody(...), range(0, 4)),
        );
        self::assertStringEndsWith('/performances/ev_1', $this->sent[5]['url']);
        self::assertStringEndsWith('/outbox', $this->sent[6]['url']);
    }

    private function sentBody(int $request): mixed
    {
        $json = $this->sent[$request]['body'];

        return $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
